<?php

declare(strict_types=1);

namespace RAN\Tests\Uninstall;

// Native fixture operations prove filesystem, ownership, and WP-CLI config-path boundaries.

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\Interaction\SignedAdminInteractionFlow;
use RAN\Admin\OnboardingPresenter;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Secrets\WpConfigPathWriteException;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\AtomicStorage;
use RAN\Storage\Database;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Uninstall\LocalDataRemover;
use RAN\Webhook\WebhookStateStore;
use RAN\WordPress\CoreSelfUpdateCheck;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once __DIR__ . '/../Support/WPError.php';
require_once __DIR__ . '/UninstallWordPressFunctions.php';

#[CoversClass( LocalDataRemover::class )]
final class LocalDataRemoverTest extends TestCase {

	private const DEFAULT_LAST_CHECKED = 1770000000;
	private const PRESERVED_TABLES     = array(
		'wp_ran_booster_rejected_admission_audit',
		'wp_ran_booster_native_update_activity',
		'wp_unrelated',
	);

	private UninstallDatabase $database;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->database = new UninstallDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused database double.
		$GLOBALS['wpdb'] = $this->database;

		foreach ( array( 'cron_calls', 'sitemeta', 'ext_cache_local', 'ext_cache_backend', 'cache_gets', 'cache_deletes', 'deleted_transients', 'deleted_site_options', 'written_transients', 'filtered_transient_calls', 'deleted_options', 'deleted_metadata', 'negative_cache' ) as $empty_list ) {
			$GLOBALS[ 'ran_booster_uninstall_' . $empty_list ] = array();
		}
		foreach ( array( 'transient_read_filter', 'transient_write_filter', 'unwritable_transient', 'transient_persist_noop', 'undeletable_option', 'undeletable_user_meta' ) as $nullable ) {
			$GLOBALS[ 'ran_booster_uninstall_' . $nullable ] = null;
		}
		foreach (
			array(
				'cron_result'             => 1,
				'multisite'               => false,
				'current_blog_id'         => 1,
				'main_site_id'            => 1,
				'network_id'              => 1,
				'ext_object_cache'        => false,
				'simulate_negative_cache' => false,
				'plugin_basename'         => 'renamed-booster/ran-booster.php',
				'user_meta_cache'         => array(
					1 => array( DevelopmentSafetyNoticeController::USER_META_KEY => '1' ),
					2 => array( CredentialExpiryNotice::USER_META_KEY => 'fp' ),
					3 => array( DeploymentAdminPresenter::USER_META_KEY => 'fp' ),
					4 => array( 'unrelated_meta' => 'kept' ),
					5 => array( FeedbackFlash::USER_META_KEY => 'flash' ),
					6 => array( CoreSelfUpdateDevelopmentNotice::USER_META_KEY => 'source-checkout-v1' ),
					7 => array( SignedAdminInteractionFlow::MESSAGE_META_KEY => 'msg' ),
				),
				'cron'                    => array(
					WordPressWorkerWakeup::HOOK => true,
					'unrelated_cron_hook'       => true,
				),
				'transients'              => array(
					'auto_updater.lock'   => 'wordpress-lock',
					'unrelated_transient' => 'preserved',
				),
				'options'                 => array(
					OnboardingPresenter::PRESENTATION_OPTION => 'onboarding',
					Database::VERSION_OPTION            => '5.0',
					GitHubSupplierNotice::OPTION        => 'alpha',
					ActivityStore::VERSION_OPTION       => '1',
					CredentialExpiryObservationStore::OPTION_NAME => array( 'profiles' => array() ),
					PublicRepositoryLookupProfileStore::OPTION_NAME => array( 'profiles' => array() ),
					'ran_booster_release_deployments_assessment_observations' => array( array( 'kind' => 'existing_automation_detected' ) ),
					'ran_booster_release_deployments_failure_history' => array( array( 'correlation_reference' => str_repeat( 'a', 32 ) ) ),
					$this->updater_authority_option()   => 'owned-updater-state',
					SiteKeyStore::OPTION_NAME           => 'encoded-key',
					WebhookStateStore::OPTION_NAME      => array( 'current-webhook-record' ),
					GeneralPreferenceStore::OPTION_NAME => array( 'hide_github' => true ),
					CoreSelfUpdateCheck::OPTION_NAME    => array( 'claim' => str_repeat( 'a', 32 ) ),
					DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION => 1788429600,
					WordPressUpdaterLock::OWNER_OPTION  => '1700000000.000000000000000000000000000|package_operation|1700000000',
					'unrelated_option'                  => 'preserved',
					'ran_booster_release_deployments_setup_records' => array( 'obsolete-provider-state' ),
				),
			) as $key => $value
		) {
			$GLOBALS[ 'ran_booster_uninstall_' . $key ] = $value;
		}
		$this->database->tables    = array_merge(
			array(
				'wp_ran_booster_packages',
				'wp_ran_booster_deployment_attempts',
				'wp_ran_booster_activity',
			),
			self::PRESERVED_TABLES
		);
		$this->database->user_meta = array(
			DevelopmentSafetyNoticeController::USER_META_KEY => array( 1 ),
			CoreSelfUpdateDevelopmentNotice::USER_META_KEY => array( 6 ),
			CredentialExpiryNotice::USER_META_KEY          => array( 2 ),
			DeploymentAdminPresenter::USER_META_KEY        => array( 3 ),
			FeedbackFlash::USER_META_KEY                   => array( 5 ),
			SignedAdminInteractionFlow::MESSAGE_META_KEY   => array( 7 ),
			'unrelated_meta'                               => array( 4 ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_remove_deletes_the_exact_core_inventory_and_can_be_repeated(): void {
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

		self::assertSame( self::PRESERVED_TABLES, $this->database->tables );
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
			array( WordPressWorkerWakeup::HOOK, WordPressWorkerWakeup::HOOK ),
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
		$this->database->attempts = array(
			$this->attempt_row( $provider, $state, $resolved_at, $resolved_by ),
		);
		$this->assert_preflight_refuses_without_mutation();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_terminal_and_resolved_attempts_do_not_block_cleanup(): void {
		$this->database->attempts = array(
			$this->attempt_row( 'gh', 'succeeded' ),
			$this->attempt_row( 'bb', 'failed' ),
			$this->attempt_row( 'bb', 'needs_attention', '2026-01-01 00:00:00', 7 ),
		);
		$this->default_remover()->remove();
		self::assertArrayNotHasKey( GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );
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
		$this->drop_table_from_fixture( 'wp_ran_booster_deployment_attempts' );
		$this->assert_preflight_refuses_without_mutation();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_casing_preflight_suppresses_database_errors_and_restores_the_caller_setting(): void {
		$this->default_remover()->remove();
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
		unset( $GLOBALS['ran_booster_uninstall_options'][ Database::VERSION_OPTION ] );
		$this->drop_table_from_fixture( 'wp_ran_booster_deployment_attempts' );
		$remover = $this->default_remover();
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
		$this->use_uppercase_prefix( $mode );
		$this->database->attempts = array( $this->attempt_row( 'gh', 'running' ) );
		$this->assert_preflight_refuses_without_mutation();

		$this->database->attempts = array();
		$this->default_remover()->remove();
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertNotContains( 'wp_ran_booster_activity', $this->database->tables );
	}

	/** @return iterable<string, array{bool, int, string, bool}> */
	public static function rejected_journal_casing_cases(): iterable {
		yield 'case-sensitive mismatched journal' => array( true, 0, 'wp_ran_booster_deployment_attempts', false );
		yield 'mode 1 mixed-case journal row' => array( true, 1, 'WP_ran_booster_deployment_attempts', false );
		yield 'missing mode fails closed' => array( false, 0, 'wp_ran_booster_deployment_attempts', true );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'rejected_journal_casing_cases' )]
	public function test_rejected_journal_casing_and_missing_mode_refuse_before_cleanup(
		bool $uppercase_prefix,
		int $mode,
		string $forced_table,
		bool $omit_mode
	): void {
		if ( $uppercase_prefix ) {
			$this->use_uppercase_prefix( $mode );
		} else {
			$this->database->lower_case_table_names = $mode;
		}
		$this->database->forced_information_schema_table = $forced_table;
		$this->database->omit_information_schema_mode    = $omit_mode;
		$this->assert_preflight_refuses_without_mutation();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_partial_cleanup_refuses_unverified_casing_before_checking_the_surviving_journal(): void {
		foreach ( array( null, '3', '01' ) as $mode ) {
			$this->setUp();
			unset( $GLOBALS['ran_booster_uninstall_options'][ Database::VERSION_OPTION ] );
			$this->database->lower_case_table_names = $mode;
			$this->database->attempts               = array( $this->attempt_row( 'gh', 'running' ) );

			$this->assert_preflight_refuses_without_mutation( 'Booster could not verify recorded work before cleanup.' );
			self::assertSame( 'SELECT @@lower_case_table_names AS lower_case_table_names', end( $this->database->reads ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_mode_two_accepts_preserved_mixed_case_journal_table_for_lowercase_prefix(): void {
		$this->database->lower_case_table_names = 2;
		$this->database->tables                 = array(
			'WP_ran_booster_packages',
			'WP_ran_booster_deployment_attempts',
			'WP_ran_booster_activity',
		);

		$this->default_remover()->remove();
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( array(), $this->database->tables );
	}

	/** @return iterable<string, array{string, string}> */
	public static function late_option_delete_targets(): iterable {
		yield 'option' => array( 'option', 'Booster options could not be removed.' );
		yield 'updater' => array( 'updater', 'Booster updater state could not be removed.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'late_option_delete_targets' )]
	public function test_failed_option_deletes_cannot_be_hidden_by_wordpress_negative_cache( string $target, string $expected_message ): void {
		$option = 'option' === $target ? GitHubSupplierNotice::OPTION : $this->updater_authority_option();
		$GLOBALS['ran_booster_uninstall_undeletable_option']      = $option;
		$GLOBALS['ran_booster_uninstall_simulate_negative_cache'] = true;

		$this->assert_remove_throws( $this->default_remover(), expected_message: $expected_message );
		self::assertArrayHasKey( $option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'late_option_delete_targets' )]
	public function test_authoritative_option_read_error_stops_cleanup_and_allows_retry( string $target, string $expected_message ): void {
		$option                                = 'option' === $target ? GitHubSupplierNotice::OPTION : $this->updater_authority_option();
		$this->database->read_failure_contains = "CAST('" . $option . "' AS BINARY) LIMIT 1";
		$remover                               = $this->default_remover();

		$this->assert_remove_throws( $remover, expected_message: $expected_message );
		self::assertArrayNotHasKey( $option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );

		$this->database->read_failure_contains = null;
		$remover->remove();
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	/** @return iterable<string, array{string, string}> */
	public static function undeletable_option_abort_cases(): iterable {
		yield 'supplier notice after schema version' => array( GitHubSupplierNotice::OPTION, Database::VERSION_OPTION );
		yield 'core update check after general preferences' => array( CoreSelfUpdateCheck::OPTION_NAME, GeneralPreferenceStore::OPTION_NAME );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'undeletable_option_abort_cases' )]
	public function test_undeletable_option_fails_after_earlier_cleanup_and_allows_retry( string $undeletable_option, string $earlier_option ): void {
		$GLOBALS['ran_booster_uninstall_undeletable_option'] = $undeletable_option;
		$remover = $this->default_remover();

		$this->assert_remove_throws( $remover, expected_message: 'Booster options could not be removed.' );
		self::assertArrayHasKey( $undeletable_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $earlier_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );

		$GLOBALS['ran_booster_uninstall_undeletable_option'] = null;
		$remover->remove();
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertArrayNotHasKey( $undeletable_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	/** @return iterable<string, array{int, string}> */
	public static function invalid_converted_site_scopes(): iterable {
		yield 'non-main site' => array( 2, 'wp_options' );
		yield 'non-base options table' => array( 1, 'wp_2_options' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'invalid_converted_site_scopes' )]
	public function test_converted_uninstall_stops_before_secrets_or_database_on_invalid_scope( int $blog_id, string $options_table ): void {
		$GLOBALS['ran_booster_uninstall_multisite']       = true;
		$GLOBALS['ran_booster_uninstall_current_blog_id'] = $blog_id;
		$this->database->options                          = $options_table;
		$secrets = $this->createMock( SecretsFile::class );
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
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( '/private/secrets.json' );
		$secrets->method( 'assert_managed_storage_deletable' )
			->willThrowException( new RuntimeException( 'sensitive path must not escape' ) );
		$secrets->expects( self::never() )->method( 'delete_managed_storage' );
		$writer = $this->createMock( WpConfigSecretsPathWriter::class );
		$writer->expects( self::never() )->method( 'remove_owned_definition' );

		$this->assert_remove_throws(
			$this->remover( $secrets, $writer, '/site/wp-config.php' ),
			message_contains: 'sensitive path must not escape'
		);
		self::assertArrayHasKey( SiteKeyStore::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertArrayHasKey( WordPressWorkerWakeup::HOOK, $GLOBALS['ran_booster_uninstall_cron'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_ambiguous_config_ownership_aborts_before_any_managed_storage_or_database_cleanup(): void {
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

		$this->assert_remove_throws( $this->remover( $secrets, $writer, $config ), message_contains: 'ambiguous' );
		self::assertArrayHasKey( SiteKeyStore::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertArrayHasKey( WordPressWorkerWakeup::HOOK, $GLOBALS['ran_booster_uninstall_cron'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'failed_drop_tables' )]
	public function test_database_failure_leaves_a_repeatable_partial_cleanup( string $failed_table ): void {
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

		$this->assert_remove_throws( $remover, expected_message: 'Booster tables could not be removed.' );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( $failed_table, $this->database->tables );
		self::assertSame( 'wp_ran_booster_deployment_attempts' === $failed_table, in_array( 'wp_ran_booster_deployment_attempts', $this->database->tables, true ) );
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );

		$this->database->failure_contains = null;
		$remover->remove();
		self::assertSame( self::PRESERVED_TABLES, $this->database->tables );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	/** @return list<array{string}> */
	public static function failed_drop_tables(): array {
		return array( array( 'wp_ran_booster_deployment_attempts' ), array( 'wp_ran_booster_activity' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_configured_path_is_passed_only_to_the_narrow_config_inverse(): void {
		$sidecar = '/private/secrets.json';
		$config  = '/site/wp-config.php';
		$secrets = $this->secrets( $sidecar );
		$secrets->method( 'delete_managed_storage' );
		$writer = $this->createMock( WpConfigSecretsPathWriter::class );
		$writer->expects( self::once() )->method( 'assert_owned_definition_removable' )->with( $config, $sidecar )->willReturn( false );
		$writer->expects( self::never() )->method( 'remove_owned_definition' );

		$this->remover( $secrets, $writer, $config )->remove();
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_cli_uses_the_only_canonical_supported_config_when_includes_are_hidden(): void {
		$root   = $this->make_temp_root( 'config' );
		$config = $root . '/wp-config.php';
		$this->write_fixture_file( $config, "<?php\n" );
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
			$this->cleanup_temp_tree( $root );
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
		$root    = $this->make_temp_root( 'directories' );
		$base    = $root . '/.ran-booster';
		$site    = $base . '/0123456789abcdef0123456789abcdef';
		$sidecar = $site . '/ran-booster-store.json';
		$config  = $root . '/wp-config.php';
		$stub    = $base . '/.htaccess';
		$writer  = new WpConfigSecretsPathWriter();
		$owned   = 'manual' !== $source;

		$this->make_dir( $site );
		$this->write_fixture_file( $config, $this->wp_config_stub( $owned ? '' : $this->manual_secrets_define( $site ) ) );
		$this->write_fixture_file( $stub, "Require all denied\n" );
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
			self::assertSame( ! $owned, str_contains( $this->read_fixture_file( $config ), 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) );
			if ( $owned ) {
				$this->remover( $this->secrets( null ), $writer, $config )->remove();
				self::assertDirectoryExists( $site );
				self::assertFileExists( $stub );
			}
		} finally {
			$this->cleanup_temp_tree( $root );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_remove_cleans_automatic_storage_sets_and_temp_files_while_preserving_custom_operator_directories(): void {
		$root      = $this->make_temp_root( 'auto-vs-custom' );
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

		$this->make_dir( dirname( $active ) );
		$this->make_dir( dirname( $cloned ) );
		$this->make_dir( $custom );
		$this->write_fixture_file( $htaccess, "Require all denied\n" );
		$this->write_fixture_file( $index_php, "<?php\n// Silence is golden.\n" );
		$this->write_fixture_file( $auto_cfg, $this->wp_config_stub() );
		$this->write_fixture_file( $clone_cfg, $this->wp_config_stub() );
		$this->write_fixture_file( $c_cfg, $this->wp_config_stub( $this->manual_secrets_define( $custom ) ) );
		$this->write_fixture_file( $c_temp, 'crashed-custom-write', 0600 );
		$this->write_fixture_file( $c_note, 'keep-operator-note' );

		$auto_key   = new InMemorySiteKeyStore( $active );
		$cloned_key = new InMemorySiteKeyStore( $cloned );
		$custom_key = new InMemorySiteKeyStore( $c_sidecar );

		try {
			$writer->write( $auto_cfg, $active );
			$writer->write( $clone_cfg, $cloned );
			$active_secrets = new SecretsFile( $active, array(), null, $auto_key );
			$this->save_test_credential( $active_secrets, 'auto_active', 'auto-active-secret' );
			$shared_key = $auto_key->load( false );
			self::assertIsString( $shared_key );
			self::assertTrue( copy( $active, $cloned ) );
			self::assertTrue( copy( $active . '.lock', $cloned . '.lock' ) );
			$this->chmod_fixture_path( $cloned, 0600 );
			$this->chmod_fixture_path( $cloned . '.lock', 0600 );
			$cloned_key->seed( $shared_key );
			$active_temp = dirname( $active ) . '/.ran-booster-abcdef0123456789abcdef01';
			$this->write_fixture_file( $active_temp, 'crashed-auto-write', 0600 );

			// Uninstalling this site removes ONLY its active leaf and preserves the same-key cloned sibling, deny stubs and .ran-booster root.
			$this->remover( $active_secrets, $writer, $auto_cfg )->remove();

			self::assertDirectoryDoesNotExist( dirname( $active ) );
			self::assertFileExists( $cloned );
			self::assertFileExists( $cloned . '.lock' );
			self::assertFileExists( $htaccess );
			self::assertFileExists( $index_php );
			self::assertDirectoryExists( $base );
			self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $this->read_fixture_file( $auto_cfg ) );

			// Uninstalling the last remaining site in .ran-booster/ removes its active leaf, unmodified deny stubs and empty root.
			$this->setUp();
			$cloned_secrets = new SecretsFile( $cloned, array(), null, $cloned_key );
			$this->remover( $cloned_secrets, $writer, $clone_cfg )->remove();

			self::assertDirectoryDoesNotExist( dirname( $cloned ) );
			self::assertFileDoesNotExist( $htaccess );
			self::assertFileDoesNotExist( $index_php );
			self::assertDirectoryDoesNotExist( $base );
			self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $this->read_fixture_file( $clone_cfg ) );

			// Reset DB fixture and uninstall an operator-configured custom storage directory.
			$this->setUp();
			$custom_secrets = new SecretsFile( $c_sidecar, array(), null, $custom_key );
			$this->save_test_credential( $custom_secrets, 'custom_cred', 'custom-secret', label: 'Custom' );

			$this->remover( $custom_secrets, $writer, $c_cfg )->remove();

			self::assertFileDoesNotExist( $c_sidecar );
			self::assertFileDoesNotExist( $c_sidecar . '.lock' );
			self::assertFileDoesNotExist( $c_temp );
			self::assertFileExists( $c_note );
			self::assertDirectoryExists( $custom );
			self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $this->read_fixture_file( $c_cfg ) );
		} finally {
			InMemorySiteKeyStore::reset( $active );
			InMemorySiteKeyStore::reset( $cloned );
			InMemorySiteKeyStore::reset( $c_sidecar );
			$this->cleanup_temp_tree( $root );
		}
	}

	/** @return iterable<string, array{bool, string, string}> */
	public static function failed_managed_file_removal_cases(): iterable {
		yield 'ciphertext removal failure' => array(
			false,
			'retry-secret-canary',
			'Could not remove the encrypted Booster secrets file safely.',
		);
		yield 'temporary file removal failure' => array(
			true,
			'retry-temp-secret-canary',
			'temporary encrypted Booster secrets files safely',
		);
	}

	#[DataProvider( 'failed_managed_file_removal_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_managed_file_removal_preserves_lock_key_and_owned_configuration_for_retry(
		bool $block_temp_file,
		string $secret_canary,
		string $expected_error_substring
	): void {
		$root      = $this->make_temp_root( $block_temp_file ? 'fail-temp' : 'fail-unlink' );
		$base      = $root . '/.ran-booster';
		$active    = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$temp_file = dirname( $active ) . '/.ran-booster-abcdef0123456789abcdef01';
		$htaccess  = $base . '/.htaccess';
		$auto_cfg  = $root . '/wp-config.php';
		$writer    = new WpConfigSecretsPathWriter();
		$key_store = new InMemorySiteKeyStore( $active );

		$this->make_dir( dirname( $active ) );
		$this->write_fixture_file( $auto_cfg, $this->wp_config_stub() );
		$this->write_fixture_file( $htaccess, "Require all denied\n" );

		$fail_unlink  = true;
		$blocked_path = $block_temp_file ? $temp_file : $active;
		$secrets      = new class( $active, $key_store, $blocked_path, $fail_unlink ) extends SecretsFile {
			private bool $fail_unlink;

			public function __construct(
				string $path,
				SiteKeyStore $key_store,
				private readonly string $blocked_path,
				bool &$fail_unlink
			) {
				$this->fail_unlink = &$fail_unlink;
				parent::__construct( $path, array(), null, $key_store );
			}

			protected function remove_file( string $path ): bool {
				if ( $this->fail_unlink && $path === $this->blocked_path ) {
					return false;
				}

				return parent::remove_file( $path );
			}
		};

		try {
			$writer->write( $auto_cfg, $active );
			$this->save_test_credential( $secrets, 'active_cred', $secret_canary );
			if ( $block_temp_file ) {
				$this->write_fixture_file( $temp_file, 'crashed-temp', 0600 );
			}

			$remover = $this->remover( $secrets, $writer, $auto_cfg );
			$this->assert_remove_throws( $remover, SecretsStorageUnavailable::class, message_contains: $expected_error_substring );

			if ( $block_temp_file ) {
				self::assertFileExists( $temp_file );
			}
			self::assertFileExists( $active );
			self::assertFileExists( $active . '.lock' );
			self::assertNotNull( $key_store->load( false ) );
			self::assertSame( $secret_canary, $secrets->credential_material( 'gh', 'active_cred' )['secret'] ?? null );
			self::assertTrue( $writer->has_owned_definition( $auto_cfg, $active ) );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertFileExists( $htaccess );
			self::assertDirectoryExists( $base );

			$fail_unlink = false;
			$remover->remove();

			if ( $block_temp_file ) {
				self::assertFileDoesNotExist( $temp_file );
			}
			self::assertFileDoesNotExist( $active );
			self::assertFileDoesNotExist( $active . '.lock' );
			self::assertNull( $key_store->load( false ) );
			self::assertDirectoryDoesNotExist( dirname( $active ) );
			self::assertFileDoesNotExist( $htaccess );
			self::assertDirectoryDoesNotExist( $base );
			self::assertFalse( $writer->has_owned_definition( $auto_cfg, $active ) );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		} finally {
			InMemorySiteKeyStore::reset( $active );
			$this->cleanup_temp_tree( $root );
		}
	}

	/** @return iterable<string, array{string, string, ?string, int, string}> */
	public static function unverifiable_managed_storage_cases(): iterable {
		yield 'uninspectable private storage directory' => array(
			'safety',
			'private-storage',
			null,
			0300,
			'The encrypted Booster secrets directory is not secure and writable.',
		);
		yield 'untraversable ancestor above absent leaf' => array(
			'absence',
			'private-account',
			'absent-leaf',
			0600,
			'The encrypted Booster secrets files could not be verified.',
		);
	}

	#[DataProvider( 'unverifiable_managed_storage_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unverifiable_managed_storage_keeps_owned_configuration_for_retry(
		string $slug,
		string $restricted_segment,
		?string $absent_leaf_segment,
		int $restricted_mode,
		string $expected_message
	): void {
		unset( $GLOBALS['ran_booster_uninstall_options'][ SiteKeyStore::OPTION_NAME ] );
		$root       = $this->make_temp_root( $slug );
		$restricted = $root . '/' . $restricted_segment;
		$leaf       = null === $absent_leaf_segment ? $restricted : $restricted . '/' . $absent_leaf_segment;
		$sidecar    = $leaf . '/ran-booster-store.json';
		$config     = $root . '/wp-config.php';
		$writer     = new WpConfigSecretsPathWriter();

		$this->make_dir( $restricted );
		$this->write_fixture_file( $config, $this->wp_config_stub() );
		$writer->write( $config, $sidecar );
		$remover = $this->remover( new SecretsFile( $sidecar ), $writer, $config );

		try {
			$this->chmod_fixture_path( $restricted, $restricted_mode );
			clearstatcache( true );
			$this->assert_remove_throws( $remover, SecretsStorageUnavailable::class, $expected_message );

			self::assertTrue( $writer->has_owned_definition( $config, $sidecar ) );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );

			$this->chmod_fixture_path( $restricted, 0700 );
			clearstatcache( true );
			$remover->remove();
			self::assertFalse( $writer->has_owned_definition( $config, $sidecar ) );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
			if ( null !== $absent_leaf_segment ) {
				self::assertDirectoryDoesNotExist( $leaf );
				$this->remover( $this->secrets( null ), $writer, $config )->remove();
			}
			self::assertDirectoryExists( $restricted );
		} finally {
			$this->cleanup_temp_tree( $root );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_clear_updater_state_deletes_only_booster_owned_updater_options_and_preserves_standalone_consumers(): void {
		$this->database->packages = array(
			$this->package_row( 1, 'acme-plugin/acme-plugin.php' ),
			$this->package_row( 1, 'branch-plugin/branch-plugin.php', PackageSource::BRANCH ),
			$this->package_row( 2, 'acme-theme' ),
		);
		$removed_options          = array(
			$this->updater_authority_option(),
			$this->updater_authority_option( 'plugin', 'renamed-booster', 'ran-booster.php' ),
			$this->updater_authority_option( 'plugin', 'acme-plugin', 'acme-plugin.php' ),
			$this->updater_authority_option( 'theme', 'acme-theme', 'style.css' ),
			$this->updater_authority_option( 'plugin', 'ran-booster-bitbucket', 'ran-booster-bitbucket.php' ),
			$this->updater_authority_option( 'plugin', 'ran-booster-wp-pusher-migrator', 'ran-booster-wp-pusher-migrator.php' ),
		);
		$preserved_options        = array(
			$this->updater_authority_option( 'plugin', 'standalone-consumer', 'standalone-consumer.php' ) => 'standalone-plugin-state',
			$this->updater_authority_option( 'theme', 'standalone-theme', 'style.css' )                   => 'standalone-theme-state',
			$this->updater_authority_option( 'plugin', 'branch-plugin', 'branch-plugin.php' )             => 'branch-plugin-state',
		);
		foreach ( array_slice( $removed_options, 1 ) as $index => $option ) {
			$GLOBALS['ran_booster_uninstall_options'][ $option ] = 'owned-' . $index;
		}
		foreach ( $preserved_options as $option => $value ) {
			$GLOBALS['ran_booster_uninstall_options'][ $option ] = $value;
		}

		$this->default_remover()->remove();

		foreach ( $removed_options as $removed ) {
			self::assertArrayNotHasKey( $removed, $GLOBALS['ran_booster_uninstall_options'] );
			self::assertContains( $removed, $GLOBALS['ran_booster_uninstall_deleted_options'] );
		}
		foreach ( $preserved_options as $option => $value ) {
			self::assertSame( $value, $GLOBALS['ran_booster_uninstall_options'][ $option ] );
			self::assertNotContains( $option, $GLOBALS['ran_booster_uninstall_deleted_options'] );
		}
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
	}

	/** @return iterable<string, array{bool, string}> */
	public static function package_inventory_abort_cases(): iterable {
		foreach ( array(
			'read error'      => false,
			'cancelled query' => true,
		) as $mode_label => $cancelled ) {
			yield $mode_label . ' on table existence lookup' => array( $cancelled, "CAST('wp_ran_booster_packages' AS BINARY)" );
			yield $mode_label . ' on package inventory select' => array( $cancelled, 'SELECT package_type, package, release_configuration FROM `wp_ran_booster_packages`' );
		}
	}

	#[DataProvider( 'package_inventory_abort_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_package_inventory_query_abort_preserves_tables_and_allows_retry( bool $cancelled, string $query_fragment ): void {
		$this->database->packages = array( $this->package_row( 1, 'acme-plugin/acme-plugin.php' ) );
		$managed_option           = $this->updater_authority_option( 'plugin', 'acme-plugin', 'acme-plugin.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $managed_option ]   = 'managed-plugin';
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = $this->update_transient(
			array(
				'acme-plugin/acme-plugin.php' => '1.1.0',
				'standalone/standalone.php'   => '2.1.0',
			)
		);
		if ( $cancelled ) {
			$this->database->cancelled_query_contains = $query_fragment;
		} else {
			$this->database->read_failure_contains = $query_fragment;
		}
		$remover = $this->default_remover();

		$this->assert_remove_throws( $remover, expected_message: 'Booster updater state could not be removed.' );

		if ( $cancelled ) {
			self::assertSame( '', $this->database->last_error );
		}
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertArrayHasKey( $managed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayHasKey( 'acme-plugin/acme-plugin.php', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );

		$this->database->read_failure_contains    = null;
		$this->database->cancelled_query_contains = null;
		$remover->remove();
		self::assertArrayNotHasKey( $managed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertNotContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_clear_user_metadata_uses_delete_metadata_and_evicts_user_meta_cache(): void {
		$this->default_remover()->remove();

		$expected_keys  = array(
			DevelopmentSafetyNoticeController::USER_META_KEY,
			CoreSelfUpdateDevelopmentNotice::USER_META_KEY,
			CredentialExpiryNotice::USER_META_KEY,
			DeploymentAdminPresenter::USER_META_KEY,
			FeedbackFlash::USER_META_KEY,
			SignedAdminInteractionFlow::MESSAGE_META_KEY,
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
		$GLOBALS['ran_booster_uninstall_undeletable_user_meta'] = CredentialExpiryNotice::USER_META_KEY;
		$remover = $this->default_remover();

		$this->assert_remove_throws( $remover, expected_message: 'Booster user notices could not be removed.' );
		self::assertArrayHasKey( CredentialExpiryNotice::USER_META_KEY, $this->database->user_meta );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );

		$GLOBALS['ran_booster_uninstall_undeletable_user_meta'] = null;
		$this->database->read_failure_contains                  = "CAST('" . DeploymentAdminPresenter::USER_META_KEY . "' AS BINARY)";
		$this->assert_remove_throws( $remover, expected_message: 'Booster user notices could not be removed.' );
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
		$GLOBALS['ran_booster_uninstall_multisite']                    = $multisite;
		$this->database->packages                                      = array(
			$this->package_row( 1, 'acme-plugin/acme-plugin.php' ),
			$this->package_row( 1, 'branch-plugin/branch-plugin.php', PackageSource::BRANCH ),
			$this->package_row( 2, 'acme-theme' ),
			$this->package_row( 2, 'branch-theme', PackageSource::BRANCH ),
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = $this->update_transient(
			response: array(
				'ran-booster/ran-booster.php'     => '1.0.0-beta.55',
				'renamed-booster/ran-booster.php' => '1.0.0-beta.55',
				'ran-booster-bitbucket/ran-booster-bitbucket.php' => '0.1.0-beta.22',
				'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' => '0.1.0-beta.12',
				'acme-plugin/acme-plugin.php'     => '1.1.0',
				'branch-plugin/branch-plugin.php' => '1.0.1',
				'standalone/standalone.php'       => '2.1.0',
			),
			no_update: array(
				'acme-plugin/acme-plugin.php' => '1.0.0',
				'standalone/standalone.php'   => '2.0.0',
			),
			offers: array(
				'renamed-booster/ran-booster.php' => '1.0.0-beta.54',
				'ran-booster-bitbucket/ran-booster-bitbucket.php' => '0.1.0-beta.21',
				'acme-plugin/acme-plugin.php'     => '1.0.0',
				'standalone/standalone.php'       => '2.0.0',
			),
			checked: array(
				'renamed-booster/ran-booster.php' => '1.0.0-beta.54',
				'acme-plugin/acme-plugin.php'     => '1.0.0',
				'standalone/standalone.php'       => '2.0.0',
			)
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = $this->update_transient(
			response: array(
				'acme-theme'       => '1.2.0',
				'branch-theme'     => '1.0.1',
				'standalone-theme' => '3.1.0',
			),
			theme: true,
			no_update: array(
				'acme-theme'       => '1.0.0',
				'standalone-theme' => '3.0.0',
			),
			offers: array(
				'acme-theme'       => '1.0.0',
				'standalone-theme' => '3.0.0',
			),
			checked: array(
				'acme-theme'       => '1.0.0',
				'standalone-theme' => '3.0.0',
			)
		);

		$this->default_remover()->remove();

		$plugins = $GLOBALS['ran_booster_uninstall_transients']['update_plugins'];
		self::assertSame( self::DEFAULT_LAST_CHECKED, $plugins->last_checked );
		self::assertSame( array( 'branch-plugin/branch-plugin.php', 'standalone/standalone.php' ), array_keys( $plugins->response ) );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $plugins->no_update ) );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $plugins->ran_wp_release_updater_metadata_offers ) );

		$themes = $GLOBALS['ran_booster_uninstall_transients']['update_themes'];
		self::assertSame( self::DEFAULT_LAST_CHECKED, $themes->last_checked );
		self::assertSame( array( 'branch-theme', 'standalone-theme' ), array_keys( $themes->response ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $themes->no_update ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $themes->ran_wp_release_updater_metadata_offers ) );
		$this->assert_uninstall_logs_empty( array( 'deleted_transients', 'deleted_site_options', 'filtered_transient_calls' ) );
		$this->assert_cache_keys_deleted(
			$multisite
				? array(
					array( '1:_site_transient_update_plugins', 'site-options' ),
					array( '1:notoptions', 'site-options' ),
					array( 'update_plugins', 'site-transient' ),
					array( '1:_site_transient_update_themes', 'site-options' ),
				)
				: array(
					array( '_site_transient_update_plugins', 'options' ),
					array( 'alloptions', 'options' ),
					array( 'notoptions', 'options' ),
					array( '_site_transient_update_themes', 'options' ),
				)
		);
		self::assertSame( 'wordpress-lock', $GLOBALS['ran_booster_uninstall_transients']['auto_updater.lock'] );
		self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_transients']['unrelated_transient'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_absent_packages_table_still_prunes_core_and_extensions_without_deleting_theme_transient(): void {
		$this->drop_table_from_fixture( 'wp_ran_booster_packages' );
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = $this->update_transient(
			array(
				'renamed-booster/ran-booster.php' => '1.0.0-beta.55',
				'ran-booster-bitbucket/ran-booster-bitbucket.php' => '0.1.0-beta.22',
				'standalone/standalone.php'       => '2.1.0',
			)
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = $this->update_transient( array( 'standalone-theme' => '3.1.0' ), theme: true );

		$this->default_remover()->remove();

		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->response ) );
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
		$this->seed_acme_release_packages_and_transients();
		$GLOBALS['ran_booster_uninstall_unwritable_transient'] = $transient_name;
		$remover = $this->default_remover();

		$this->assert_remove_throws( $remover, expected_message: 'Booster updater state could not be removed.' );

		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertSame( self::DEFAULT_LAST_CHECKED, $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ]->last_checked );
		$standalone_key = 'update_plugins' === $transient_name ? 'standalone/standalone.php' : 'standalone-theme';
		self::assertArrayHasKey( $standalone_key, $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ]->response );
		self::assertArrayHasKey( $standalone_key, $GLOBALS['ran_booster_uninstall_transients'][ $transient_name ]->ran_wp_release_updater_metadata_offers );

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
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = $this->update_transient( array( 'standalone/standalone.php' => '2.1.0' ) );
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']  = $this->update_transient( array( 'standalone-theme' => '3.1.0' ), theme: true );

		$this->default_remover()->remove();

		$this->assert_uninstall_logs_empty( array( 'written_transients', 'deleted_transients' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uninstall_prunes_raw_stored_transients_without_running_transient_filters_and_fails_if_keys_remain(): void {
		$this->seed_acme_release_packages_and_transients( include_theme_offers: false );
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
		$remover = $this->default_remover();

		$this->assert_remove_throws( $remover, expected_message: 'Booster updater state could not be removed.' );

		$this->assert_uninstall_logs_empty( array( 'filtered_transient_calls', 'deleted_transients', 'deleted_site_options' ) );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertArrayHasKey( 'standalone/standalone.php', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response );

		$GLOBALS['ran_booster_uninstall_transient_persist_noop'] = null;
		$remover->remove();

		$this->assert_uninstall_logs_empty( array( 'filtered_transient_calls', 'deleted_transients', 'deleted_site_options' ) );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->ran_wp_release_updater_metadata_offers ) );
		self::assertSame( array( 'standalone-theme' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_themes']->response ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_configured_package_root_deletes_canonical_updater_option_and_prunes_installed_transient_key(): void {
		$plugin_config            = ( new ManagedReleaseConfiguration( 'canonical-example', 'example.php' ) )->to_json();
		$theme_config             = ( new ManagedReleaseConfiguration( 'canonical-theme', 'style.css' ) )->to_json();
		$this->database->packages = array(
			$this->package_row( 1, 'installed-example/example.php', release_configuration: $plugin_config ),
			$this->package_row( 2, 'installed-theme', release_configuration: $theme_config ),
		);
		$canonical_plugin_option  = $this->updater_authority_option( 'plugin', 'canonical-example', 'example.php' );
		$installed_plugin_option  = $this->updater_authority_option( 'plugin', 'installed-example', 'example.php' );
		$canonical_theme_option   = $this->updater_authority_option( 'theme', 'canonical-theme', 'style.css' );
		$standalone_option        = $this->updater_authority_option( 'plugin', 'standalone-consumer', 'standalone-consumer.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $canonical_plugin_option ] = 'canonical-plugin-state';
		$GLOBALS['ran_booster_uninstall_options'][ $installed_plugin_option ] = 'installed-plugin-state';
		$GLOBALS['ran_booster_uninstall_options'][ $canonical_theme_option ]  = 'canonical-theme-state';
		$GLOBALS['ran_booster_uninstall_options'][ $standalone_option ]       = 'standalone-state';
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins']        = $this->update_transient(
			response: array(
				'installed-example/example.php' => '1.1.0',
				'standalone-consumer/standalone-consumer.php' => '2.1.0',
			),
			offers: array(
				'installed-example/example.php' => '1.0.0',
				'standalone-consumer/standalone-consumer.php' => '2.0.0',
			)
		);
		$GLOBALS['ran_booster_uninstall_transients']['update_themes']         = $this->update_transient(
			response: array(
				'installed-theme'  => '1.2.0',
				'standalone-theme' => '3.1.0',
			),
			theme: true,
			offers: array(
				'installed-theme'  => '1.0.0',
				'standalone-theme' => '3.0.0',
			)
		);

		$this->default_remover()->remove();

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
		$plugin_config            = ( new ManagedReleaseConfiguration( 'canonical-example', 'divergent-header.php' ) )->to_json();
		$this->database->packages = array(
			$this->package_row( 1, 'installed-example/installed-entry.php', release_configuration: $plugin_config ),
		);
		$installed_option         = $this->updater_authority_option( 'plugin', 'installed-example', 'installed-entry.php' );
		$canonical_option         = $this->updater_authority_option( 'plugin', 'canonical-example', 'installed-entry.php' );
		$divergent_option         = $this->updater_authority_option( 'plugin', 'canonical-example', 'divergent-header.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $installed_option ] = 'installed-state';
		$GLOBALS['ran_booster_uninstall_options'][ $canonical_option ] = 'canonical-state';
		$GLOBALS['ran_booster_uninstall_options'][ $divergent_option ] = 'independent-state';

		$this->default_remover()->remove();

		self::assertArrayNotHasKey( $installed_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertArrayNotHasKey( $canonical_option, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( 'independent-state', $GLOBALS['ran_booster_uninstall_options'][ $divergent_option ] );
		self::assertNotContains( $divergent_option, $GLOBALS['ran_booster_uninstall_deleted_options'] );
	}

	/** @return iterable<string, array{bool, bool}> */
	public static function authoritative_transient_read_abort_cases(): iterable {
		yield 'single-site db read failure' => array( false, false );
		yield 'multisite db read failure' => array( true, false );
		yield 'multisite duplicate sitemeta rows' => array( true, true );
	}

	#[DataProvider( 'authoritative_transient_read_abort_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_authoritative_transient_read_anomaly_aborts_before_dropping_tables( bool $multisite, bool $duplicate_sitemeta ): void {
		$GLOBALS['ran_booster_uninstall_multisite']                    = $multisite;
		$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = $this->update_transient(
			array(
				'renamed-booster/ran-booster.php' => '1.0.0-beta.55',
				'standalone/standalone.php'       => '2.1.0',
			)
		);
		if ( $duplicate_sitemeta ) {
			$this->database->duplicate_sitemeta_transient = true;
		} else {
			$this->database->read_failure_contains = '_site_transient_update_plugins';
		}
		$remover = $this->default_remover();

		$this->assert_remove_throws( $remover, expected_message: 'Booster updater state could not be removed.' );

		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		$this->assert_uninstall_logs_empty( array( 'written_transients', 'filtered_transient_calls', 'deleted_transients', 'deleted_site_options' ) );
		self::assertSame(
			array( 'renamed-booster/ran-booster.php', 'standalone/standalone.php' ),
			array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response )
		);

		$this->database->duplicate_sitemeta_transient = false;
		$this->database->read_failure_contains        = null;
		$remover->remove();
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response ) );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_external_object_cache_leaves_shared_update_transients_untouched_while_completing_cleanup(): void {
		$GLOBALS['ran_booster_uninstall_ext_object_cache'] = true;
		$this->database->packages                          = array(
			$this->package_row( 1, 'acme-plugin/acme-plugin.php' ),
			$this->package_row( 2, 'acme-theme' ),
		);
		$plugin_authority_option                           = $this->updater_authority_option( 'plugin', 'acme-plugin', 'acme-plugin.php' );
		$theme_authority_option                            = $this->updater_authority_option( 'theme', 'acme-theme', 'style.css' );
		$standalone_option                                 = $this->updater_authority_option( 'plugin', 'standalone', 'standalone.php' );
		$GLOBALS['ran_booster_uninstall_options'][ $plugin_authority_option ] = 'plugin-state';
		$GLOBALS['ran_booster_uninstall_options'][ $theme_authority_option ]  = 'theme-state';
		$GLOBALS['ran_booster_uninstall_options'][ $standalone_option ]       = 'standalone-state';
		$GLOBALS['ran_booster_uninstall_ext_cache_backend']['site-transient'] = $this->acme_update_transients();

		$this->default_remover()->remove();

		// External object cache lacks an atomic CAS primitive, so shared update transients remain untouched.
		$this->assert_uninstall_logs_empty(
			array( 'cache_gets', 'written_transients', 'deleted_transients', 'deleted_site_options', 'cache_deletes', 'filtered_transient_calls' )
		);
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

	#[DataProvider( 'site_modes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_concurrent_standalone_offer_update_is_preserved_by_cas_retry_and_persistent_contention_aborts( bool $multisite ): void {
		$write_offer      = function ( string $standalone_version, int $last_checked = self::DEFAULT_LAST_CHECKED ): void {
			$GLOBALS['ran_booster_uninstall_transients']['update_plugins'] = $this->update_transient(
				array(
					'acme-plugin/acme-plugin.php' => '1.1.0',
					'standalone/standalone.php'   => $standalone_version,
				),
				last_checked: $last_checked
			);
		};
		$seed_cas_fixture = function ( bool $is_multisite ) use ( $write_offer ): void {
			$GLOBALS['ran_booster_uninstall_multisite'] = $is_multisite;
			$this->database->packages                   = array( $this->package_row( 1, 'acme-plugin/acme-plugin.php' ) );
			$write_offer( '3.0' );
		};

		$seed_cas_fixture( $multisite );
		$interleaved                             = false;
		$this->database->before_transient_update = static function ( string $name ) use ( &$interleaved, $write_offer ): void {
			if ( 'update_plugins' === $name && ! $interleaved ) {
				$interleaved = true;
				$write_offer( '3.1', 1770000005 );
			}
		};

		$this->default_remover()->remove();

		self::assertSame( array( 'update_plugins', 'update_plugins' ), $GLOBALS['ran_booster_uninstall_written_transients'] );
		$stored = $GLOBALS['ran_booster_uninstall_transients']['update_plugins'];
		self::assertSame( array( 'standalone/standalone.php' ), array_keys( $stored->response ) );
		self::assertSame( '3.1', $stored->response['standalone/standalone.php']->new_version );
		self::assertSame( 1770000005, $stored->last_checked );
		self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );

		// Persistent contention across all bounded CAS attempts must abort before dropping tables and preserve latest concurrent offer.
		$this->setUp();
		$seed_cas_fixture( $multisite );
		$version                                 = 0;
		$this->database->before_transient_update = static function ( string $name ) use ( &$version, $write_offer ): void {
			if ( 'update_plugins' === $name ) {
				++$version;
				$write_offer( '3.' . $version, self::DEFAULT_LAST_CHECKED + $version );
			}
		};

		$this->assert_remove_throws( $this->default_remover(), expected_message: 'Booster updater state could not be removed.' );

		self::assertCount( 3, $GLOBALS['ran_booster_uninstall_written_transients'] );
		self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
		self::assertContains( 'wp_ran_booster_deployment_attempts', $this->database->tables );
		self::assertSame( '3.3', $GLOBALS['ran_booster_uninstall_transients']['update_plugins']->response['standalone/standalone.php']->new_version );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_single_site_uninstall_cleans_booster_state_while_preserving_deploy_owned_manual_config(): void {
		$fixture = $this->create_deploy_owned_config_fixture( 'deploy-manual', with_operator_note: true );

		try {
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'path' )->willReturn( $fixture['sidecar'] );
			$secrets->expects( self::once() )->method( 'assert_managed_storage_deletable' );
			$secrets->expects( self::once() )->method( 'delete_managed_storage' );

			$this->remover( $secrets, new WpConfigSecretsPathWriter(), $fixture['config'] )->remove();

			self::assertSame( $fixture['contents'], $this->read_fixture_file( $fixture['config'] ) );
			self::assertFileExists( $fixture['note'] );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
		} finally {
			unset( $GLOBALS['ran_booster_shared_host_stat'] );
			$this->cleanup_temp_tree( $fixture['root'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_single_site_uninstall_deletes_real_secrets_store_on_disk_while_preserving_deploy_owned_manual_config(): void {
		$fixture   = $this->create_deploy_owned_config_fixture( 'deploy-real', with_operator_note: true );
		$lock      = $fixture['sidecar'] . '.lock';
		$key_store = new InMemorySiteKeyStore( $fixture['root'] );

		try {
			$secrets = new SecretsFile( $fixture['sidecar'], array(), null, $key_store );
			$this->save_test_credential( $secrets, 'cred_one', 'synthetic-token-value', 'alpha', 'Alpha', 'token' );
			self::assertFileExists( $fixture['sidecar'] );
			self::assertFileExists( $lock );
			self::assertNotNull( $key_store->load( false ) );

			$this->remover( $secrets, new WpConfigSecretsPathWriter(), $fixture['config'] )->remove();

			self::assertFileDoesNotExist( $fixture['sidecar'] );
			self::assertFileDoesNotExist( $lock );
			self::assertNull( $key_store->load( false ) );
			self::assertFileExists( $fixture['note'] );
			self::assertDirectoryExists( $fixture['operator'] );
			self::assertSame( $fixture['contents'], $this->read_fixture_file( $fixture['config'] ) );
			self::assertNotContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertSame( 'preserved', $GLOBALS['ran_booster_uninstall_options']['unrelated_option'] );
		} finally {
			InMemorySiteKeyStore::reset( $fixture['root'] );
			unset( $GLOBALS['ran_booster_shared_host_stat'] );
			$this->cleanup_temp_tree( $fixture['root'] );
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
		$fixture = $this->create_deploy_owned_config_fixture( 'deploy-refuse', $body );

		try {
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'path' )->willReturn( $fixture['sidecar'] );
			$secrets->expects( self::never() )->method( 'delete_managed_storage' );

			$failure = $this->assert_remove_throws(
				$this->remover( $secrets, new WpConfigSecretsPathWriter(), $fixture['config'] ),
				WpConfigPathWriteException::class
			);
			self::assertSame( 'config_owner_invalid', $failure->reason() );
			self::assertArrayHasKey( SiteKeyStore::OPTION_NAME, $GLOBALS['ran_booster_uninstall_options'] );
			self::assertContains( 'wp_ran_booster_packages', $this->database->tables );
			self::assertSame( $fixture['contents'], $this->read_fixture_file( $fixture['config'] ) );
		} finally {
			unset( $GLOBALS['ran_booster_shared_host_stat'] );
			$this->cleanup_temp_tree( $fixture['root'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_option_lookups_pair_sargable_and_binary_predicates_with_case_sensitivity(): void {
		$uppercase_version = strtoupper( Database::VERSION_OPTION );
		$uppercase_notice  = strtoupper( GitHubSupplierNotice::OPTION );
		$GLOBALS['ran_booster_uninstall_options'][ $uppercase_version ] = 'unrelated-version-case';
		$GLOBALS['ran_booster_uninstall_options'][ $uppercase_notice ]  = 'unrelated-notice-case';

		$remover = $this->default_remover();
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
		self::assertArrayNotHasKey( GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_uninstall_options'] );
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
		$webhook_lock   = AtomicStorage::WEBHOOK_LOCK_PREFIX . str_repeat( 'a', 32 );
		$notice_lock    = AtomicStorage::NOTICE_LOCK_PREFIX . str_repeat( 'b', 32 );
		$webhook_replay = AtomicStorage::WEBHOOK_REPLAY_PREFIX . str_repeat( 'e', 40 );
		$upper_webhook  = strtoupper( AtomicStorage::WEBHOOK_LOCK_PREFIX ) . 'other';
		$upper_notice   = strtoupper( AtomicStorage::NOTICE_LOCK_PREFIX ) . 'other';
		$upper_replay   = strtoupper( AtomicStorage::WEBHOOK_REPLAY_PREFIX ) . 'other';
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
		$this->assert_cache_keys_deleted(
			array(
				array( 'alloptions', 'options' ),
				array( 'notoptions', 'options' ),
			)
		);

		// Failure during ephemeral lock prefix cleanup aborts uninstall cleanly.
		$this->database->failure_contains = $this->database->esc_like( AtomicStorage::WEBHOOK_LOCK_PREFIX ) . '%';
		$this->assert_remove_throws( $remover, expected_message: 'Booster options could not be removed.' );
	}

	private function assert_preflight_refuses_without_mutation( string $message = 'before cleanup' ): void {
		$options = $GLOBALS['ran_booster_uninstall_options'];
		$tables  = $this->database->tables;
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( null );
		$secrets->expects( self::never() )->method( 'delete_managed_storage' );

		$this->assert_remove_throws(
			$this->remover( $secrets, $this->createStub( WpConfigSecretsPathWriter::class ) ),
			message_contains: $message
		);
		self::assertSame( $options, $GLOBALS['ran_booster_uninstall_options'] );
		self::assertSame( $tables, $this->database->tables );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_deleted_options'] );
		self::assertSame( array(), $GLOBALS['ran_booster_uninstall_cron_calls'] );
	}

	/**
	 * Assert that calling remove() throws the expected exception without swallowing PHPUnit failures.
	 *
	 * @template T of \Throwable
	 * @param class-string<T> $expected_class
	 * @return T
	 */
	private function assert_remove_throws(
		LocalDataRemover $remover,
		string $expected_class = RuntimeException::class,
		?string $expected_message = null,
		?string $message_contains = null
	): \Throwable {
		$caught = null;
		try {
			$remover->remove();
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught );
		if ( null !== $expected_message ) {
			self::assertSame( $expected_message, $caught->getMessage() );
		}
		if ( null !== $message_contains ) {
			self::assertStringContainsString( $message_contains, $caught->getMessage() );
		}

		return $caught;
	}

	/** @param list<array{string, string}> $entries */
	private function assert_cache_keys_deleted( array $entries ): void {
		foreach ( $entries as [ $key, $group ] ) {
			self::assertContains(
				array(
					'key'   => $key,
					'group' => $group,
				),
				$GLOBALS['ran_booster_uninstall_cache_deletes']
			);
		}
	}

	private function default_remover(): LocalDataRemover {
		return $this->remover( $this->secrets( null ), $this->createStub( WpConfigSecretsPathWriter::class ) );
	}

	private function use_uppercase_prefix( int $mode ): void {
		$this->database->prefix                 = 'WP_';
		$this->database->base_prefix            = 'WP_';
		$this->database->options                = 'WP_options';
		$this->database->usermeta               = 'WP_usermeta';
		$this->database->lower_case_table_names = $mode;
	}

	private function drop_table_from_fixture( string $table ): void {
		$this->database->tables = array_values( array_diff( $this->database->tables, array( $table ) ) );
	}

	/** @return array{provider: string, state: ?string, resolved_at: mixed, resolved_by: mixed} */
	private function attempt_row( string $provider, ?string $state, mixed $resolved_at = null, mixed $resolved_by = null ): array {
		return array(
			'provider'    => $provider,
			'state'       => $state,
			'resolved_at' => $resolved_at,
			'resolved_by' => $resolved_by,
		);
	}

	/** @return array{package_type: int, package: string, source: string, release_configuration?: ?string} */
	private function package_row(
		int $type,
		string $package,
		PackageSource $source = PackageSource::RELEASE_ASSET,
		?string $release_configuration = null
	): array {
		$row = array(
			'package_type' => $type,
			'package'      => $package,
			'source'       => $source->value,
		);
		if ( null !== $release_configuration ) {
			$row['release_configuration'] = $release_configuration;
		}

		return $row;
	}

	/**
	 * @param array<string, string>      $response
	 * @param array<string, string>|null $no_update
	 * @param array<string, string>|null $offers
	 * @param array<string, string>|null $checked
	 */
	private function update_transient(
		array $response,
		bool $theme = false,
		?array $no_update = null,
		?array $offers = null,
		?array $checked = null,
		int $last_checked = self::DEFAULT_LAST_CHECKED
	): \stdClass {
		$offer     = static fn ( string $version ): array|object => $theme
			? array( 'new_version' => $version )
			: (object) array( 'new_version' => $version );
		$transient = array( 'last_checked' => $last_checked );
		if ( null !== $checked ) {
			$transient['checked'] = $checked;
		}
		$transient['response'] = array_map( $offer, $response );
		if ( null !== $no_update ) {
			$transient['no_update'] = array_map( $offer, $no_update );
		}
		if ( null !== $offers ) {
			$transient['ran_wp_release_updater_metadata_offers'] = array_map(
				static fn ( string $version ): array => array( 'checked' => $version ),
				$offers
			);
		}

		return (object) $transient;
	}

	/** @param list<string> $logs */
	private function assert_uninstall_logs_empty( array $logs ): void {
		foreach ( $logs as $log ) {
			self::assertSame( array(), $GLOBALS[ 'ran_booster_uninstall_' . $log ] );
		}
	}

	/** @return array{update_plugins: \stdClass, update_themes: \stdClass} */
	private function acme_update_transients( bool $include_theme_offers = true ): array {
		return array(
			'update_plugins' => $this->update_transient(
				response: array(
					'acme-plugin/acme-plugin.php' => '1.1.0',
					'standalone/standalone.php'   => '2.1.0',
				),
				offers: array(
					'acme-plugin/acme-plugin.php' => '1.0.0',
					'standalone/standalone.php'   => '2.0.0',
				)
			),
			'update_themes'  => $this->update_transient(
				response: array(
					'acme-theme'       => '1.2.0',
					'standalone-theme' => '3.1.0',
				),
				theme: true,
				offers: $include_theme_offers
					? array(
						'acme-theme'       => '1.0.0',
						'standalone-theme' => '3.0.0',
					)
					: null
			),
		);
	}

	private function seed_acme_release_packages_and_transients( bool $include_theme_offers = true ): void {
		$this->database->packages = array(
			$this->package_row( 1, 'acme-plugin/acme-plugin.php' ),
			$this->package_row( 2, 'acme-theme' ),
		);
		foreach ( $this->acme_update_transients( $include_theme_offers ) as $name => $transient ) {
			$GLOBALS['ran_booster_uninstall_transients'][ $name ] = $transient;
		}
	}

	/**
	 * Create a deploy-owned wp-config.php fixture using the shared-host stat seam.
	 *
	 * @return array{root: string, operator: string, sidecar: string, config: string, contents: string, note: string}
	 */
	private function create_deploy_owned_config_fixture(
		string $slug,
		?string $body_template = null,
		bool $with_operator_note = false
	): array {
		require_once dirname( __DIR__ ) . '/Secrets/fixtures/shared-host-functions.php';

		$root     = $this->make_temp_root( $slug );
		$operator = $root . '/operator-storage';
		$sidecar  = $operator . '/ran-booster-store.json';
		$note     = $operator . '/operator-note.txt';
		$config   = $root . '/wp-config.php';
		$body     = null === $body_template
			? $this->manual_secrets_define( $operator )
			: str_replace( '@dir', addcslashes( $operator, "\\'" ), $body_template );
		$contents = $this->wp_config_stub( $body );

		$this->make_dir( $operator );
		$this->write_fixture_file( $config, $contents );
		if ( $with_operator_note ) {
			$this->write_fixture_file( $note, 'keep' );
		}
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path'     => $config,
			'uid'      => posix_geteuid() + 10000,
			'gid'      => posix_getegid(),
			'writable' => false,
		);

		return array(
			'root'     => $root,
			'operator' => $operator,
			'sidecar'  => $sidecar,
			'config'   => $config,
			'contents' => $contents,
			'note'     => $note,
		);
	}

	private function save_test_credential(
		SecretsFile $secrets,
		string $id,
		string $secret,
		string $provider = 'gh',
		string $label = 'Active',
		string $kind = 'classic'
	): void {
		$secrets->save_credential(
			$provider,
			$id,
			array(
				'label'         => $label,
				'kind'          => $kind,
				'configuration' => array(),
			),
			$secret
		);
	}

	private function wp_config_stub( string $body = '' ): string {
		return "<?php\n" . $body . "/* That's all, stop editing! Happy publishing. */\n";
	}

	private function manual_secrets_define( string $directory ): string {
		return sprintf( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n", addcslashes( $directory, "\\'" ) );
	}

	private function make_temp_root( string $slug ): string {
		$root = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-' . $slug . '-' . bin2hex( random_bytes( 6 ) );
		$this->make_dir( $root );

		return $root;
	}

	private function make_dir( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only disposable native filesystem fixtures.
		self::assertTrue( mkdir( $directory, 0700, true ) );
	}

	private function write_fixture_file( string $path, string $contents, ?int $mode = null ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes for native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
		if ( null !== $mode ) {
			$this->chmod_fixture_path( $path, $mode );
		}
	}

	private function read_fixture_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read disposable fixture files to assert exact on-disk outcomes.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );

		return $contents;
	}

	private function chmod_fixture_path( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set exact POSIX permissions on disposable native fixtures.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private function cleanup_temp_tree( string $root ): void {
		$temp_prefix = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-';
		if ( ! str_starts_with( $root, $temp_prefix ) || ! is_dir( $root ) ) {
			return;
		}
		$this->remove_directory_contents( $root );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories owned by this test.
		rmdir( $root );
	}

	private function remove_directory_contents( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore traversal permissions before removing disposable fixture trees.
		chmod( $directory, 0700 );
		$entries = scandir( $directory );
		if ( ! is_array( $entries ) ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $directory . '/' . $entry;
			if ( is_link( $path ) || ! is_dir( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files owned by this test.
				unlink( $path );
			} else {
				$this->remove_directory_contents( $path );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories owned by this test.
				rmdir( $path );
			}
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
