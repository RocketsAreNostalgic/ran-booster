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

use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\SqlReadConnection;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Theme;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

abstract class PackageOperationServiceTestCase extends TestCase {
	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected function input( string $action, array $overrides = array() ): array {
		$type = str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme';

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
			array( '_type' => $type )
		);
	}

	protected function service(
		OperationPluginRepository $plugins,
		OperationThemeRepository $themes,
		OperationCoordinator $coordinator,
		?OperationUpdaterLock $updater_lock = null,
		?RepositorySourceGuardDatabase $source_database = null
	): PackageOperationService {
		$updater_lock ??= new OperationUpdaterLock();
		if ( null === $source_database ) {
			$source_database = new RepositorySourceGuardDatabase();
			foreach ( array(
				1 => $plugins->package,
				2 => $themes->package,
			) as $type => $package ) {
				try {
					$package->get_repository();
				} catch ( \TypeError ) {
					continue; // Installed-only fixtures do not yet represent a managed relationship.
				}
				if ( null !== $package->get_provider_code() && null !== $package->get_provider_repository_id() ) {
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

		$attempt_connection = $this->createStub( SqlReadConnection::class );
		$attempt_connection->method( 'prepare' )->willReturn( 'fixture read' );
		$attempt_connection->method( 'get_results' )->willReturn( array() );
		$attempts = new DeploymentAttemptRepository( $attempt_connection, 'fixture_attempts', database_lifecycle: $this->createStub( Database::class ) );

		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, new OperationRemovalGateway(), $attempts, $updater_lock ),
			$updater_lock,
			new RepositorySourceGuard( $source_database, $this->createStub( Database::class ) )
		);
	}

	protected function dashboard( OperationCoordinator $coordinator, ?Plugin $plugin = null, ?ProviderRegistry $providers = null, ?Theme $theme = null ): Dashboard {
		$plugins   = new OperationPluginRepository( $plugin ?? $this->plugin() );
		$themes    = new OperationThemeRepository( $theme ?? new OperationTheme( 'example' ) );
		$secrets   = new SecretsFile( null, array() );
		$registry  = new ProviderRegistry( array() );
		$presenter = new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() );

		return new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			$presenter,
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
		$query = parse_url( $redirect, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- No WordPress runtime is available in this unit test.
		self::assertIsString( $query );
		parse_str( $query, $parameters );

		/** @var array<string, string> $parameters */
		return $parameters;
	}

	protected function plugin( string $file = 'example/example.php', string $repository_id = 'R_example' ): Plugin {
		$plugin     = Plugin::from_wp_array(
			$file,
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$repository = new ManagedRepository( 'gh', 'owner/example', $repository_id, 'main' );
		$plugin->set_repository( $repository );
		$plugin->set_adoption_token( 'gh:' . $repository_id . ':11111111-1111-4111-8111-111111111111' );

		return $plugin;
	}
}
