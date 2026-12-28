<?php
/**
 * Early-translation boundary tests for storage, deployment, and runtime failures.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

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
 * Each phase runs in its own process because it defines the global WordPress functions.
 */
final class PackageStorageFailureEarlyTranslationTest extends TestCase {

	/** @var array<string, string> */
	private const STORAGE_FACTORIES = array(
		'query_failed'               => 'ran_booster_storage_query_failed',
		'write_failed'               => 'ran_booster_storage_write_failed',
		'transaction_unavailable'    => 'ran_booster_storage_transaction_unavailable',
		'unsupported_database'       => 'ran_booster_storage_database_unsupported',
		'duplicate_package_rows'     => 'ran_booster_storage_duplicate_package',
		'invalid_provider_identity'  => 'ran_booster_storage_invalid_provider_identity',
		'repository_source_conflict' => 'ran_booster_repository_source_conflict',
	);

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failures_do_not_translate_before_init(): void {
		$this->define_wordpress_functions( false );

		foreach ( self::STORAGE_FACTORIES as $factory => $diagnostic_id ) {
			$failure = PackageStorageFailure::$factory();
			self::assertSame( $diagnostic_id, $failure->get_diagnostic_id(), $factory );
			self::assertSame( $diagnostic_id, $failure->getMessage(), 'Before init the diagnostic ID stands in for the message.' );
		}

		self::assertSame(
			'ran_booster_storage_verification_failed',
			PackageStorageFailure::after_write_could_not_be_verified( PackageStorageOperation::UPDATE )->getMessage()
		);
		self::assertSame(
			'ran_booster_repository_source_conflict',
			PackageStorageFailure::repository_source_conflict( 'owner/plugin.php' )->getMessage()
		);

		foreach ( $this->domain_failure_messages() as $label => [ $actual, $before ] ) {
			self::assertSame( $before, $actual, $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failures_translate_after_init(): void {
		$this->define_wordpress_functions( true );

		foreach ( self::STORAGE_FACTORIES as $factory => $diagnostic_id ) {
			$failure = PackageStorageFailure::$factory();
			self::assertSame( $diagnostic_id, $failure->get_diagnostic_id(), $factory );
			self::assertStringStartsWith( '[translated] ', $failure->getMessage(), $factory );
			self::assertNotSame( $diagnostic_id, $failure->getMessage(), $factory );
		}

		$conflict = PackageStorageFailure::repository_source_conflict( 'owner/plugin.php' )->getMessage();
		self::assertStringStartsWith( '[translated] ', $conflict );
		self::assertStringContainsString( 'owner/plugin.php', $conflict );

		$unverified = PackageStorageFailure::after_write_could_not_be_verified( PackageStorageOperation::UPDATE )->getMessage();
		self::assertStringStartsWith( '[translated] ', $unverified );
		self::assertStringContainsString( 'The saved state may have changed', $unverified );

		foreach ( $this->domain_failure_messages() as $label => [ $actual, , $after ] ) {
			self::assertSame( '[translated] ' . $after, $actual, $label );
		}
	}

	/**
	 * Build every domain failure message after global WordPress doubles are loaded.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	private function domain_failure_messages(): array {
		$active_attempt = array(
			'id'             => 1,
			'correlation_id' => str_repeat( 'a', 32 ),
			'state'          => 'running',
			'package_type'   => 'plugin',
			'package_slug'   => 'demo/demo.php',
		);

		return array(
			'database compatibility message'     => array( ( new DatabaseCompatibilityFailure( 'sqlite' ) )->getMessage(), DatabaseCompatibilityFailure::REQUIREMENT, DatabaseCompatibilityFailure::REQUIREMENT ),
			'database compatibility requirement' => array( DatabaseCompatibilityFailure::translated_requirement(), DatabaseCompatibilityFailure::REQUIREMENT, DatabaseCompatibilityFailure::REQUIREMENT ),
			'database lifecycle message'         => array( ( new DatabaseLifecycleFailure( 'missing_table' ) )->getMessage(), DatabaseLifecycleFailure::REQUIREMENT, DatabaseLifecycleFailure::REQUIREMENT ),
			'database lifecycle summary'         => array( DatabaseLifecycleFailure::translated_summary(), DatabaseLifecycleFailure::SUMMARY, DatabaseLifecycleFailure::SUMMARY ),
			'database lifecycle requirement'     => array( DatabaseLifecycleFailure::translated_requirement(), DatabaseLifecycleFailure::REQUIREMENT, DatabaseLifecycleFailure::REQUIREMENT ),
			'deployment unavailable'             => array( DeploymentStorageFailure::unavailable()->getMessage(), 'ran_booster_deployment_storage_unavailable', 'Booster could not safely store deployment state.' ),
			'deployment inconsistent'            => array( DeploymentStorageFailure::inconsistent()->getMessage(), 'ran_booster_deployment_storage_inconsistent', 'Booster could not verify persisted deployment state.' ),
			'deployment folder managed'          => array( DeploymentStorageFailure::folder_managed()->getMessage(), 'ran_booster_deployment_storage_inconsistent', 'Booster could not verify persisted deployment state.' ),
			'deployment contention'              => array( DeploymentStorageFailure::contention( $active_attempt )->getMessage(), 'ran_booster_deployment_already_running', 'Another Booster deployment is already running.' ),
			'deployment left running'            => array( DeploymentStorageFailure::left_running( $active_attempt )->getMessage(), 'ran_booster_deployment_left_running', 'Booster left a deployment attempt running.' ),
			'deployment invalid record'          => array( DeploymentStorageFailure::invalid_record()->getMessage(), 'ran_booster_deployment_invalid_record', 'Booster found an invalid deployment record.' ),
			'deployment not found'               => array( DeploymentStorageFailure::not_found()->getMessage(), 'ran_booster_deployment_not_found', 'The deployment attempt is no longer available.' ),
			'deployment delivery conflict'       => array( DeploymentStorageFailure::delivery_conflict()->getMessage(), 'ran_booster_deployment_delivery_conflict', 'The provider delivery ID was reused with different authenticated content.' ),
			'deployment commit failed'           => array( DeploymentStorageFailure::transaction_commit_failed()->getMessage(), 'ran_booster_deployment_commit_failed', 'Booster could not commit deployment state.' ),
			'deployment unsupported database'    => array( DeploymentStorageFailure::unsupported_database()->getMessage(), 'ran_booster_deployment_database_unsupported', 'Booster deployment storage is unavailable because the database is unsupported.' ),
			'deployment capacity exhausted'      => array( DeploymentStorageFailure::capacity_exhausted()->getMessage(), 'ran_booster_deployment_capacity_exhausted', 'Booster deployment history is full. Resolve queued, running, or needs-attention deployments before retrying.' ),
			'plugin not found generic'           => array( PluginNotFound::for_identifier()->getMessage(), 'ran_booster_plugin_not_found', 'Plugin not found.' ),
			'plugin not found named'             => array( PluginNotFound::for_identifier( 'demo/demo.php' )->getMessage(), 'ran_booster_plugin_not_found', 'Plugin "demo/demo.php" not found.' ),
			'theme not found generic'            => array( ThemeNotFound::for_identifier()->getMessage(), 'ran_booster_theme_not_found', 'Theme not found.' ),
			'theme not found named'              => array( ThemeNotFound::for_identifier( 'demo-theme' )->getMessage(), 'ran_booster_theme_not_found', 'Theme "demo-theme" not found.' ),
			'unsupported runtime multisite'      => array( UnsupportedRuntimeException::multisite()->getMessage(), UnsupportedRuntimeException::ERROR_CODE, 'Booster managed operations are unavailable on WordPress Multisite.' ),
			'guard self update blocked'          => array( $this->capture_runtime_message( static fn () => PackageMutationGuard::assert_plugin_file_allowed( PackageMutationGuard::BOOSTER_PLUGIN_FILE ) ), 'ran_booster_self_update_blocked', 'Booster cannot manage its own plugin files.' ),
			'guard target count exceeded'        => array( $this->capture_runtime_message( static fn () => PackageMutationGuard::assert_deployment_target_count( PackageMutationGuard::MAX_DEPLOYMENT_TARGETS + 1 ) ), 'ran_booster_target_count_exceeded', 'A webhook delivery matches too many managed packages.' ),
			'credential usage db unavailable'    => array( $this->capture_runtime_message( static fn () => ( new CredentialUsageReader( new \stdClass() ) )->read( 'gh', 'cred_1' ) ), 'ran_booster_credential_usage_db_unavailable', 'Booster could not verify repository credential usage because database storage is unavailable.' ),
			'credential reassign db unavailable' => array( $this->capture_runtime_message( static fn () => ( new CredentialUsageReader( new \stdClass() ) )->reassign( 'gh', 'cred_1', null ) ), 'ran_booster_credential_reassign_db_unavailable', 'Booster could not reassign connected packages because database storage is unavailable.' ),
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
