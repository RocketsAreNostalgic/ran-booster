<?php

declare(strict_types=1);

namespace RAN\Tests\Uninstall;

// Native fixture operations prove the WP-CLI config-path fallback.

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Storage\Database;
use RAN\Uninstall\LocalDataRemover;
use RAN\Settings\GeneralPreferenceStore;
use RAN\WordPress\CoreSelfUpdateCheck;
use RuntimeException;

require_once __DIR__ . '/../Support/WPError.php';
require_once __DIR__ . '/UninstallWordPressFunctions.php';

#[CoversClass( LocalDataRemover::class )]
final class LocalDataRemoverTest extends TestCase {

	private UninstallDatabase $database;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->database = new UninstallDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused database double.
		$GLOBALS['wpdb'] = $this->database;

		$GLOBALS['ran_booster_uninstall_cron_result']                       = 1;
		$GLOBALS['ran_booster_uninstall_cron_calls']                        = array();
		$GLOBALS['ran_booster_uninstall_multisite']                         = false;
		$GLOBALS['ran_booster_uninstall_current_blog_id']                   = 1;
		$GLOBALS['ran_booster_uninstall_main_site_id']                      = 1;
		$GLOBALS['ran_booster_uninstall_network_id']                        = 1;
		$GLOBALS['ran_booster_uninstall_sitemeta']                          = array();
		$GLOBALS['ran_booster_uninstall_ext_object_cache']                  = false;
		$GLOBALS['ran_booster_uninstall_ext_cache_local']                   = array();
		$GLOBALS['ran_booster_uninstall_ext_cache_backend']                 = array();
		$GLOBALS['ran_booster_uninstall_cache_gets']                        = array();
		$GLOBALS['ran_booster_uninstall_cache_deletes']                     = array();
		$GLOBALS['ran_booster_uninstall_deleted_transients']                = array();
		$GLOBALS['ran_booster_uninstall_deleted_site_options']              = array();
		$GLOBALS['ran_booster_uninstall_written_transients']                = array();
		$GLOBALS['ran_booster_uninstall_filtered_transient_calls']          = array();
		$GLOBALS['ran_booster_uninstall_transient_read_filter']             = null;
		$GLOBALS['ran_booster_uninstall_transient_write_filter']            = null;
		$GLOBALS['ran_booster_uninstall_unwritable_transient']              = null;
		$GLOBALS['ran_booster_uninstall_transient_persist_noop']            = null;
		$GLOBALS['ran_booster_uninstall_deleted_options']                   = array();
		$GLOBALS['ran_booster_uninstall_deleted_metadata']                  = array();
		$GLOBALS['ran_booster_uninstall_undeletable_option']                = null;
		$GLOBALS['ran_booster_uninstall_undeletable_user_meta']             = null;
		$GLOBALS['ran_booster_uninstall_simulate_negative_cache']           = false;
		$GLOBALS['ran_booster_uninstall_negative_cache']                    = array();
		$GLOBALS['ran_booster_uninstall_user_meta_cache']                   = array(
			1 => array( DevelopmentSafetyNoticeController::USER_META_KEY => '1' ),
			2 => array( CredentialExpiryNotice::USER_META_KEY => 'fp' ),
			3 => array( DeploymentAdminPresenter::USER_META_KEY => 'fp' ),
			4 => array( 'unrelated_meta' => 'kept' ),
			5 => array( \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY => 'flash' ),
			6 => array( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::USER_META_KEY => 'source-checkout-v1' ),
			7 => array( \RAN\Admin\Interaction\SignedAdminInteractionFlow::MESSAGE_META_KEY => 'msg' ),
		);
		$GLOBALS['ran_booster_uninstall_plugin_basename']                   = 'renamed-booster/ran-booster.php';
		$GLOBALS['ran_booster_uninstall_cron']                              = array(
			WordPressWorkerWakeup::HOOK => true,
			'unrelated_cron_hook'       => true,
		);
		$GLOBALS['ran_booster_uninstall_transients']                        = array();
		$GLOBALS['ran_booster_uninstall_transients']['auto_updater.lock']   = 'wordpress-lock';
		$GLOBALS['ran_booster_uninstall_transients']['unrelated_transient'] = 'preserved';
		$GLOBALS['ran_booster_uninstall_options']                           = array(
			OnboardingPresenter::PRESENTATION_OPTION      => 'onboarding',
			Database::VERSION_OPTION                      => '5.0',
			\RAN\Admin\GitHubSupplierNotice::OPTION       => 'alpha',
			\RAN\Activity\ActivityStore::VERSION_OPTION   => '1',
			CredentialExpiryObservationStore::OPTION_NAME => array( 'profiles' => array() ),
			PublicRepositoryLookupProfileStore::OPTION_NAME => array( 'profiles' => array() ),
			'ran_booster_release_deployments_assessment_observations' => array( array( 'kind' => 'existing_automation_detected' ) ),
			'ran_booster_release_deployments_failure_history' => array( array( 'correlation_reference' => str_repeat( 'a', 32 ) ) ),
			$this->updater_authority_option()             => 'owned-updater-state',
			SiteKeyStore::OPTION_NAME                     => 'encoded-key',
			WebhookStateStore::OPTION_NAME                => array( 'current-webhook-record' ),
			GeneralPreferenceStore::OPTION_NAME           => array( 'hide_github' => true ),
			CoreSelfUpdateCheck::OPTION_NAME              => array( 'claim' => str_repeat( 'a', 32 ) ),
			\RAN\Deployment\DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION => 1788429600,
			\RAN\WordPress\WordPressUpdaterLock::OWNER_OPTION => '1700000000.000000000000000000000000000|package_operation|1700000000',
			'unrelated_option'                            => 'preserved',
		);
		$GLOBALS['ran_booster_uninstall_options']['ran_booster_release_deployments_setup_records'] = array( 'obsolete-provider-state' );
		$this->database->tables    = array(
			'wp_ran_booster_packages',
			'wp_ran_booster_deployment_attempts',
			'wp_ran_booster_activity',
			'wp_ran_booster_rejected_admission_audit',
			'wp_ran_booster_native_update_activity',
			'wp_unrelated',
		);
		$this->database->user_meta = array(
			DevelopmentSafetyNoticeController::USER_META_KEY => array( 1 ),
			\RAN\Admin\CoreSelfUpdateDevelopmentNotice::USER_META_KEY => array( 6 ),
			CredentialExpiryNotice::USER_META_KEY   => array( 2 ),
			DeploymentAdminPresenter::USER_META_KEY => array( 3 ),
			\RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY => array( 5 ),
			\RAN\Admin\Interaction\SignedAdminInteractionFlow::MESSAGE_META_KEY => array( 7 ),
			'unrelated_meta'                        => array( 4 ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_remove_deletes_the_exact_core_inventory_and_can_be_repeated(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite'] = true;

		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( null );
		$secrets->expects( self::exactly( 2 ) )
			->method( 'delete_managed_storage' )
			->willReturnCallback(
				static function (): void {
					unset( $GLOBALS['ran_booster_uninstall_options'][ SiteKeyStore::OPTION_NAME ] );
				}
			);
		$writer = $this->createMock( WpConfigSecretsPathWriter::class );
		$writer->expects( self::never() )->method( 'remove_owned_definition' );
		$remover = $this->remover( $secrets, $writer );

		$remover->remove();
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		$remover->remove();

		self::assertSame(
			array(
				'wp_ran_booster_rejected_admission_audit',
				'wp_ran_booster_native_update_activity',
				'wp_unrelated',
			),
			$this->database->tables
		);
		self::assertSame( array( 'unrelated_meta' => array( 4 ) ), $this->database->user_meta );
		self::assertSame(
			array(
				'ran_booster_release_deployments_assessment_observations' => array(
					array( 'kind' => 'existing_automation_detected' ),
				),
				'ran_booster_release_deployments_failure_history' => array(
					array( 'correlation_reference' => str_repeat( 'a', 32 ) ),
				),
				'unrelated_option' => 'preserved',
				'ran_booster_release_deployments_setup_records' => array( 'obsolete-provider-state' ),
			),
			$GLOBALS['ran_booster_uninstall_options']
		);
		self::assertSame(
			array(
				'auto_updater.lock'   => 'wordpress-lock',
				'unrelated_transient' => 'preserved',
			),
			$GLOBALS['ran_booster_uninstall_transients']
		);
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array( 'unrelated_cron_hook' => true ), $GLOBALS['ran_booster_uninstall_cron'] );
		self::assertSame(
			array(
				WordPressWorkerWakeup::HOOK,
				WordPressWorkerWakeup::HOOK,
			),
			$GLOBALS['ran_booster_uninstall_cron_calls']
		);
	}


	/** @return iterable<string, array{string, ?string, mixed, mixed}> */
	public static function unfinished_attempts(): iterable {
		yield 'GitHub queued' => array( 'gh', 'queued', null, null );
		yield 'Bitbucket queued' => array( 'bb', 'queued', null, null );
		yield 'GitHub running' => array( 'gh', 'running', null, null );
		yield 'Bitbucket running' => array( 'bb', 'running', null, null );
		yield 'attention unresolved' => array( 'bb', 'needs_attention', null, null );
		yield 'attention missing actor' => array( 'gh', 'needs_attention', '2026-01-01 00:00:00', null );
		yield 'attention missing time' => array( 'bb', 'needs_attention', null, 7 );
		yield 'unknown state' => array( 'bb', 'pending', null, null );
		yield 'missing state' => array( 'gh', null, null, null );
		yield 'noncanonical state' => array( 'bb', 'SUCCEEDED', null, null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'unfinished_attempts' )]
	public function test_unfinished_attempt_refuses_before_any_destructive_step( string $provider, ?string $state, mixed $resolved_at, mixed $resolved_by ): void {
		$this->setUp();
		$this->database->attempts = array(
			array(
				'provider'    => $provider,
				'state'       => $state,
				'resolved_at' => $resolved_at,
				'resolved_by' => $resolved_by,
			),
		);
		$this->assert_preflight_refuses_without_mutation();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_terminal_and_resolved_attempts_do_not_block_cleanup(): void {
		$this->setUp();
		$this->database->attempts = array(
			array(
				'provider'    => 'gh',
				'state'       => 'succeeded',
				'resolved_at' => null,
				'resolved_by' => null,
			),
			array(
				'provider'    => 'bb',
				'state'       => 'failed',
				'resolved_at' => null,
				'resolved_by' => null,
			),
			array(
				'provider'    => 'bb',
				'state'       => 'needs_attention',
				'resolved_at' => '2026-01-01 00:00:00',
				'resolved_by' => 7,
			),
		);
		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
		self::assertArrayNotHasKey( \RAN\Admin\GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_read_errors_and_unexpected_missing_journal_refuse_before_cleanup(): void {
		foreach ( array( 'SELECT option_name FROM', 'SELECT @@lower_case_table_names', 'information_schema.TABLES', 'SELECT id FROM' ) as $failure ) {
			$this->setUp();
			$this->database->read_failure_contains = $failure;
			$this->assert_preflight_refuses_without_mutation();
		}
		$this->setUp();
		$this->database->tables = array_values( array_diff( $this->database->tables, array( 'wp_ran_booster_deployment_attempts' ) ) );
		$this->assert_preflight_refuses_without_mutation();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_casing_preflight_suppresses_database_errors_and_restores_the_caller_setting(): void {
		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
		self::assertTrue( $this->database->lower_case_read_suppressed );
		self::assertFalse( $this->database->errors_suppressed );

		foreach ( array( false, true ) as $previous ) {
			$this->setUp();
			$this->database->errors_suppressed     = $previous;
			$this->database->read_failure_contains = 'SELECT @@lower_case_table_names';
			$this->assert_preflight_refuses_without_mutation( 'Booster could not verify recorded work before cleanup.' );
			self::assertTrue( $this->database->lower_case_read_suppressed );
			self::assertSame( $previous, $this->database->errors_suppressed );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_absent_journal_and_authorities_allow_repeat_cleanup(): void {
		$this->setUp();
		unset( $GLOBALS['ran_booster_uninstall_options'][ Database::VERSION_OPTION ] );
		$this->database->tables = array_values( array_diff( $this->database->tables, array( 'wp_ran_booster_deployment_attempts' ) ) );
		$remover                = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );
		$remover->remove();
		$remover->remove();
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	/** @return iterable<string, array{int}> */
	public static function case_folding_modes(): iterable {
		yield 'lower_case_table_names=1' => array( 1 );
		yield 'lower_case_table_names=2' => array( 2 );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'case_folding_modes' )]
	public function test_lower_case_table_names_mode_allows_mixed_case_prefix_cleanup_and_still_blocks_unfinished_work( int $mode ): void {
		$this->setUp();
		$this->database->prefix                 = 'WP_';
		$this->database->base_prefix            = 'WP_';
		$this->database->options                = 'WP_options';
		$this->database->usermeta               = 'WP_usermeta';
		$this->database->lower_case_table_names = $mode;
		$this->database->attempts               = array(
			array(
				'provider'    => 'gh',
				'state'       => 'running',
				'resolved_at' => null,
				'resolved_by' => null,
			),
		);
		$this->assert_preflight_refuses_without_mutation();

		$this->database->attempts = array();
		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertNotContains( 'wp_ran_booster_activity', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_case_sensitive_mode_rejects_mismatched_case_journal_table_before_cleanup(): void {
		$this->setUp();
		$this->database->prefix                          = 'WP_';
		$this->database->base_prefix                     = 'WP_';
		$this->database->options                         = 'WP_options';
		$this->database->usermeta                        = 'WP_usermeta';
		$this->database->lower_case_table_names          = 0;
		$this->database->forced_information_schema_table = 'wp_ran_booster_deployment_attempts';
		$this->assert_preflight_refuses_without_mutation();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_mode_one_rejects_mixed_case_journal_row_and_missing_mode_fails_closed(): void {
		$this->setUp();
		$this->database->prefix                          = 'WP_';
		$this->database->base_prefix                     = 'WP_';
		$this->database->options                         = 'WP_options';
		$this->database->usermeta                        = 'WP_usermeta';
		$this->database->lower_case_table_names          = 1;
		$this->database->forced_information_schema_table = 'WP_ran_booster_deployment_attempts';
		$this->assert_preflight_refuses_without_mutation();

		$this->setUp();
		$this->database->forced_information_schema_table = 'wp_ran_booster_deployment_attempts';
		$this->database->omit_information_schema_mode    = true;
		$this->assert_preflight_refuses_without_mutation();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_partial_cleanup_refuses_unverified_casing_before_checking_the_surviving_journal(): void {
		foreach ( array( null, '3', '01' ) as $mode ) {
			$this->setUp();
			unset( $GLOBALS['ran_booster_uninstall_options'][ Database::VERSION_OPTION ] );
			$this->database->lower_case_table_names = $mode;
			$this->database->attempts               = array(
				array(
					'provider'    => 'gh',
					'state'       => 'running',
					'resolved_at' => null,
					'resolved_by' => null,
				),
			);

			$this->assert_preflight_refuses_without_mutation( 'Booster could not verify recorded work before cleanup.' );
			self::assertSame( 'SELECT @@lower_case_table_names AS lower_case_table_names', end( $this->database->reads ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_mode_two_accepts_preserved_mixed_case_journal_table_for_lowercase_prefix(): void {
		$this->setUp();
		$this->database->lower_case_table_names = 2;
		$this->database->tables                 = array(
			'WP_ran_booster_packages',
			'WP_ran_booster_deployment_attempts',
			'WP_ran_booster_activity',
		);

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( array(), $this->database->tables );
	}

	/** @return iterable<string, array{string}> */
	public static function late_option_delete_targets(): iterable {
		yield 'option' => array( 'option' );
		yield 'updater' => array( 'updater' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'late_option_delete_targets' )]
	public function test_failed_option_deletes_cannot_be_hidden_by_wordpress_negative_cache( string $target ): void {
		$this->setUp();
		$option = 'option' === $target ? \RAN\Admin\GitHubSupplierNotice::OPTION : $this->updater_authority_option();
		$GLOBALS['ran_booster_uninstall_undeletable_option']      = $option;
		$GLOBALS['ran_booster_uninstall_simulate_negative_cache'] = true;
		$caught = null;
		try {
			$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
		} catch ( RuntimeException $failure ) {
			$caught = $failure;
		}
		self::assertInstanceOf( RuntimeException::class, $caught );
		self::assertSame( 'option' === $target ? 'Booster options could not be removed.' : 'Booster updater state could not be removed.', $caught->getMessage() );
		self::assertArrayHasKey( $option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'late_option_delete_targets' )]
	public function test_authoritative_option_read_error_stops_cleanup_and_allows_retry( string $target ): void {
		$this->setUp();
		$option                                = 'option' === $target ? \RAN\Admin\GitHubSupplierNotice::OPTION : $this->updater_authority_option();
		$this->database->read_failure_contains = "CAST('" . $option . "' AS BINARY) LIMIT 1";
		$remover                               = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );
		$caught                                = null;
		try {
			$remover->remove();
		} catch ( RuntimeException $failure ) {
			$caught = $failure;
		}
		self::assertInstanceOf( RuntimeException::class, $caught );
		self::assertSame( 'option' === $target ? 'Booster options could not be removed.' : 'Booster updater state could not be removed.', $caught->getMessage() );
		self::assertArrayNotHasKey( $option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		$this->database->read_failure_contains = null;
		$remover->remove();
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_undeletable_option_fails_after_earlier_cleanup_without_losing_unrelated_options(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_undeletable_option'] = \RAN\Admin\GitHubSupplierNotice::OPTION;
		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );
		try {
			$remover->remove();
			self::fail( 'The option must be verifiably removed.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster options could not be removed.', $failure->getMessage() );
		}
		self::assertArrayHasKey( \RAN\Admin\GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		$GLOBALS['ran_booster_uninstall_undeletable_option'] = null;
		$remover->remove();
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertArrayNotHasKey( \RAN\Admin\GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	private function assert_preflight_refuses_without_mutation( string $message = 'before cleanup' ): void {
		$options = $GLOBALS['ran_booster_uninstall_options'];
		$tables  = $this->database->tables;
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( null );
		$secrets->expects( self::never() )->method( 'delete_managed_storage' );
		try {
			$this->remover( $secrets, $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
			self::fail( 'Unverifiable or unfinished custody must refuse cleanup.' );
		} catch ( RuntimeException $failure ) {
			self::assertStringContainsString( $message, $failure->getMessage() );
		}
		self::assertSame( $options, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( $tables, $this->database->tables );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_options'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_cron_calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_undeletable_core_update_check_option_fails_closed_after_general_preference_removal(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_undeletable_option'] = CoreSelfUpdateCheck::OPTION_NAME;

		try {
			$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
			self::fail( 'An undeletable Core update-check option must abort uninstall.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster options could not be removed.', $failure->getMessage() );
		}

		self::assertArrayNotHasKey( GeneralPreferenceStore::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayHasKey( CoreSelfUpdateCheck::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_converted_uninstall_stops_before_secrets_or_database_on_a_non_main_site(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite']       = true;
		$GLOBALS['ran_booster_uninstall_current_blog_id'] = 2;
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'path' );
		$secrets->expects( self::never() )->method( 'delete_managed_storage' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'could not verify the converted installation cleanup scope' );
		$this->remover( $secrets, $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_converted_uninstall_stops_before_secrets_when_the_options_table_is_not_the_base_table(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite'] = true;
		$this->database->options                    = 'wp_2_options';
		$secrets                                    = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'path' );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_deletable' );
		$secrets->expects( self::never() )->method( 'delete_managed_storage' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'could not verify the converted installation cleanup scope' );
		$this->remover( $secrets, $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unsafe_secrets_abort_before_database_cleanup_and_preserve_the_key(): void {
		$this->setUp();
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( '/private/secrets.json' );
		$secrets->method( 'assert_managed_storage_deletable' )
			->willThrowException( new RuntimeException( 'sensitive path must not escape' ) );
		$secrets->expects( self::never() )->method( 'delete_managed_storage' );
		$writer = $this->createMock( WpConfigSecretsPathWriter::class );
		$writer->expects( self::never() )->method( 'remove_owned_definition' );

		$remover = $this->remover(
			$secrets,
			$writer,
			'/site/wp-config.php'
		);

		try {
			$remover->remove();
			self::fail( 'Unsafe managed secrets must abort uninstall.' );
		} catch ( RuntimeException $failure ) {
			self::assertStringContainsString( 'sensitive path must not escape', $failure->getMessage() );
		}

		self::assertArrayHasKey( SiteKeyStore::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertArrayHasKey( WordPressWorkerWakeup::HOOK, $GLOBALS['ran_booster_uninstall_cron'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_ambiguous_config_ownership_aborts_before_any_managed_storage_or_database_cleanup(): void {
		$this->setUp();
		$sidecar = '/private/secrets.json';
		$config  = '/site/wp-config.php';
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( $sidecar );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_deletable' );
		$secrets->expects( self::never() )->method( 'delete_managed_storage' );
		$writer = $this->createMock( WpConfigSecretsPathWriter::class );
		$writer->expects( self::once() )
			->method( 'assert_owned_definition_removable' )
			->with( $config, $sidecar )
			->willThrowException( new RuntimeException( 'owned definition is ambiguous' ) );
		$writer->expects( self::never() )->method( 'remove_owned_definition' );

		try {
			$this->remover( $secrets, $writer, $config )->remove();
			self::fail( 'Ambiguous configuration ownership must abort uninstall.' );
		} catch ( RuntimeException $failure ) {
			self::assertStringContainsString( 'ambiguous', $failure->getMessage() );
		}

		self::assertArrayHasKey( SiteKeyStore::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertArrayHasKey( WordPressWorkerWakeup::HOOK, $GLOBALS['ran_booster_uninstall_cron'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'failed_drop_tables' )]
	public function test_database_failure_leaves_a_repeatable_partial_cleanup( string $failed_table ): void {
		$this->setUp();
		$this->database->failure_contains = $failed_table;
		$secrets                          = $this->secrets( null );
		$secrets->method( 'delete_managed_storage' )
			->willReturnCallback(
				static function (): void {
					unset( $GLOBALS['ran_booster_uninstall_options'][ SiteKeyStore::OPTION_NAME ] );
				}
			);
		$writer = $this->createMock( WpConfigSecretsPathWriter::class );
		$writer->expects( self::never() )->method( 'remove_owned_definition' );
		$remover = $this->remover( $secrets, $writer );

		try {
			$remover->remove();
			self::fail( 'A database cleanup failure must abort uninstall.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster tables could not be removed.', $failure->getMessage() );
		}

		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( $failed_table, $this->database->tables );
		self::assertSame( 'wp_ran_booster_deployment_attempts' === $failed_table, in_array( 'wp_ran_booster_deployment_attempts', $this->database->tables, true ) );
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( \RAN\Admin\GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );

		$this->database->failure_contains = null;
		$remover->remove();
		self::assertSame(
			array(
				'wp_ran_booster_rejected_admission_audit',
				'wp_ran_booster_native_update_activity',
				'wp_unrelated',
			),
			$this->database->tables
		);
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	/** @return list<array{string}> */
	public static function failed_drop_tables(): array {
		return array( array( 'wp_ran_booster_deployment_attempts' ), array( 'wp_ran_booster_activity' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_configured_path_is_passed_only_to_the_narrow_config_inverse(): void {
		$this->setUp();
		$sidecar = '/private/secrets.json';
		$config  = '/site/wp-config.php';
		$secrets = $this->secrets( $sidecar );
		$secrets->method( 'delete_managed_storage' );
		$writer = $this->createMock( WpConfigSecretsPathWriter::class );
		$writer->expects( self::once() )->method( 'assert_owned_definition_removable' )->with( $config, $sidecar )->willReturn( false );
		$writer->expects( self::never() )->method( 'remove_owned_definition' );

		$remover = new TestableLocalDataRemover(
			$secrets,
			new TemporaryDebugCapture( null ),
			$writer,
			$this->database,
			$config
		);
		$remover->remove();

		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_cli_uses_the_only_canonical_supported_config_when_includes_are_hidden(): void {
		$this->setUp();
		$root   = (string) realpath( sys_get_temp_dir() )
			. '/ran-booster-uninstall-config-'
			. bin2hex( random_bytes( 6 ) );
		$config = $root . '/wp-config.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $root, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $config, "<?php\n" ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', $root . '/' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_CLI', true );

		$remover = new class(
			$this->secrets( null ),
			new TemporaryDebugCapture( null ),
			$this->createStub( WpConfigSecretsPathWriter::class ),
			$this->database
		) extends LocalDataRemover {
			public function __construct(
				SecretsFile $secrets,
				TemporaryDebugCapture $capture,
				WpConfigSecretsPathWriter $writer,
				object $database
			) {
				parent::__construct( $secrets, $capture, $writer, database: $database );
			}

			public function discovered_config_path(): string {
				return $this->loaded_wp_config_path();
			}
		};

		try {
			self::assertSame( $config, $remover->discovered_config_path() );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			unlink( $config );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
			rmdir( $root );
		}
	}

	/** @return array<string, array{string}> */
	public static function directory_ownership_cases(): array {
		return array(
			'writer owned'      => array( 'automatic' ),
			'operator defined'  => array( 'manual' ),
			'recovery retarget' => array( 'recovered' ),
		);
	}

	#[DataProvider( 'directory_ownership_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_remove_preserves_private_directories_and_only_retires_owned_configuration( string $source ): void {
		$this->setUp();
		$root    = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-directories-' . bin2hex( random_bytes( 6 ) );
		$base    = $root . '/.ran-booster';
		$site    = $base . '/0123456789abcdef0123456789abcdef';
		$sidecar = $site . '/ran-booster-store.json';
		$config  = $root . '/wp-config.php';
		$stub    = $base . '/.htaccess';
		$writer  = new WpConfigSecretsPathWriter();
		$owned   = 'manual' !== $source;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this test's disposable topology.
		self::assertTrue( mkdir( $site, 0700, true ) );
		$definition = $owned ? '' : sprintf( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n", addcslashes( $site, "\\'" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create this fixture's local configuration and shared stub.
		self::assertNotFalse( file_put_contents( $config, "<?php\n$definition/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create the disposable shared deny stub.
		self::assertNotFalse( file_put_contents( $stub, "Require all denied\n" ) );
		try {
			if ( 'recovered' === $source ) {
				$original = $base . '/fedcba9876543210/ran-booster-store.json';
				$writer->write( $config, $original );
				self::assertTrue( $writer->retarget_owned_definition( $config, $original, $sidecar ) );
				self::assertTrue( $writer->has_owned_definition( $config, $sidecar ) );
			} elseif ( $owned ) {
				$writer->write( $config, $sidecar );
			}
			$this->remover( $this->secrets( $sidecar ), $writer, $config )->remove();
			self::assertDirectoryExists( $site );
			self::assertFileExists( $stub );
			self::assertFileDoesNotExist( $config . '.ran-booster.lock' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the operator's definition remains and the owned definition was removed.
			self::assertSame( ! $owned, str_contains( (string) file_get_contents( $config ), 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) );
			if ( $owned ) {
				$this->remover( $this->secrets( null ), $writer, $config )->remove();
				self::assertDirectoryExists( $site );
				self::assertFileExists( $stub );
			}
		} finally {
			foreach ( array( $config, $config . '.ran-booster.lock', $stub ) as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable files created by this test.
					unlink( $file );
				}
			}
			foreach ( array( $site, $base, $root ) as $directory ) {
				if ( is_dir( $directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable directories created by this test.
					rmdir( $directory );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_remove_cleans_automatic_storage_sets_and_temp_files_while_preserving_custom_operator_directories(): void {
		$this->setUp();
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-auto-vs-custom-' . bin2hex( random_bytes( 6 ) );
		$base      = $root . '/.ran-booster';
		$active    = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$cloned    = $base . '/fedcba9876543210fedcba9876543210/ran-booster-store.json';
		$htaccess  = $base . '/.htaccess';
		$index_php = $base . '/index.php';
		$auto_cfg  = $root . '/wp-config-auto.php';
		$clone_cfg = $root . '/wp-config-clone.php';
		$custom    = $root . '/operator-custom-secrets';
		$c_sidecar = $custom . '/ran-booster-store.json';
		$c_temp    = $custom . '/.ran-booster-0123456789abcdef01234567';
		$c_note    = $custom . '/operator-note.txt';
		$c_cfg     = $root . '/wp-config-custom.php';
		$writer    = new WpConfigSecretsPathWriter();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic and custom storage fixtures.
		self::assertTrue( mkdir( dirname( $active ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create same-key cloned sibling automatic leaf fixture.
		self::assertTrue( mkdir( dirname( $cloned ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create operator custom storage directory fixture.
		self::assertTrue( mkdir( $custom, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed deny stubs, configs, temp files and operator note.
		self::assertNotFalse( file_put_contents( $htaccess, "Require all denied\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed deny stub.
		self::assertNotFalse( file_put_contents( $index_php, "<?php\n// Silence is golden.\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed automatic wp-config.php fixture.
		self::assertNotFalse( file_put_contents( $auto_cfg, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed cloned sibling wp-config.php fixture.
		self::assertNotFalse( file_put_contents( $clone_cfg, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed custom operator wp-config.php fixture.
		self::assertNotFalse( file_put_contents( $c_cfg, sprintf( "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n/* That's all, stop editing! Happy publishing. */\n", addcslashes( $custom, "\\'" ) ) ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed custom crash temp file and unrelated operator note.
		self::assertNotFalse( file_put_contents( $c_temp, 'crashed-custom-write' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions on simulated crash temp file.
		self::assertTrue( chmod( $c_temp, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed unrelated operator note that uninstall must preserve.
		self::assertNotFalse( file_put_contents( $c_note, 'keep-operator-note' ) );

		$auto_key   = new \RAN\Tests\Secrets\InMemorySiteKeyStore( $active );
		$cloned_key = new \RAN\Tests\Secrets\InMemorySiteKeyStore( $cloned );
		$custom_key = new \RAN\Tests\Secrets\InMemorySiteKeyStore( $c_sidecar );

		try {
			$writer->write( $auto_cfg, $active );
			$writer->write( $clone_cfg, $cloned );
			$active_secrets = new SecretsFile( $active, array(), null, $auto_key );
			$active_secrets->save_credential(
				'gh',
				'auto_active',
				array(
					'label'         => 'Active',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'auto-active-secret'
			);
			$shared_key = $auto_key->load( false );
			self::assertIsString( $shared_key );
			self::assertTrue( copy( $active, $cloned ) );
			self::assertTrue( copy( $active . '.lock', $cloned . '.lock' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match Booster's 0600 permissions on the cloned sibling store.
			self::assertTrue( chmod( $cloned, 0600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match Booster's 0600 permissions on the cloned sibling lock file.
			self::assertTrue( chmod( $cloned . '.lock', 0600 ) );
			$cloned_key->seed( $shared_key );
			$active_temp = dirname( $active ) . '/.ran-booster-abcdef0123456789abcdef01';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed crash temp file in active automatic leaf.
			self::assertNotFalse( file_put_contents( $active_temp, 'crashed-auto-write' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions on simulated crash temp file.
			self::assertTrue( chmod( $active_temp, 0600 ) );

			// Uninstalling this site removes ONLY its active leaf and preserves the same-key cloned sibling, deny stubs and .ran-booster root.
			$this->remover( $active_secrets, $writer, $auto_cfg )->remove();

			self::assertDirectoryDoesNotExist( dirname( $active ) );
			self::assertFileExists( $cloned );
			self::assertFileExists( $cloned . '.lock' );
			self::assertFileExists( $htaccess );
			self::assertFileExists( $index_php );
			self::assertDirectoryExists( $base );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify Booster removed its owned automatic wp-config.php definition.
			self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', (string) file_get_contents( $auto_cfg ) );

			// Uninstalling the last remaining site in .ran-booster/ removes its active leaf, unmodified deny stubs and empty root.
			$this->setUp();
			$cloned_secrets = new SecretsFile( $cloned, array(), null, $cloned_key );
			$this->remover( $cloned_secrets, $writer, $clone_cfg )->remove();

			self::assertDirectoryDoesNotExist( dirname( $cloned ) );
			self::assertFileDoesNotExist( $htaccess );
			self::assertFileDoesNotExist( $index_php );
			self::assertDirectoryDoesNotExist( $base );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify Booster removed the second owned automatic wp-config.php definition.
			self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', (string) file_get_contents( $clone_cfg ) );

			// Reset DB fixture and uninstall an operator-configured custom storage directory.
			$this->setUp();
			$custom_secrets = new SecretsFile( $c_sidecar, array(), null, $custom_key );
			$custom_secrets->save_credential(
				'gh',
				'custom_cred',
				array(
					'label'         => 'Custom',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'custom-secret'
			);

			$this->remover( $custom_secrets, $writer, $c_cfg )->remove();

			self::assertFileDoesNotExist( $c_sidecar );
			self::assertFileDoesNotExist( $c_sidecar . '.lock' );
			self::assertFileDoesNotExist( $c_temp );
			self::assertFileExists( $c_note );
			self::assertDirectoryExists( $custom );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify operator-authored wp-config.php definition stays intact.
			self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', (string) file_get_contents( $c_cfg ) );
		} finally {
			\RAN\Tests\Secrets\InMemorySiteKeyStore::reset( $active );
			\RAN\Tests\Secrets\InMemorySiteKeyStore::reset( $cloned );
			\RAN\Tests\Secrets\InMemorySiteKeyStore::reset( $c_sidecar );
			foreach ( array( $auto_cfg, $auto_cfg . '.ran-booster.lock', $clone_cfg, $clone_cfg . '.ran-booster.lock', $c_cfg, $c_cfg . '.ran-booster.lock', $c_note, $c_temp, $c_sidecar, $c_sidecar . '.lock', $active, $active . '.lock', dirname( $active ) . '/.ran-booster-abcdef0123456789abcdef01', $cloned, $cloned . '.lock', $htaccess, $index_php ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files.
					unlink( $file );
				}
			}
			foreach ( array( dirname( $active ), dirname( $cloned ), $base, $custom, $root ) as $directory ) {
				if ( is_dir( $directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories.
					rmdir( $directory );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_ciphertext_removal_preserves_lock_key_and_owned_configuration_for_retry(): void {
		$this->setUp();
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-fail-unlink-' . bin2hex( random_bytes( 6 ) );
		$base      = $root . '/.ran-booster';
		$active    = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$htaccess  = $base . '/.htaccess';
		$auto_cfg  = $root . '/wp-config.php';
		$writer    = new WpConfigSecretsPathWriter();
		$key_store = new \RAN\Tests\Secrets\InMemorySiteKeyStore( $active );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic storage fixture.
		self::assertTrue( mkdir( dirname( $active ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed automatic wp-config.php and deny stub.
		self::assertNotFalse( file_put_contents( $auto_cfg, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed deny stub.
		self::assertNotFalse( file_put_contents( $htaccess, "Require all denied\n" ) );

		$fail_ciphertext = true;
		$secrets         = new class( $active, $key_store, $fail_ciphertext ) extends SecretsFile {
			private bool $fail_ciphertext;

			public function __construct( string $path, SiteKeyStore $key_store, bool &$fail_ciphertext ) {
				$this->fail_ciphertext = &$fail_ciphertext;
				parent::__construct( $path, array(), null, $key_store );
			}

			protected function remove_file( string $path ): bool {
				if ( $this->fail_ciphertext && $path === $this->path() ) {
					return false;
				}

				return parent::remove_file( $path );
			}
		};

		try {
			$writer->write( $auto_cfg, $active );
			$secrets->save_credential(
				'gh',
				'active_cred',
				array(
					'label'         => 'Active',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'retry-secret-canary'
			);

			$remover = $this->remover( $secrets, $writer, $auto_cfg );
			try {
				$remover->remove();
				self::fail( 'Failed ciphertext removal must abort uninstall before discarding key or configuration.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertStringContainsString( 'Could not remove the encrypted Booster secrets file safely.', $failure->getMessage() );
			}

			self::assertFileExists( $active );
			self::assertFileExists( $active . '.lock' );
			self::assertNotNull( $key_store->load( false ) );
			self::assertSame( 'retry-secret-canary', $secrets->credential_material( 'gh', 'active_cred' )['secret'] ?? null );
			self::assertTrue( $writer->has_owned_definition( $auto_cfg, $active ) );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertFileExists( $htaccess );
			self::assertDirectoryExists( $base );

			// Retry succeeds once ciphertext removal succeeds.
			$fail_ciphertext = false;
			$remover->remove();

			self::assertFileDoesNotExist( $active );
			self::assertFileDoesNotExist( $active . '.lock' );
			self::assertNull( $key_store->load( false ) );
			self::assertDirectoryDoesNotExist( dirname( $active ) );
			self::assertFileDoesNotExist( $htaccess );
			self::assertDirectoryDoesNotExist( $base );
			self::assertFalse( $writer->has_owned_definition( $auto_cfg, $active ) );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		} finally {
			\RAN\Tests\Secrets\InMemorySiteKeyStore::reset( $active );
			foreach ( array( $auto_cfg, $auto_cfg . '.ran-booster.lock', $active, $active . '.lock', $htaccess ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files.
					unlink( $file );
				}
			}
			foreach ( array( dirname( $active ), $base, $root ) as $directory ) {
				if ( is_dir( $directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories.
					rmdir( $directory );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_temporary_file_removal_preserves_lock_key_and_owned_configuration_for_retry(): void {
		$this->setUp();
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-fail-temp-' . bin2hex( random_bytes( 6 ) );
		$base      = $root . '/.ran-booster';
		$active    = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$temp_file = dirname( $active ) . '/.ran-booster-abcdef0123456789abcdef01';
		$htaccess  = $base . '/.htaccess';
		$auto_cfg  = $root . '/wp-config.php';
		$writer    = new WpConfigSecretsPathWriter();
		$key_store = new \RAN\Tests\Secrets\InMemorySiteKeyStore( $active );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic storage fixture.
		self::assertTrue( mkdir( dirname( $active ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed automatic wp-config.php and deny stub.
		self::assertNotFalse( file_put_contents( $auto_cfg, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed deny stub.
		self::assertNotFalse( file_put_contents( $htaccess, "Require all denied\n" ) );

		$fail_temp = true;
		$secrets   = new class( $active, $key_store, $temp_file, $fail_temp ) extends SecretsFile {
			private bool $fail_temp;

			public function __construct(
				string $path,
				SiteKeyStore $key_store,
				private readonly string $blocked_temp,
				bool &$fail_temp
			) {
				$this->fail_temp = &$fail_temp;
				parent::__construct( $path, array(), null, $key_store );
			}

			protected function remove_file( string $path ): bool {
				if ( $this->fail_temp && $path === $this->blocked_temp ) {
					return false;
				}

				return parent::remove_file( $path );
			}
		};

		try {
			$writer->write( $auto_cfg, $active );
			$secrets->save_credential(
				'gh',
				'active_cred',
				array(
					'label'         => 'Active',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'retry-temp-secret-canary'
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed verified crash temporary file whose unlink fails on first attempt.
			self::assertNotFalse( file_put_contents( $temp_file, 'crashed-temp' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions so uninstall sweep targets this file.
			self::assertTrue( chmod( $temp_file, 0600 ) );

			$remover = $this->remover( $secrets, $writer, $auto_cfg );
			try {
				$remover->remove();
				self::fail( 'Failed temporary-file removal must abort uninstall before discarding key or configuration.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertStringContainsString( 'temporary encrypted Booster secrets files safely', $failure->getMessage() );
			}

			self::assertFileExists( $temp_file );
			self::assertFileExists( $active );
			self::assertFileExists( $active . '.lock' );
			self::assertNotNull( $key_store->load( false ) );
			self::assertSame( 'retry-temp-secret-canary', $secrets->credential_material( 'gh', 'active_cred' )['secret'] ?? null );
			self::assertTrue( $writer->has_owned_definition( $auto_cfg, $active ) );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertFileExists( $htaccess );
			self::assertDirectoryExists( $base );

			// Retry succeeds once temporary-file removal succeeds.
			$fail_temp = false;
			$remover->remove();

			self::assertFileDoesNotExist( $temp_file );
			self::assertFileDoesNotExist( $active );
			self::assertFileDoesNotExist( $active . '.lock' );
			self::assertNull( $key_store->load( false ) );
			self::assertDirectoryDoesNotExist( dirname( $active ) );
			self::assertFileDoesNotExist( $htaccess );
			self::assertDirectoryDoesNotExist( $base );
			self::assertFalse( $writer->has_owned_definition( $auto_cfg, $active ) );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		} finally {
			\RAN\Tests\Secrets\InMemorySiteKeyStore::reset( $active );
			foreach ( array( $auto_cfg, $auto_cfg . '.ran-booster.lock', $temp_file, $active, $active . '.lock', $htaccess ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files.
					unlink( $file );
				}
			}
			foreach ( array( dirname( $active ), $base, $root ) as $directory ) {
				if ( is_dir( $directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories.
					rmdir( $directory );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_inconclusive_managed_storage_inspection_keeps_owned_configuration_for_retry(): void {
		$this->setUp();
		unset( $GLOBALS['ran_booster_uninstall_options'][ SiteKeyStore::OPTION_NAME ] );
		$root    = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-safety-' . bin2hex( random_bytes( 6 ) );
		$site    = $root . '/private-storage';
		$sidecar = $site . '/ran-booster-store.json';
		$config  = $root . '/wp-config.php';
		$writer  = new WpConfigSecretsPathWriter();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this randomized disposable storage topology.
		self::assertTrue( mkdir( $site, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable config with the actual writer marker.
		self::assertNotFalse( file_put_contents( $config, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		$writer->write( $config, $sidecar );
		$remover = $this->remover( new SecretsFile( $sidecar ), $writer, $config );

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model a temporarily uninspectable private storage directory.
			self::assertTrue( chmod( $site, 0300 ) );
			clearstatcache();
			try {
				$remover->remove();
				self::fail( 'Unverified managed storage should keep its configuration for retry.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( 'The encrypted Booster secrets directory is not secure and writable.', $failure->getMessage() );
			}

			self::assertTrue( $writer->has_owned_definition( $config, $sidecar ) );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore fixture permissions before retrying normal uninstall.
			self::assertTrue( chmod( $site, 0700 ) );
			clearstatcache();
			$remover->remove();
			self::assertFalse( $writer->has_owned_definition( $config, $sidecar ) );
			self::assertDirectoryExists( $site );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable configuration.
			unlink( $config );
			foreach ( array( $site, $root ) as $directory ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable directories created by this test.
				rmdir( $directory );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_missing_key_and_untraversable_ancestor_keep_the_owned_setting_until_absence_is_verified(): void {
		$this->setUp();
		unset( $GLOBALS['ran_booster_uninstall_options'][ SiteKeyStore::OPTION_NAME ] );
		$root     = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-absence-' . bin2hex( random_bytes( 6 ) );
		$ancestor = $root . '/private-account';
		$leaf     = $ancestor . '/absent-leaf';
		$sidecar  = $leaf . '/ran-booster-store.json';
		$config   = $root . '/wp-config.php';
		$writer   = new WpConfigSecretsPathWriter();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable ancestor only so the leaf is genuinely absent on retry.
		self::assertTrue( mkdir( $ancestor, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the exact fixture configuration.
		self::assertNotFalse( file_put_contents( $config, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		$writer->write( $config, $sidecar );

		try {
			$remover = $this->remover( new SecretsFile( $sidecar ), $writer, $config );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model an ancestor temporarily unavailable for traversal.
			self::assertTrue( chmod( $ancestor, 0600 ) );
			clearstatcache( true );
			try {
				$remover->remove();
				self::fail( 'Indeterminate absence must stop uninstall.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( 'The encrypted Booster secrets files could not be verified.', $failure->getMessage() );
			}

			self::assertTrue( $writer->has_owned_definition( $config, $sidecar ) );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore fixture traversal before testing verified absence on a fresh removal.
			self::assertTrue( chmod( $ancestor, 0700 ) );
			clearstatcache( true );
			$remover->remove();
			self::assertFalse( $writer->has_owned_definition( $config, $sidecar ) );
			self::assertDirectoryDoesNotExist( $leaf );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
			$this->remover( $this->secrets( null ), $writer, $config )->remove();
			self::assertDirectoryExists( $ancestor );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable configuration.
			unlink( $config );
			foreach ( array( $ancestor, $root ) as $directory ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable directories created by this test.
				rmdir( $directory );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_clear_updater_state_deletes_only_booster_owned_updater_options_and_preserves_standalone_consumers(): void {
		$this->setUp();
		$this->database->packages = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
			array(
				'package_type' => 1,
				'package'      => 'branch-plugin/branch-plugin.php',
				'source'       => \RAN\PackageSource::BRANCH->value,
			),
			array(
				'package_type' => 2,
				'package'      => 'acme-theme',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$renamed_core             = $this->updater_authority_option( 'plugin', 'renamed-booster', 'ran-booster.php' );
		$managed_plugin           = $this->updater_authority_option( 'plugin', 'acme-plugin', 'acme-plugin.php' );
		$managed_theme            = $this->updater_authority_option( 'theme', 'acme-theme', 'style.css' );
		$extension_bb             = $this->updater_authority_option( 'plugin', 'ran-booster-bitbucket', 'ran-booster-bitbucket.php' );
		$extension_mig            = $this->updater_authority_option( 'plugin', 'ran-booster-wp-pusher-migrator', 'ran-booster-wp-pusher-migrator.php' );
		$standalone_plugin        = $this->updater_authority_option( 'plugin', 'standalone-consumer', 'standalone-consumer.php' );
		$standalone_theme         = $this->updater_authority_option( 'theme', 'standalone-theme', 'style.css' );
		$branch_plugin            = $this->updater_authority_option( 'plugin', 'branch-plugin', 'branch-plugin.php' );

		$GLOBALS['ran_booster_uninstall_options'][ $renamed_core ]      = 'core-renamed';
		$GLOBALS['ran_booster_uninstall_options'][ $managed_plugin ]    = 'managed-plugin';
		$GLOBALS['ran_booster_uninstall_options'][ $managed_theme ]     = 'managed-theme';
		$GLOBALS['ran_booster_uninstall_options'][ $extension_bb ]      = 'extension-bb';
		$GLOBALS['ran_booster_uninstall_options'][ $extension_mig ]     = 'extension-migrator';
		$GLOBALS['ran_booster_uninstall_options'][ $standalone_plugin ] = 'standalone-plugin-state';
		$GLOBALS['ran_booster_uninstall_options'][ $standalone_theme ]  = 'standalone-theme-state';
		$GLOBALS['ran_booster_uninstall_options'][ $branch_plugin ]     = 'branch-plugin-state';

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		foreach ( array( $this->updater_authority_option(), $renamed_core, $managed_plugin, $managed_theme, $extension_bb, $extension_mig ) as $removed ) {
			self::assertArrayNotHasKey( $removed, $GLOBALS['ran_booster_uninstall_options'] );
			self::assertContains( $removed, $GLOBALS['ran_booster_uninstall_deleted_options'] );
		}
		self::assertSame( 'standalone-plugin-state', $GLOBALS['ran_booster_uninstall_options'][ $standalone_plugin ] );
		self::assertSame( 'standalone-theme-state', $GLOBALS['ran_booster_uninstall_options'][ $standalone_theme ] );
		self::assertSame( 'branch-plugin-state', $GLOBALS['ran_booster_uninstall_options'][ $branch_plugin ] );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
		self::assertNotContains( $standalone_plugin, $GLOBALS['ran_booster_uninstall_deleted_options'] );
		self::assertNotContains( $standalone_theme, $GLOBALS['ran_booster_uninstall_deleted_options'] );
		self::assertNotContains( $branch_plugin, $GLOBALS['ran_booster_uninstall_deleted_options'] );
	}

	/** @return iterable<string, array{string}> */
	public static function package_inventory_read_failures(): iterable {
		yield 'table existence lookup failure' => array( "CAST('wp_ran_booster_packages' AS BINARY)" );
		yield 'package inventory select failure' => array( 'SELECT package_type, package, release_configuration FROM `wp_ran_booster_packages`' );
	}

	#[DataProvider( 'package_inventory_read_failures' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_package_inventory_read_failure_aborts_before_dropping_tables_and_allows_retry( string $failure_contains ): void {
		$this->setUp();
		$this->database->packages = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$managed_option           = $this->updater_authority_option( 'plugin', 'acme-plugin', 'acme-plugin.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $managed_option ]   = 'managed-plugin';
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		$this->database->read_failure_contains                         = $failure_contains;
		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );

		try {
			$remover->remove();
			self::fail( 'A package inventory read failure must abort uninstall before dropping tables.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster updater state could not be removed.', $failure->getMessage() );
		}

		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertArrayHasKey( $managed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayHasKey( 'acme-plugin/acme-plugin.php', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );

		$this->database->read_failure_contains = null;
		$remover->remove();
		self::assertArrayNotHasKey( $managed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_clear_user_metadata_uses_delete_metadata_and_evicts_user_meta_cache(): void {
		$this->setUp();
		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		$expected_keys  = array(
			DevelopmentSafetyNoticeController::USER_META_KEY,
			\RAN\Admin\CoreSelfUpdateDevelopmentNotice::USER_META_KEY,
			CredentialExpiryNotice::USER_META_KEY,
			DeploymentAdminPresenter::USER_META_KEY,
			\RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY,
			\RAN\Admin\Interaction\SignedAdminInteractionFlow::MESSAGE_META_KEY,
		);
		$expected_calls = array_map(
			static fn ( string $key ): array => array(
				'meta_type'  => 'user',
				'object_id'  => 0,
				'meta_key'   => $key,
				'meta_value' => '',
				'delete_all' => true,
			),
			$expected_keys
		);

		self::assertSame( $expected_calls, $GLOBALS['ran_booster_uninstall_deleted_metadata'] );
		self::assertSame( array( 'unrelated_meta' => array( 4 ) ), $this->database->user_meta );
		foreach ( array( 1, 2, 3, 5, 6, 7 ) as $user_id ) {
			self::assertSame( array(), $GLOBALS['ran_booster_uninstall_user_meta_cache'][ $user_id ] );
		}
		self::assertSame( array( 'unrelated_meta' => 'kept' ), $GLOBALS['ran_booster_uninstall_user_meta_cache'][4] );
		foreach ( $this->database->writes as $write ) {
			self::assertStringNotContainsString( 'DELETE FROM `wp_usermeta`', $write );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_undeletable_user_meta_or_verification_read_failure_aborts_and_allows_retry(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_undeletable_user_meta'] = CredentialExpiryNotice::USER_META_KEY;
		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );

		try {
			$remover->remove();
			self::fail( 'Surviving Booster user meta must abort uninstall.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster user notices could not be removed.', $failure->getMessage() );
		}

		self::assertArrayHasKey( CredentialExpiryNotice::USER_META_KEY, $this->database->user_meta );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );

		$GLOBALS['ran_booster_uninstall_undeletable_user_meta'] = null;
		$this->database->read_failure_contains                  = "CAST('" . DeploymentAdminPresenter::USER_META_KEY . "' AS BINARY)";
		try {
			$remover->remove();
			self::fail( 'Unverifiable user meta absence must abort uninstall.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster user notices could not be removed.', $failure->getMessage() );
		}

		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );

		$this->database->read_failure_contains = null;
		$remover->remove();
		self::assertSame( array( 'unrelated_meta' => array( 4 ) ), $this->database->user_meta );
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
	}

	/** @return iterable<string, array{bool}> */
	public static function site_modes(): iterable {
		yield 'single site' => array( false );
		yield 'converted multisite' => array( true );
	}

	#[DataProvider( 'site_modes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uninstall_prunes_only_current_booster_owned_update_transient_entries( bool $multisite ): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite']                    = $multisite;
		$this->database->packages                                      = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
			array(
				'package_type' => 1,
				'package'      => 'branch-plugin/branch-plugin.php',
				'source'       => \RAN\PackageSource::BRANCH->value,
			),
			array(
				'package_type' => 2,
				'package'      => 'acme-theme',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
			array(
				'package_type' => 2,
				'package'      => 'branch-theme',
				'source'       => \RAN\PackageSource::BRANCH->value,
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked'                           => 1770000000,
			'checked'                                => array(
				'renamed-booster/ran-booster.php' => '1.0.0-beta.54',
				'acme-plugin/acme-plugin.php'     => '1.0.0',
				'standalone/standalone.php'       => '2.0.0',
			),
			'response'                               => array(
				'ran-booster/ran-booster.php'     => (object) array( 'new_version' => '1.0.0-beta.55' ),
				'renamed-booster/ran-booster.php' => (object) array( 'new_version' => '1.0.0-beta.55' ),
				'ran-booster-bitbucket/ran-booster-bitbucket.php' => (object) array( 'new_version' => '0.1.0-beta.22' ),
				'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' => (object) array( 'new_version' => '0.1.0-beta.12' ),
				'acme-plugin/acme-plugin.php'     => (object) array( 'new_version' => '1.1.0' ),
				'branch-plugin/branch-plugin.php' => (object) array( 'new_version' => '1.0.1' ),
				'standalone/standalone.php'       => (object) array( 'new_version' => '2.1.0' ),
			),
			'no_update'                              => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.0.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '2.0.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'renamed-booster/ran-booster.php' => array( 'checked' => '1.0.0-beta.54' ),
				'ran-booster-bitbucket/ran-booster-bitbucket.php' => array( 'checked' => '0.1.0-beta.21' ),
				'acme-plugin/acme-plugin.php'     => array( 'checked' => '1.0.0' ),
				'standalone/standalone.php'       => array( 'checked' => '2.0.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = (object) array(
			'last_checked'                           => 1770000000,
			'checked'                                => array(
				'acme-theme'       => '1.0.0',
				'standalone-theme' => '3.0.0',
			),
			'response'                               => array(
				'acme-theme'       => array( 'new_version' => '1.2.0' ),
				'branch-theme'     => array( 'new_version' => '1.0.1' ),
				'standalone-theme' => array( 'new_version' => '3.1.0' ),
			),
			'no_update'                              => array(
				'acme-theme'       => array( 'new_version' => '1.0.0' ),
				'standalone-theme' => array( 'new_version' => '3.0.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'acme-theme'       => array( 'checked' => '1.0.0' ),
				'standalone-theme' => array( 'checked' => '3.0.0' ),
			),
		);

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		$plugins = $GLOBALS['ran_booster_uninstall_transients']['update_plugins'];
		self::assertSame( 1770000000, $plugins->last_checked );
		self::assertSame(
			array( 'branch-plugin/branch-plugin.php', 'standalone/standalone.php' ),
			array_keys( $plugins->response )
		);
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $plugins->no_update ) );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $plugins->ran_wp_release_updater_metadata_offers ) );

		$themes = $GLOBALS['ran_booster_uninstall_transients']['update_themes'];
		self::assertSame( 1770000000, $themes->last_checked );
		self::assertSame( array( 'branch-theme', 'standalone-theme' ), array_keys( $themes->response ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $themes->no_update ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $themes->ran_wp_release_updater_metadata_offers ) );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_site_options'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_filtered_transient_calls'] );
		if ( $multisite ) {
			self::assertContains(
				array(
					'key'   => '1:_site_transient_update_plugins',
					'group' => 'site-options',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
			self::assertContains(
				array(
					'key'   => '1:notoptions',
					'group' => 'site-options',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
			self::assertContains(
				array(
					'key'   => 'update_plugins',
					'group' => 'site-transient',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
			self::assertContains(
				array(
					'key'   => '1:_site_transient_update_themes',
					'group' => 'site-options',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
		} else {
			self::assertContains(
				array(
					'key'   => '_site_transient_update_plugins',
					'group' => 'options',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
			self::assertContains(
				array(
					'key'   => 'alloptions',
					'group' => 'options',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
			self::assertContains(
				array(
					'key'   => 'notoptions',
					'group' => 'options',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
			self::assertContains(
				array(
					'key'   => '_site_transient_update_themes',
					'group' => 'options',
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
		}
		self::assertSame( 'wordpress-lock', $GLOBALS['ran_booster_uninstall_transients']['auto_updater.lock'] );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_transients']['unrelated_transient'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_absent_packages_table_still_prunes_core_and_extensions_without_deleting_theme_transient(): void {
		$this->setUp();
		$this->database->tables                                        = array_values( array_diff( $this->database->tables, array( 'wp_ran_booster_packages' ) ) );
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'renamed-booster/ran-booster.php' => (object) array( 'new_version' => '1.0.0-beta.55' ),
				'ran-booster-bitbucket/ran-booster-bitbucket.php' => (object) array( 'new_version' => '0.1.0-beta.22' ),
				'standalone/standalone.php'       => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'standalone-theme' => array( 'new_version' => '3.1.0' ),
			),
		);

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		self::assertSame(
			array( 'standalone/standalone.php' ),
			array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response )
		);
		self::assertSame(
			array( 'standalone-theme' ),
			array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->response )
		);
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
	}

	/** @return iterable<string, array{string}> */
	public static function update_transient_names(): iterable {
		yield 'update_plugins' => array( 'update_plugins' );
		yield 'update_themes' => array( 'update_themes' );
	}

	#[DataProvider( 'update_transient_names' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_transient_write_failure_never_deletes_shared_transient_and_aborts_before_dropping_tables( string $transient_name ): void {
		$this->setUp();
		$this->database->packages                                      = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
			array(
				'package_type' => 2,
				'package'      => 'acme-theme',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked'                           => 1770000000,
			'response'                               => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '2.1.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'acme-plugin/acme-plugin.php' => array( 'checked' => '1.0.0' ),
				'standalone/standalone.php'   => array( 'checked' => '2.0.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = (object) array(
			'last_checked'                           => 1770000000,
			'response'                               => array(
				'acme-theme'       => array( 'new_version' => '1.2.0' ),
				'standalone-theme' => array( 'new_version' => '3.1.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'acme-theme'       => array( 'checked' => '1.0.0' ),
				'standalone-theme' => array( 'checked' => '3.0.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_unwritable_transient']         = $transient_name;
		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );

		try {
			$remover->remove();
			self::fail( 'A failed update transient write must abort uninstall before dropping tables.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster updater state could not be removed.', $failure->getMessage() );
		}

		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertSame( 1770000000, $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ]->last_checked );
		if ( 'update_plugins' === $transient_name ) {
			self::assertArrayHasKey( 'standalone/standalone.php', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response );
			self::assertArrayHasKey( 'standalone/standalone.php', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->ran_wp_release_updater_metadata_offers );
		} else {
			self::assertArrayHasKey( 'standalone-theme', $GLOBALS['ran_booster_uninstall_transients']['update_themes']->response );
			self::assertArrayHasKey( 'standalone-theme', $GLOBALS['ran_booster_uninstall_transients']['update_themes']->ran_wp_release_updater_metadata_offers );
		}

		$GLOBALS['ran_booster_uninstall_unwritable_transient'] = null;
		$remover->remove();
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->ran_wp_release_updater_metadata_offers ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->response ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->ran_wp_release_updater_metadata_offers ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unchanged_shared_transients_are_not_rewritten_during_uninstall(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'standalone/standalone.php' => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'standalone-theme' => array( 'new_version' => '3.1.0' ),
			),
		);

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_written_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uninstall_prunes_raw_stored_transients_without_running_transient_filters_and_fails_if_keys_remain(): void {
		$this->setUp();
		$this->database->packages                                      = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
			array(
				'package_type' => 2,
				'package'      => 'acme-theme',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked'                           => 1770000000,
			'response'                               => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '2.1.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'acme-plugin/acme-plugin.php' => array( 'checked' => '1.0.0' ),
				'standalone/standalone.php'   => array( 'checked' => '2.0.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'acme-theme'       => array( 'new_version' => '1.2.0' ),
				'standalone-theme' => array( 'new_version' => '3.1.0' ),
			),
		);
		// Hostile transient filters that hide standalone + Booster entries on read and re-inject Booster on write.
		$GLOBALS['ran_booster_uninstall_transient_read_filter']  = static function ( string $name, mixed $value ): mixed {
			unset( $name );
			if ( ! $value instanceof \stdClass ) {
				return $value;
			}
			$filtered           = clone $value;
			$filtered->response = array();
			return $filtered;
		};
		$GLOBALS['ran_booster_uninstall_transient_write_filter'] = static function ( string $name, mixed $value ): mixed {
			if ( 'update_plugins' === $name && $value instanceof \stdClass ) {
				$value->response['acme-plugin/acme-plugin.php'] = (object) array( 'new_version' => '1.1.0' );
			}
			return $value;
		};
		// First prove that even if a raw write reports true without actually clearing Booster keys, uninstall fails closed before dropping tables.
		$GLOBALS['ran_booster_uninstall_transient_persist_noop'] = 'update_plugins';
		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );

		try {
			$remover->remove();
			self::fail( 'Surviving Booster keys in raw transient storage must abort uninstall before dropping tables.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster updater state could not be removed.', $failure->getMessage() );
		}

		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_filtered_transient_calls'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_site_options'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertArrayHasKey( 'standalone/standalone.php', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response );

		$GLOBALS['ran_booster_uninstall_transient_persist_noop'] = null;
		$remover->remove();

		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_filtered_transient_calls'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_site_options'] );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->ran_wp_release_updater_metadata_offers ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->response ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
	}

	#[DataProvider( 'package_inventory_read_failures' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cancelled_package_inventory_query_with_blank_last_error_aborts_before_dropping_tables( string $cancelled_contains ): void {
		$this->setUp();
		$this->database->packages = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$managed_option           = $this->updater_authority_option( 'plugin', 'acme-plugin', 'acme-plugin.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $managed_option ]   = 'managed-plugin';
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		$this->database->cancelled_query_contains                      = $cancelled_contains;
		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );

		try {
			$remover->remove();
			self::fail( 'A cancelled query returning false with blank last_error must abort uninstall before dropping tables.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster updater state could not be removed.', $failure->getMessage() );
		}

		self::assertSame( '', $this->database->last_error );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertArrayHasKey( $managed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayHasKey( 'acme-plugin/acme-plugin.php', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response );

		$this->database->cancelled_query_contains = null;
		$remover->remove();
		self::assertArrayNotHasKey( $managed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_configured_package_root_deletes_canonical_updater_option_and_prunes_installed_transient_key(): void {
		$this->setUp();
		$plugin_config            = ( new \RAN\WordPress\ManagedReleaseConfiguration( 'canonical-example', 'example.php' ) )->to_json();
		$theme_config             = ( new \RAN\WordPress\ManagedReleaseConfiguration( 'canonical-theme', 'style.css' ) )->to_json();
		$this->database->packages = array(
			array(
				'package_type'          => 1,
				'package'               => 'installed-example/example.php',
				'source'                => \RAN\PackageSource::RELEASE_ASSET->value,
				'release_configuration' => $plugin_config,
			),
			array(
				'package_type'          => 2,
				'package'               => 'installed-theme',
				'source'                => \RAN\PackageSource::RELEASE_ASSET->value,
				'release_configuration' => $theme_config,
			),
		);
		$canonical_plugin_option  = $this->updater_authority_option( 'plugin', 'canonical-example', 'example.php' );
		$installed_plugin_option  = $this->updater_authority_option( 'plugin', 'installed-example', 'example.php' );
		$canonical_theme_option   = $this->updater_authority_option( 'theme', 'canonical-theme', 'style.css' );
		$standalone_option        = $this->updater_authority_option( 'plugin', 'standalone-consumer', 'standalone-consumer.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $canonical_plugin_option ] = 'canonical-plugin-state';
		$GLOBALS['ran_booster_uninstall_options'][ $installed_plugin_option ] = 'installed-plugin-state';
		$GLOBALS['ran_booster_uninstall_options'][ $canonical_theme_option ]  = 'canonical-theme-state';
		$GLOBALS['ran_booster_uninstall_options'][ $standalone_option ]       = 'standalone-state';
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins']        = (object) array(
			'last_checked'                           => 1770000000,
			'response'                               => array(
				'installed-example/example.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone-consumer/standalone-consumer.php' => (object) array( 'new_version' => '2.1.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'installed-example/example.php' => array( 'checked' => '1.0.0' ),
				'standalone-consumer/standalone-consumer.php' => array( 'checked' => '2.0.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']         = (object) array(
			'last_checked'                           => 1770000000,
			'response'                               => array(
				'installed-theme'  => array( 'new_version' => '1.2.0' ),
				'standalone-theme' => array( 'new_version' => '3.1.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'installed-theme'  => array( 'checked' => '1.0.0' ),
				'standalone-theme' => array( 'checked' => '3.0.0' ),
			),
		);

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		self::assertArrayNotHasKey( $canonical_plugin_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $installed_plugin_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $canonical_theme_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'standalone-state', $GLOBALS['ran_booster_uninstall_options'][ $standalone_option ] );
		self::assertNotContains( $standalone_option, $GLOBALS['ran_booster_uninstall_deleted_options'] );
		self::assertSame( array( 'standalone-consumer/standalone-consumer.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertSame( array( 'standalone-consumer/standalone-consumer.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->ran_wp_release_updater_metadata_offers ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->response ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->ran_wp_release_updater_metadata_offers ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_divergent_metadata_file_alias_is_not_derived_and_preserves_independent_option(): void {
		$this->setUp();
		$plugin_config            = ( new \RAN\WordPress\ManagedReleaseConfiguration( 'canonical-example', 'divergent-header.php' ) )->to_json();
		$this->database->packages = array(
			array(
				'package_type'          => 1,
				'package'               => 'installed-example/installed-entry.php',
				'source'                => \RAN\PackageSource::RELEASE_ASSET->value,
				'release_configuration' => $plugin_config,
			),
		);
		$installed_option         = $this->updater_authority_option( 'plugin', 'installed-example', 'installed-entry.php' );
		$canonical_option         = $this->updater_authority_option( 'plugin', 'canonical-example', 'installed-entry.php' );
		$divergent_option         = $this->updater_authority_option( 'plugin', 'canonical-example', 'divergent-header.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $installed_option ] = 'installed-state';
		$GLOBALS['ran_booster_uninstall_options'][ $canonical_option ] = 'canonical-state';
		$GLOBALS['ran_booster_uninstall_options'][ $divergent_option ] = 'independent-state';

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		self::assertArrayNotHasKey( $installed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $canonical_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'independent-state', $GLOBALS['ran_booster_uninstall_options'][ $divergent_option ] );
		self::assertNotContains( $divergent_option, $GLOBALS['ran_booster_uninstall_deleted_options'] );
	}

	#[DataProvider( 'site_modes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_authoritative_transient_db_read_failure_aborts_before_dropping_tables( bool $multisite ): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite']                    = $multisite;
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'renamed-booster/ran-booster.php' => (object) array( 'new_version' => '1.0.0-beta.55' ),
				'standalone/standalone.php'       => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		$this->database->read_failure_contains                         = '_site_transient_update_plugins';
		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );

		try {
			$remover->remove();
			self::fail( 'An authoritative update-transient read error must abort uninstall before dropping tables.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster updater state could not be removed.', $failure->getMessage() );
		}

		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_filtered_transient_calls'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_site_options'] );

		$this->database->read_failure_contains = null;
		$remover->remove();
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_external_object_cache_leaves_shared_update_transients_untouched_while_completing_cleanup(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_ext_object_cache'] = true;
		$this->database->packages                          = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
			array(
				'package_type' => 2,
				'package'      => 'acme-theme',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$plugin_authority_option                           = $this->updater_authority_option( 'plugin', 'acme-plugin', 'acme-plugin.php' );
		$theme_authority_option                            = $this->updater_authority_option( 'theme', 'acme-theme', 'style.css' );
		$standalone_option                                 = $this->updater_authority_option( 'plugin', 'standalone', 'standalone.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $plugin_authority_option ] = 'plugin-state';
		$GLOBALS['ran_booster_uninstall_options'][ $theme_authority_option ]  = 'theme-state';
		$GLOBALS['ran_booster_uninstall_options'][ $standalone_option ]       = 'standalone-state';
		$plugin_transient = (object) array(
			'last_checked'                           => 1770000000,
			'response'                               => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '2.1.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'acme-plugin/acme-plugin.php' => array( 'checked' => '1.0.0' ),
				'standalone/standalone.php'   => array( 'checked' => '2.0.0' ),
			),
		);
		$theme_transient  = (object) array(
			'last_checked'                           => 1770000000,
			'response'                               => array(
				'acme-theme'       => array( 'new_version' => '1.2.0' ),
				'standalone-theme' => array( 'new_version' => '3.0.0' ),
			),
			'ran_wp_release_updater_metadata_offers' => array(
				'acme-theme'       => array( 'checked' => '1.0.0' ),
				'standalone-theme' => array( 'checked' => '2.9.0' ),
			),
		);
		$GLOBALS['ran_booster_uninstall_ext_cache_backend']['site-transient']['update_plugins'] = $plugin_transient;
		$GLOBALS['ran_booster_uninstall_ext_cache_backend']['site-transient']['update_themes']  = $theme_transient;

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		// External object cache lacks an atomic CAS primitive, so shared update transients remain untouched.
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_cache_gets'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_written_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_site_options'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_cache_deletes'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_filtered_transient_calls'] );
		self::assertSame(
			array( 'acme-plugin/acme-plugin.php', 'standalone/standalone.php' ),
			array_keys( $GLOBALS['ran_booster_uninstall_ext_cache_backend']['site-transient']['update_plugins']->response )
		);
		self::assertSame(
			array( 'acme-theme', 'standalone-theme' ),
			array_keys( $GLOBALS['ran_booster_uninstall_ext_cache_backend']['site-transient']['update_themes']->response )
		);

		// All other Booster cleanup still completes.
		self::assertArrayNotHasKey( $plugin_authority_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $theme_authority_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $this->updater_authority_option(), $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'standalone-state', $GLOBALS['ran_booster_uninstall_options'][ $standalone_option ] );
		self::assertSame( array( 'unrelated_meta' => array( 4 ) ), $this->database->user_meta );
		self::assertArrayNotHasKey( WordPressWorkerWakeup::HOOK, $GLOBALS['ran_booster_uninstall_cron'] );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertContains( 'wp_unrelated', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_duplicate_multisite_sitemeta_transient_rows_abort_before_dropping_tables(): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite']                    = true;
		$this->database->duplicate_sitemeta_transient                  = true;
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'renamed-booster/ran-booster.php' => (object) array( 'new_version' => '1.0.0-beta.55' ),
				'standalone/standalone.php'       => (object) array( 'new_version' => '2.1.0' ),
			),
		);

		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );

		try {
			$remover->remove();
			self::fail( 'Duplicate multisite sitemeta transient rows must abort uninstall before dropping tables.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster updater state could not be removed.', $failure->getMessage() );
		}

		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_written_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_site_options'] );
		self::assertSame(
			array( 'renamed-booster/ran-booster.php', 'standalone/standalone.php' ),
			array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response )
		);
	}

	#[DataProvider( 'site_modes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_concurrent_standalone_offer_update_is_preserved_by_cas_retry_and_persistent_contention_aborts( bool $multisite ): void {
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite']                    = $multisite;
		$this->database->packages                                      = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '3.0' ),
			),
		);
		$interleaved                             = false;
		$this->database->before_transient_update = static function ( string $name ) use ( &$interleaved ): void {
			if ( 'update_plugins' === $name && ! $interleaved ) {
				$interleaved = true;
				// Simulate a concurrent process updating the standalone offer from 3.0 to 3.1 before our CAS UPDATE runs.
				$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
					'last_checked' => 1770000005,
					'response'     => array(
						'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
						'standalone/standalone.php'   => (object) array( 'new_version' => '3.1' ),
					),
				);
			}
		};

		$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();

		self::assertSame( array( 'update_plugins', 'update_plugins' ), $GLOBALS['ran_booster_uninstall_written_transients'] );
		$stored = $GLOBALS['ran_booster_uninstall_transients']['update_plugins'];
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $stored->response ) );
		self::assertSame( '3.1', $stored->response['standalone/standalone.php']->new_version );
		self::assertSame( 1770000005, $stored->last_checked );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );

		// Persistent contention across all bounded CAS attempts must abort before dropping tables and preserve latest concurrent offer.
		$this->setUp();
		$GLOBALS['ran_booster_uninstall_multisite']                    = $multisite;
		$this->database->packages                                      = array(
			array(
				'package_type' => 1,
				'package'      => 'acme-plugin/acme-plugin.php',
				'source'       => \RAN\PackageSource::RELEASE_ASSET->value,
			),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
			'last_checked' => 1770000000,
			'response'     => array(
				'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
				'standalone/standalone.php'   => (object) array( 'new_version' => '3.0' ),
			),
		);
		$version                                 = 0;
		$this->database->before_transient_update = static function ( string $name ) use ( &$version ): void {
			if ( 'update_plugins' === $name ) {
				++$version;
				$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = (object) array(
					'last_checked' => 1770000000 + $version,
					'response'     => array(
						'acme-plugin/acme-plugin.php' => (object) array( 'new_version' => '1.1.0' ),
						'standalone/standalone.php'   => (object) array( 'new_version' => '3.' . $version ),
					),
				);
			}
		};

		try {
			$this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) )->remove();
			self::fail( 'Persistent CAS contention on update transient must abort uninstall before dropping tables.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster updater state could not be removed.', $failure->getMessage() );
		}

		self::assertCount( 3, $GLOBALS['ran_booster_uninstall_written_transients'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertSame( '3.3', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response['standalone/standalone.php']->new_version );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_single_site_uninstall_cleans_booster_state_while_preserving_deploy_owned_manual_config(): void {
		$this->setUp();
		require_once dirname( __DIR__ ) . '/Secrets/fixtures/shared-host-functions.php';
		$root        = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-deploy-manual-' . bin2hex( random_bytes( 6 ) );
		$operator    = $root . '/operator-storage';
		$sidecar     = $operator . '/ran-booster-store.json';
		$operator_fx = $operator . '/operator-note.txt';
		$config      = $root . '/wp-config.php';
		$writer      = new WpConfigSecretsPathWriter();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this test's disposable topology.
		self::assertTrue( mkdir( $operator, 0700, true ) );
		$contents = sprintf( "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n/* That's all, stop editing! Happy publishing. */\n", addcslashes( $operator, "\\'" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create the fixture config and unrelated operator file.
		self::assertNotFalse( file_put_contents( $config, $contents ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create an unrelated operator file that uninstall must preserve.
		self::assertNotFalse( file_put_contents( $operator_fx, 'keep' ) );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path'     => $config,
			'uid'      => posix_geteuid() + 10000,
			'gid'      => posix_getegid(),
			'writable' => false,
		);

		try {
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'path' )->willReturn( $sidecar );
			$secrets->expects( self::once() )->method( 'assert_managed_storage_deletable' );
			$secrets->expects( self::once() )->method( 'delete_managed_storage' );

			$this->remover( $secrets, $writer, $config )->remove();

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the deploy-owned manual wp-config.php survived untouched.
			self::assertSame( $contents, file_get_contents( $config ) );
			self::assertFileExists( $operator_fx );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
		} finally {
			unset( $GLOBALS['ran_booster_shared_host_stat'] );
			foreach ( array( $config, $operator_fx ) as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files.
					unlink( $file );
				}
			}
			foreach ( array( $operator, $root ) as $dir ) {
				if ( is_dir( $dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories.
					rmdir( $dir );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_single_site_uninstall_deletes_real_secrets_store_on_disk_while_preserving_deploy_owned_manual_config(): void {
		$this->setUp();
		require_once dirname( __DIR__ ) . '/Secrets/fixtures/shared-host-functions.php';

		$root        = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-deploy-real-' . bin2hex( random_bytes( 6 ) );
		$operator    = $root . '/operator-storage';
		$sidecar     = $operator . '/ran-booster-store.json';
		$lock        = $sidecar . '.lock';
		$operator_fx = $operator . '/operator-note.txt';
		$config      = $root . '/wp-config.php';
		$writer      = new WpConfigSecretsPathWriter();
		$key_store   = new \RAN\Tests\Secrets\InMemorySiteKeyStore( $root );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this test's disposable topology.
		self::assertTrue( mkdir( $operator, 0700, true ) );
		$contents = sprintf( "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n/* That's all, stop editing! Happy publishing. */\n", addcslashes( $operator, "\\'" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create the fixture config and unrelated operator file.
		self::assertNotFalse( file_put_contents( $config, $contents ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create an unrelated operator file that uninstall must preserve.
		self::assertNotFalse( file_put_contents( $operator_fx, 'keep' ) );

		$secrets = new SecretsFile( $sidecar, array(), null, $key_store );
		$secrets->save_credential(
			'alpha',
			'cred_one',
			array(
				'label'         => 'Alpha',
				'kind'          => 'token',
				'configuration' => array(),
			),
			'synthetic-token-value'
		);
		self::assertFileExists( $sidecar );
		self::assertFileExists( $lock );
		self::assertNotNull( $key_store->load( false ) );

		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path'     => $config,
			'uid'      => posix_geteuid() + 10000,
			'gid'      => posix_getegid(),
			'writable' => false,
		);

		try {
			$this->remover( $secrets, $writer, $config )->remove();

			self::assertFileDoesNotExist( $sidecar );
			self::assertFileDoesNotExist( $lock );
			self::assertNull( $key_store->load( false ) );
			self::assertFileExists( $operator_fx );
			self::assertDirectoryExists( $operator );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the deploy-owned manual wp-config.php survived untouched.
			self::assertSame( $contents, file_get_contents( $config ) );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
		} finally {
			\RAN\Tests\Secrets\InMemorySiteKeyStore::reset( $root );
			unset( $GLOBALS['ran_booster_shared_host_stat'] );
			foreach ( array( $sidecar, $lock, $config, $operator_fx ) as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files.
					unlink( $file );
				}
			}
			foreach ( array( $operator, $root ) as $dir ) {
				if ( is_dir( $dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories.
					rmdir( $dir );
				}
			}
		}
	}

	/** @return array<string, array{string}> */
	public static function deploy_owned_refused_config_cases(): array {
		return array(
			'owned automatic declaration' => array( "/* RAN Booster encrypted secrets storage. */\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '@dir' );\n" ),
			'inconclusive config read'    => array( "if ( true ) { define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '@dir' ); }\n" ),
		);
	}

	#[DataProvider( 'deploy_owned_refused_config_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_deploy_owned_automatic_or_inconclusive_config_aborts_before_cleanup( string $body ): void {
		$this->setUp();
		require_once dirname( __DIR__ ) . '/Secrets/fixtures/shared-host-functions.php';
		$root     = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-deploy-refuse-' . bin2hex( random_bytes( 6 ) );
		$operator = $root . '/operator-storage';
		$sidecar  = $operator . '/ran-booster-store.json';
		$config   = $root . '/wp-config.php';
		$writer   = new WpConfigSecretsPathWriter();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this test's disposable topology.
		self::assertTrue( mkdir( $operator, 0700, true ) );
		$contents = "<?php\n" . str_replace( '@dir', addcslashes( $operator, "\\'" ), $body ) . "/* That's all, stop editing! Happy publishing. */\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create the disposable fixture wp-config.php.
		self::assertNotFalse( file_put_contents( $config, $contents ) );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path'     => $config,
			'uid'      => posix_geteuid() + 10000,
			'gid'      => posix_getegid(),
			'writable' => false,
		);

		try {
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'path' )->willReturn( $sidecar );
			$secrets->expects( self::never() )->method( 'delete_managed_storage' );

			try {
				$this->remover( $secrets, $writer, $config )->remove();
				self::fail( 'Deploy-owned automatic or inconclusive wp-config.php must abort uninstall.' );
			} catch ( \RAN\Secrets\WpConfigPathWriteException $failure ) {
				self::assertSame( 'config_owner_invalid', $failure->reason() );
			}

			self::assertArrayHasKey( SiteKeyStore::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify wp-config.php survived untouched.
			self::assertSame( $contents, file_get_contents( $config ) );
		} finally {
			unset( $GLOBALS['ran_booster_shared_host_stat'] );
			if ( is_file( $config ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files.
				unlink( $config );
			}
			foreach ( array( $operator, $root ) as $dir ) {
				if ( is_dir( $dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories.
					rmdir( $dir );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_option_lookups_pair_sargable_and_binary_predicates_with_case_sensitivity(): void {
		$this->setUp();
		$uppercase_version = strtoupper( Database::VERSION_OPTION );
		$uppercase_notice  = strtoupper( \RAN\Admin\GitHubSupplierNotice::OPTION );
		$GLOBALS['ran_booster_uninstall_options'][ $uppercase_version ] = 'unrelated-version-case';
		$GLOBALS['ran_booster_uninstall_options'][ $uppercase_notice ]  = 'unrelated-notice-case';

		$remover = $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );
		$remover->remove();

		self::assertContains(
			"SELECT option_name FROM `wp_options` WHERE option_name = '" . Database::VERSION_OPTION . "' AND CAST(option_name AS BINARY) = CAST('" . Database::VERSION_OPTION . "' AS BINARY)",
			$this->database->reads
		);
		self::assertContains(
			"SELECT option_name FROM `wp_options` WHERE option_name = '" . Database::VERSION_OPTION . "' AND CAST(option_name AS BINARY) = CAST('" . Database::VERSION_OPTION . "' AS BINARY) LIMIT 1",
			$this->database->reads
		);
		self::assertContains(
			"SELECT option_name FROM `wp_options` WHERE option_name = '" . $this->updater_authority_option() . "' AND CAST(option_name AS BINARY) = CAST('" . $this->updater_authority_option() . "' AS BINARY) LIMIT 1",
			$this->database->reads
		);
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( \RAN\Admin\GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'unrelated-version-case', $GLOBALS['ran_booster_uninstall_options'][ $uppercase_version ] );
		self::assertSame( 'unrelated-notice-case', $GLOBALS['ran_booster_uninstall_options'][ $uppercase_notice ] );

		// Repeat cleanup with journal table already dropped: uppercase variant must not match Database::VERSION_OPTION.
		$remover->remove();
		self::assertSame( 'unrelated-version-case', $GLOBALS['ran_booster_uninstall_options'][ $uppercase_version ] );
		self::assertSame( 'unrelated-notice-case', $GLOBALS['ran_booster_uninstall_options'][ $uppercase_notice ] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uninstall_cleans_leftover_ephemeral_cas_lease_options_byte_exact_and_evicts_cache(): void {
		$webhook_lock   = \RAN\Storage\AtomicStorage::WEBHOOK_LOCK_PREFIX . str_repeat( 'a', 32 );
		$notice_lock    = \RAN\Storage\AtomicStorage::NOTICE_LOCK_PREFIX . str_repeat( 'b', 32 );
		$webhook_replay = \RAN\Storage\AtomicStorage::WEBHOOK_REPLAY_PREFIX . str_repeat( 'e', 40 );
		$upper_webhook  = strtoupper( \RAN\Storage\AtomicStorage::WEBHOOK_LOCK_PREFIX ) . 'other';
		$upper_notice   = strtoupper( \RAN\Storage\AtomicStorage::NOTICE_LOCK_PREFIX ) . 'other';
		$upper_replay   = strtoupper( \RAN\Storage\AtomicStorage::WEBHOOK_REPLAY_PREFIX ) . 'other';
		$GLOBALS['ran_booster_uninstall_options'][ $webhook_lock ]   = '1796212920|' . str_repeat( 'c', 32 );
		$GLOBALS['ran_booster_uninstall_options'][ $notice_lock ]    = '1796212920|' . str_repeat( 'd', 32 );
		$GLOBALS['ran_booster_uninstall_options'][ $webhook_replay ] = '1796212920|' . str_repeat( 'f', 32 );
		$GLOBALS['ran_booster_uninstall_options'][ $upper_webhook ]  = 'keep-upper-webhook';
		$GLOBALS['ran_booster_uninstall_options'][ $upper_notice ]   = 'keep-upper-notice';
		$GLOBALS['ran_booster_uninstall_options'][ $upper_replay ]   = 'keep-upper-replay';
		$GLOBALS['ran_booster_uninstall_options']['unrelated_opt']   = 'keep';
		$GLOBALS['ran_booster_uninstall_cache_deletes']              = array();

		$database = new class( $this->database ) extends \wpdb {
			public function __construct( private readonly UninstallDatabase $inner ) {
				$this->prefix      = $inner->prefix;
				$this->base_prefix = $inner->base_prefix;
				$this->options     = $inner->options;
				$this->sitemeta    = $inner->sitemeta;
				$this->usermeta    = $inner->usermeta;
			}

			/**
			 * @param string $query
			 * @return int|bool
			 */
			public function query( $query ) {
				$sql = (string) $query;
				if ( 1 === preg_match( "/^DELETE FROM `wp_options` WHERE option_name LIKE '([^']+)%' AND CAST\\(option_name AS BINARY\\) LIKE CAST\\('([^']+)%' AS BINARY\\)$/", $sql, $matches )
					&& $matches[1] === $matches[2] ) {
					$this->inner->writes[] = $sql;
					if ( null !== $this->inner->failure_contains && str_contains( $sql, $this->inner->failure_contains ) ) {
						return false;
					}
					$prefix  = str_replace( array( '\\_', '\\%', '\\\\' ), array( '_', '%', '\\' ), stripslashes( $matches[1] ) );
					$deleted = 0;
					foreach ( array_keys( $GLOBALS['ran_booster_uninstall_options'] ) as $option_name ) {
						if ( is_string( $option_name ) && str_starts_with( $option_name, $prefix ) ) {
							unset( $GLOBALS['ran_booster_uninstall_options'][ $option_name ] );
							++$deleted;
						}
					}

					return $deleted;
				}

				$result            = $this->inner->query( $sql );
				$this->last_result = $this->inner->last_result;
				$this->last_error  = $this->inner->last_error;

				return $result;
			}

			public function get_charset_collate(): string {
				return $this->inner->get_charset_collate();
			}

			/** @param string $text */
			public function esc_like( $text ): string {
				return $this->inner->esc_like( $text );
			}

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): mixed {
				return $this->inner->prepare( $query, ...$args );
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): mixed {
				unset( $x, $y );
				return $this->inner->get_var( $query );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @param int         $y
			 */
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
				unset( $output, $y );
				return $this->inner->get_row( $query );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): mixed {
				unset( $output );
				return $this->inner->get_results( $query );
			}
		};

		$remover = new TestableLocalDataRemover(
			$this->secrets( null ),
			new TemporaryDebugCapture( null ),
			$this->createStub( WpConfigSecretsPathWriter::class ),
			$database,
			null
		);
		$remover->remove();

		self::assertArrayNotHasKey( $webhook_lock, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $notice_lock, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $webhook_replay, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'keep-upper-webhook', $GLOBALS['ran_booster_uninstall_options'][ $upper_webhook ] );
		self::assertSame( 'keep-upper-notice', $GLOBALS['ran_booster_uninstall_options'][ $upper_notice ] );
		self::assertSame( 'keep-upper-replay', $GLOBALS['ran_booster_uninstall_options'][ $upper_replay ] );
		self::assertSame( 'keep', $GLOBALS['ran_booster_uninstall_options']['unrelated_opt'] );
		self::assertContains(
			array(
				'key'   => 'alloptions',
				'group' => 'options',
			),
			$GLOBALS['ran_booster_uninstall_cache_deletes']
		);
		self::assertContains(
			array(
				'key'   => 'notoptions',
				'group' => 'options',
			),
			$GLOBALS['ran_booster_uninstall_cache_deletes']
		);

		// Failure during ephemeral lock prefix cleanup aborts uninstall cleanly.
		$this->database->failure_contains = $this->database->esc_like( \RAN\Storage\AtomicStorage::WEBHOOK_LOCK_PREFIX ) . '%';
		try {
			$remover->remove();
			self::fail( 'Failed ephemeral lock cleanup must abort uninstall.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Booster options could not be removed.', $failure->getMessage() );
		}
	}

	/** @return SecretsFile&\PHPUnit\Framework\MockObject\Stub */
	private function secrets( ?string $path ): SecretsFile {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( $path );

		return $secrets;
	}

	private function remover(
		SecretsFile $secrets,
		WpConfigSecretsPathWriter $writer,
		?string $config_path = null
	): LocalDataRemover {
		return new TestableLocalDataRemover(
			$secrets,
			new TemporaryDebugCapture( null ),
			$writer,
			$this->database,
			$config_path
		);
	}

	private function updater_authority_option(
		string $type = 'plugin',
		string $directory = 'ran-booster',
		string $file = 'ran-booster.php'
	): string {
		$target = implode( "\0", array( $type, $directory, $file ) );
		return 'ran_wp_gh_op_v1_' . substr( hash( 'sha256', $target ), 0, 32 );
	}
}
