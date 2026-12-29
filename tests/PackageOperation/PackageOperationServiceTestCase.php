<?php
/**
 * Shared test harness base for package operation service and dashboard workflow tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Theme;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use Throwable;

abstract class PackageOperationServiceTestCase extends TestCase {
	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected function input( string $action, array $overrides = array() ): array {
		return array_merge(
			array(
				'file'                                => 'example/example.php',
				'stylesheet'                          => 'example',
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => DeploymentPolicy::MANUAL->value,
				'expected_provider'                   => 'gh',
				'expected_provider_repository_id'     => 'R_example',
				'expected_repository'                 => 'owner/example',
				'expected_branch'                     => 'main',
				'expected_credential_id'              => '',
				'expected_subdirectory'               => '',
				'expected_private'                    => '0',
				'expected_package_slug'               => 'example',
				'expected_deployment_policy'          => DeploymentPolicy::MANUAL->value,
				'expected_source'                     => 'branch',
				'expected_source_revision'            => '1',
				'expected_adoption_token'             => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				'confirm_package_removal'             => '1',
			),
			$overrides,
			array( '_type' => str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme' )
		);
	}

	/**
	 * @param 'failed'|'succeeded' $status
	 * @return array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string, provider_message?: string}
	 */
	protected static function operation_result( string $status, string $outcome_code, string $correlation_id = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', ?string $provider_message = null ): array {
		$result = array(
			'status'         => $status,
			'correlation_id' => $correlation_id,
			'outcome_code'   => $outcome_code,
		);
		if ( null !== $provider_message ) {
			$result['provider_message'] = $provider_message;
		}
		return $result;
	}

	/** @param array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string, provider_message?: string}|null $result */
	protected function coordinator( ?Throwable $failure = null, ?array $result = null ): OperationCoordinator {
		$coordinator          = new OperationCoordinator();
		$coordinator->failure = $failure;
		if ( null !== $result ) {
			$coordinator->result = $result;
		}
		return $coordinator;
	}

	protected function service(
		OperationPluginRepository $plugins,
		OperationThemeRepository $themes,
		OperationCoordinator $coordinator,
		?OperationUpdaterLock $updater_lock = null,
		?RepositorySourceGuardDatabase $source_database = null,
		?ActivityStore $activity = null
	): PackageOperationService {
		$updater_lock ??= new OperationUpdaterLock();
		if ( null === $source_database ) {
			$source_database = new RepositorySourceGuardDatabase();
			foreach ( array(
				1 => $plugins->package,
				2 => $themes->package,
			) as $type => $package ) {
				if ( null !== $package->find_repository() && null !== $package->get_provider_code() && null !== $package->get_provider_repository_id() ) {
					$source_database->rows[] = (object) array(
						'type'                   => $type,
						'package'                => $package->get_identifier(),
						'provider'               => $package->get_provider_code(),
						'provider_repository_id' => $package->get_provider_repository_id(),
						'source'                 => $package->get_source()->value,
					);
				}
			}
		}

		$attempt_connection = $this->createStub( \wpdb::class );
		$attempt_connection->method( 'prepare' )->willReturn( 'fixture read' );
		$attempt_connection->method( 'get_results' )->willReturn( array() );
		$attempts = new DeploymentAttemptRepository( $attempt_connection, 'fixture_attempts', database_lifecycle: $this->createStub( Database::class ) );

		$gateway = $this->createStub( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->willReturnCallback( static fn ( string $type ): array => array( ( 'plugin' === $type ? 'example/example.php' : 'example' ) => 'Example' ) );
		$gateway->method( 'installed_fingerprint' )->willReturnCallback( static fn ( string $type, string $id ): string => hash( 'sha256', $type . '|' . $id ) );
		$gateway->method( 'deletion_postcondition' )->willReturn( static fn (): bool => true );
		foreach ( array( 'plugin_path_is_safe', 'delete_plugin', 'theme_path_is_safe', 'delete_theme' ) as $method ) {
			$gateway->method( $method )->willReturn( true );
		}

		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $updater_lock ),
			$updater_lock,
			new RepositorySourceGuard( $source_database, $this->createStub( Database::class ) ),
			$activity
		);
	}

	protected function service_for_plugin(
		?OperationPluginRepository $plugins = null,
		?OperationCoordinator $coordinator = null,
		?OperationUpdaterLock $lock = null
	): PackageOperationService {
		return $this->service(
			$plugins ?? new OperationPluginRepository( $this->plugin() ),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			$coordinator ?? new OperationCoordinator(),
			$lock
		);
	}

	protected function dashboard( OperationCoordinator $coordinator, ?Plugin $plugin = null, ?ProviderRegistry $providers = null, ?Theme $theme = null ): Dashboard {
		$plugins  = new OperationPluginRepository( $plugin ?? $this->plugin() );
		$themes   = new OperationThemeRepository( $theme ?? new OperationTheme( 'example' ) );
		$secrets  = new SecretsFile( null, array() );
		$registry = new ProviderRegistry( array() );

		return new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry ),
			null,
			null,
			$this->service( $plugins, $themes, $coordinator ),
			providers: $providers
		);
	}

	/** @return array{operation: string, identifier: string}|null */
	protected function invoke_package_success_notice( Dashboard $dashboard, string $type, ?ProviderRegistry $providers = null ): ?array {
		return ( new PackageAdminController( providers: $providers ) )->add_success_notice( $dashboard, $type );
	}

	/** @return array<string, string> */
	protected function redirect_query( string $redirect ): array {
		$parts = \wp_parse_url( $redirect );
		$query = is_array( $parts ) ? ( $parts['query'] ?? null ) : null;
		self::assertIsString( $query );
		parse_str( $query, $parameters );

		/** @var array<string, string> $parameters */
		return $parameters;
	}

	protected function installed_plugin( string $file = 'example/example.php' ): Plugin {
		return Plugin::from_wp_array(
			$file,
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
			)
		);
	}

	protected function plugin( string $file = 'example/example.php', string $repository_id = 'R_example' ): Plugin {
		$plugin = $this->installed_plugin( $file );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', $repository_id, 'main' ) );
		$plugin->set_adoption_token( 'gh:' . $repository_id . ':11111111-1111-4111-8111-111111111111' );
		return $plugin;
	}

	protected function managed_package( string $type ): Plugin|Theme {
		if ( 'plugin' === $type ) {
			return $this->plugin();
		}
		$theme = new OperationTheme( 'example' );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		return $theme;
	}
}
