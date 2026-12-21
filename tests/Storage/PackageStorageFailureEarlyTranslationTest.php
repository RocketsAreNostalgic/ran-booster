<?php

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageMutationGuard;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\ThemeNotFound;
use RuntimeException;

/**
 * Package storage is read while the plugin file loads, before the textdomain exists. A failure built
 * then must not translate (WordPress logs a doing-it-wrong notice for any early translation).
 * Each test runs in its own process because it defines the global WordPress functions.
 */
final class PackageStorageFailureEarlyTranslationTest extends TestCase {

	/** @return array<string, array{string, string}> */
	public static function factories(): array {
		return array(
			'query failed'               => array( 'query_failed', 'ran_booster_storage_query_failed' ),
			'write failed'               => array( 'write_failed', 'ran_booster_storage_write_failed' ),
			'transaction unavailable'    => array( 'transaction_unavailable', 'ran_booster_storage_transaction_unavailable' ),
			'unsupported database'       => array( 'unsupported_database', 'ran_booster_storage_database_unsupported' ),
			'duplicate package rows'     => array( 'duplicate_package_rows', 'ran_booster_storage_duplicate_package' ),
			'invalid provider identity'  => array( 'invalid_provider_identity', 'ran_booster_storage_invalid_provider_identity' ),
			'repository source conflict' => array( 'repository_source_conflict', 'ran_booster_repository_source_conflict' ),
		);
	}

	#[DataProvider( 'factories' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_failure_built_before_init_does_not_translate( string $factory, string $diagnostic_id ): void {
		$this->define_wordpress_functions( false );

		$failure = PackageStorageFailure::$factory();

		self::assertSame( $diagnostic_id, $failure->get_diagnostic_id() );
		self::assertSame( $diagnostic_id, $failure->getMessage(), 'Before init the diagnostic ID stands in for the message.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_unverified_write_failure_and_a_shared_repository_owner_do_not_translate_before_init(): void {
		$this->define_wordpress_functions( false );

		self::assertSame(
			'ran_booster_storage_verification_failed',
			PackageStorageFailure::after_write_could_not_be_verified( PackageStorageOperation::UPDATE )->getMessage()
		);
		self::assertSame( 'ran_booster_repository_source_conflict', PackageStorageFailure::repository_source_conflict( 'owner/plugin.php' )->getMessage() );
	}

	#[DataProvider( 'factories' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_failure_built_after_init_is_translated( string $factory, string $diagnostic_id ): void {
		$this->define_wordpress_functions( true );

		$failure = PackageStorageFailure::$factory();

		self::assertSame( $diagnostic_id, $failure->get_diagnostic_id() );
		self::assertStringStartsWith( '[translated] ', $failure->getMessage() );
		self::assertNotSame( $diagnostic_id, $failure->getMessage() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_shared_repository_owner_is_named_in_the_translated_message_after_init(): void {
		$this->define_wordpress_functions( true );

		self::assertStringContainsString( 'owner/plugin.php', PackageStorageFailure::repository_source_conflict( 'owner/plugin.php' )->getMessage() );
		self::assertStringContainsString(
			'The saved state may have changed',
			PackageStorageFailure::after_write_could_not_be_verified( PackageStorageOperation::UPDATE )->getMessage()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_database_and_storage_domain_failures_do_not_translate_before_init(): void {
		$this->define_wordpress_functions( false );

		$compatibility = new DatabaseCompatibilityFailure( 'sqlite' );
		self::assertSame( DatabaseCompatibilityFailure::REQUIREMENT, $compatibility->getMessage() );
		self::assertSame( DatabaseCompatibilityFailure::REQUIREMENT, DatabaseCompatibilityFailure::translated_requirement() );

		$lifecycle = new DatabaseLifecycleFailure( 'missing_table' );
		self::assertSame( DatabaseLifecycleFailure::REQUIREMENT, $lifecycle->getMessage() );
		self::assertSame( DatabaseLifecycleFailure::SUMMARY, DatabaseLifecycleFailure::translated_summary() );
		self::assertSame( DatabaseLifecycleFailure::REQUIREMENT, DatabaseLifecycleFailure::translated_requirement() );

		$active_attempt = array(
			'id'             => 1,
			'correlation_id' => str_repeat( 'a', 32 ),
			'state'          => 'running',
			'package_type'   => 'plugin',
			'package_slug'   => 'demo/demo.php',
		);
		self::assertSame( 'ran_booster_deployment_storage_unavailable', DeploymentStorageFailure::unavailable()->getMessage() );
		self::assertSame( 'ran_booster_deployment_storage_inconsistent', DeploymentStorageFailure::inconsistent()->getMessage() );
		self::assertSame( 'ran_booster_deployment_storage_inconsistent', DeploymentStorageFailure::folder_managed()->getMessage() );
		self::assertSame( 'ran_booster_deployment_already_running', DeploymentStorageFailure::contention( $active_attempt )->getMessage() );
		self::assertSame( 'ran_booster_deployment_left_running', DeploymentStorageFailure::left_running( $active_attempt )->getMessage() );
		self::assertSame( 'ran_booster_deployment_invalid_record', DeploymentStorageFailure::invalid_record()->getMessage() );
		self::assertSame( 'ran_booster_deployment_not_found', DeploymentStorageFailure::not_found()->getMessage() );
		self::assertSame( 'ran_booster_deployment_delivery_conflict', DeploymentStorageFailure::delivery_conflict()->getMessage() );
		self::assertSame( 'ran_booster_deployment_commit_failed', DeploymentStorageFailure::transaction_commit_failed()->getMessage() );
		self::assertSame( 'ran_booster_deployment_database_unsupported', DeploymentStorageFailure::unsupported_database()->getMessage() );
		self::assertSame( 'ran_booster_deployment_capacity_exhausted', DeploymentStorageFailure::capacity_exhausted()->getMessage() );

		self::assertSame( 'ran_booster_plugin_not_found', PluginNotFound::for_identifier()->getMessage() );
		self::assertSame( 'ran_booster_plugin_not_found', PluginNotFound::for_identifier( 'demo/demo.php' )->getMessage() );
		self::assertSame( 'ran_booster_theme_not_found', ThemeNotFound::for_identifier()->getMessage() );
		self::assertSame( 'ran_booster_theme_not_found', ThemeNotFound::for_identifier( 'demo-theme' )->getMessage() );
		self::assertSame( UnsupportedRuntimeException::ERROR_CODE, UnsupportedRuntimeException::multisite()->getMessage() );

		self::assertSame(
			'ran_booster_self_update_blocked',
			$this->capture_runtime_message( static fn () => PackageMutationGuard::assert_plugin_file_allowed( PackageMutationGuard::BOOSTER_PLUGIN_FILE ) )
		);
		self::assertSame(
			'ran_booster_target_count_exceeded',
			$this->capture_runtime_message( static fn () => PackageMutationGuard::assert_deployment_target_count( PackageMutationGuard::MAX_DEPLOYMENT_TARGETS + 1 ) )
		);
		self::assertSame(
			'ran_booster_credential_usage_db_unavailable',
			$this->capture_runtime_message( static fn () => ( new CredentialUsageReader( new \stdClass() ) )->read( 'gh', 'cred_1' ) )
		);
		self::assertSame(
			'ran_booster_credential_reassign_db_unavailable',
			$this->capture_runtime_message( static fn () => ( new CredentialUsageReader( new \stdClass() ) )->reassign( 'gh', 'cred_1', null ) )
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_database_and_storage_domain_failures_translate_after_init(): void {
		$this->define_wordpress_functions( true );

		self::assertSame( '[translated] ' . DatabaseCompatibilityFailure::REQUIREMENT, ( new DatabaseCompatibilityFailure( 'sqlite' ) )->getMessage() );
		self::assertSame( '[translated] ' . DatabaseCompatibilityFailure::REQUIREMENT, DatabaseCompatibilityFailure::translated_requirement() );
		self::assertSame( '[translated] ' . DatabaseLifecycleFailure::SUMMARY, DatabaseLifecycleFailure::translated_summary() );
		self::assertSame( '[translated] ' . DatabaseLifecycleFailure::REQUIREMENT, ( new DatabaseLifecycleFailure( 'missing_table' ) )->getMessage() );
		self::assertSame( '[translated] Booster could not safely store deployment state.', DeploymentStorageFailure::unavailable()->getMessage() );
		self::assertSame( '[translated] Booster could not verify persisted deployment state.', DeploymentStorageFailure::inconsistent()->getMessage() );
		self::assertSame( '[translated] Booster deployment storage is unavailable because the database is unsupported.', DeploymentStorageFailure::unsupported_database()->getMessage() );
		self::assertSame( '[translated] Plugin not found.', PluginNotFound::for_identifier()->getMessage() );
		self::assertSame( '[translated] Plugin "demo/demo.php" not found.', PluginNotFound::for_identifier( 'demo/demo.php' )->getMessage() );
		self::assertSame( '[translated] Theme not found.', ThemeNotFound::for_identifier()->getMessage() );
		self::assertSame( '[translated] Theme "demo-theme" not found.', ThemeNotFound::for_identifier( 'demo-theme' )->getMessage() );
		self::assertSame( '[translated] Booster managed operations are unavailable on WordPress Multisite.', UnsupportedRuntimeException::multisite()->getMessage() );

		self::assertSame(
			'[translated] Booster cannot manage its own plugin files.',
			$this->capture_runtime_message( static fn () => PackageMutationGuard::assert_plugin_file_allowed( PackageMutationGuard::BOOSTER_PLUGIN_FILE ) )
		);
		self::assertSame(
			'[translated] A webhook delivery matches too many managed packages.',
			$this->capture_runtime_message( static fn () => PackageMutationGuard::assert_deployment_target_count( PackageMutationGuard::MAX_DEPLOYMENT_TARGETS + 1 ) )
		);
		self::assertSame(
			'[translated] Booster could not verify repository credential usage because database storage is unavailable.',
			$this->capture_runtime_message( static fn () => ( new CredentialUsageReader( new \stdClass() ) )->read( 'gh', 'cred_1' ) )
		);
		self::assertSame(
			'[translated] Booster could not reassign connected packages because database storage is unavailable.',
			$this->capture_runtime_message( static fn () => ( new CredentialUsageReader( new \stdClass() ) )->reassign( 'gh', 'cred_1', null ) )
		);
	}

	/** @param callable(): mixed $callback */
	private function capture_runtime_message( callable $callback ): string {
		try {
			$callback();
		} catch ( RuntimeException $exception ) {
			return $exception->getMessage();
		}

		self::fail( 'Expected RuntimeException to be thrown.' );
	}

	private function define_wordpress_functions( bool $init_has_run ): void {
		$GLOBALS['ran_booster_test_init_has_run'] = $init_has_run;
		require_once __DIR__ . '/PackageStorageFailureWordPressFunctions.php';
	}
}
