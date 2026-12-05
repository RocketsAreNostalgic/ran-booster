<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/ProviderCredentialDispatcherWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageOperationWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageOperationGlobalWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderProfileAdminControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\AdoptionIdentity;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Dispatcher;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Theme;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * Verifies browser-submitted expected_* snapshot fields are unslashed exactly once at the HTTP/admin boundary (#1502).
 */
final class PackageEditSnapshotUnslashTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST                                     = array();
		$_GET                                      = array();
		$_SERVER['REQUEST_METHOD']                 = 'POST';
		$GLOBALS['ran_booster_test_status_header'] = null;
		$GLOBALS['ran_booster_test_capabilities']  = array();
		$GLOBALS['ran_booster_test_nonce_valid']   = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_test_status_header'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	/** @return array<string, array{'plugin'|'theme', string, string, DeploymentPolicy, DeploymentPolicy}> */
	public static function slashed_edit_cases(): array {
		return array(
			'plugin backslash and single quote id, single quote branch (live resolve)' => array(
				'plugin',
				"opaque\\id'42",
				"release/it's-ready",
				DeploymentPolicy::DISABLED,
				DeploymentPolicy::MANUAL,
			),
			'plugin double backslash and double quote id, double quote branch (disabled unchanged)' => array(
				'plugin',
				'opaque\\\\id"42',
				'release/"quoted"',
				DeploymentPolicy::MANUAL,
				DeploymentPolicy::DISABLED,
			),
			'plugin all special chars and angle brackets id, mixed quotes branch (live resolve)' => array(
				'plugin',
				"opaque\\id'42\"<1>",
				"release/'quoted'\"v1",
				DeploymentPolicy::DISABLED,
				DeploymentPolicy::MANUAL,
			),
			'theme all special chars id, mixed quotes branch (live resolve)' => array(
				'theme',
				"opaque\\id'42\"<1>",
				"release/'quoted'\"v1",
				DeploymentPolicy::DISABLED,
				DeploymentPolicy::MANUAL,
			),
		);
	}

	/** @param 'plugin'|'theme' $type */
	#[DataProvider( 'slashed_edit_cases' )]
	public function test_slashed_post_edit_succeeds_without_false_conflict_or_double_unslash(
		string $type,
		string $repository_id,
		string $branch,
		DeploymentPolicy $initial_policy,
		DeploymentPolicy $target_policy
	): void {
		$package = $this->stored_package( $type, $repository_id, $branch, $initial_policy );
		$harness = $this->harness( $type, $package );

		$raw_form = array_merge(
			array(
				'action'                                   => 'edit-' . $type,
				'plugin' === $type ? 'file' : 'stylesheet' => (string) $package->get_identifier(),
				'provider'                                 => 'gh',
				'repository'                               => 'owner/example',
				'provider_repository_id'                   => $repository_id,
				'provider_repository_identity_source'      => 'stored',
				'branch'                                   => $branch,
				'subdirectory'                             => '',
				'credential_id'                            => '',
				'private'                                  => '0',
				'deployment_policy'                        => $target_policy->value,
			),
			PackagePagePresenter::expected_package_fields( $package )
		);

		$_POST['ran_booster'] = self::wp_magic_quotes_slash( $raw_form );

		$redirect = $this->dispatch_capturing_redirect( $harness['dispatcher'] );

		self::assertIsString( $redirect, 'Slashed browser edit must succeed instead of returning 409 conflict.' );
		self::assertNull( $GLOBALS['ran_booster_test_status_header'] );
		self::assertSame( 1, $harness['edit_calls']() );
		self::assertSame( $repository_id, $package->get_provider_repository_id(), 'Provider repository ID must not be double-unslashed or stripped.' );
		self::assertSame( $branch, $package->get_branch(), 'Branch name must remain verbatim.' );
		self::assertSame( $target_policy, $package->get_deployment_policy() );
		self::assertSame( 2, $package->get_source_revision() );
		self::assertSame( array(), $harness['dashboard']->messages );
	}

	/** @return array<string, array{string, array<string, string>}> */
	public static function genuine_conflict_cases(): array {
		return array(
			'changed stored branch'        => array(
				'branch',
				array( 'expected_branch' => "release/'stale'\"v0" ),
			),
			'changed stored repository id' => array(
				'provider_repository_id',
				array( 'expected_provider_repository_id' => "opaque\\other'99\"" ),
			),
			'changed source revision'      => array(
				'source_revision',
				array( 'expected_source_revision' => '99' ),
			),
		);
	}

	/** @param array<string, string> $stale_overrides */
	#[DataProvider( 'genuine_conflict_cases' )]
	public function test_slashed_post_edit_still_returns_conflict_on_genuine_snapshot_mismatch(
		string $label,
		array $stale_overrides
	): void {
		$repository_id = "opaque\\id'42\"<1>";
		$branch        = "release/'quoted'\"v1";
		$package       = $this->stored_package( 'plugin', $repository_id, $branch, DeploymentPolicy::DISABLED );
		$harness       = $this->harness( 'plugin', $package );

		$raw_form = array_merge(
			array(
				'action'                              => 'edit-plugin',
				'file'                                => (string) $package->get_identifier(),
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'provider_repository_id'              => $repository_id,
				'provider_repository_identity_source' => 'stored',
				'branch'                              => $branch,
				'subdirectory'                        => '',
				'credential_id'                       => '',
				'private'                             => '0',
				'deployment_policy'                   => DeploymentPolicy::MANUAL->value,
			),
			PackagePagePresenter::expected_package_fields( $package ),
			$stale_overrides
		);

		$_POST['ran_booster'] = self::wp_magic_quotes_slash( $raw_form );

		$redirect = $this->dispatch_capturing_redirect( $harness['dispatcher'] );

		self::assertNull( $redirect, 'Genuine snapshot mismatch must not redirect: ' . $label );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'], $label );
		self::assertSame( 0, $harness['edit_calls'](), $label );
		self::assertCount( 1, $harness['dashboard']->messages, $label );
		self::assertSame( 'ran_booster_package_edit_conflict', $harness['dashboard']->messages[0]['code'], $label );
	}

	public function test_slashed_post_update_unslashes_expected_snapshot_fields_once(): void {
		$repository_id = "opaque\\id'42\"<1>";
		$branch        = "release/'quoted'\"v1";
		$package       = $this->stored_package( 'plugin', $repository_id, $branch, DeploymentPolicy::MANUAL );
		$harness       = $this->harness( 'plugin', $package );

		$raw_form = array_merge(
			array(
				'action'     => 'update-plugin',
				'file'       => (string) $package->get_identifier(),
				'repository' => 'owner/example',
			),
			PackagePagePresenter::expected_package_fields( $package )
		);

		$_POST['ran_booster'] = self::wp_magic_quotes_slash( $raw_form );

		$redirect = $this->dispatch_capturing_redirect( $harness['dispatcher'] );

		self::assertIsString( $redirect );
		self::assertInstanceOf( PackageOperation::class, $harness['coordinator']->last_command );
		self::assertSame( $repository_id, $harness['coordinator']->last_command->expected_package['provider_repository_id'] ?? null );
		self::assertSame( $branch, $harness['coordinator']->last_command->expected_package['branch'] ?? null );
		self::assertTrue( $harness['coordinator']->last_command->has_expected_package() );
	}

	public function test_programmatic_unslashed_edit_does_not_double_unslash_literal_backslashes(): void {
		foreach ( array( "opaque\\id'42", "opaque\\\\id'42\"<1>" ) as $repository_id ) {
			$branch  = "release/'quoted'\"v1";
			$package = $this->stored_package( 'plugin', $repository_id, $branch, DeploymentPolicy::DISABLED );
			$harness = $this->harness( 'plugin', $package );

			$unslashed_input = array_merge(
				array(
					'file'                                => (string) $package->get_identifier(),
					'provider'                            => 'gh',
					'repository'                          => 'owner/example',
					'provider_repository_id'              => $repository_id,
					'provider_repository_identity_source' => 'resolved',
					'branch'                              => $branch,
					'subdirectory'                        => '',
					'credential_id'                       => '',
					'private'                             => '0',
					'deployment_policy'                   => DeploymentPolicy::MANUAL->value,
				),
				PackagePagePresenter::expected_package_fields( $package )
			);

			$operation = PackageOperation::from_input( 'edit-plugin', $unslashed_input );
			self::assertSame( $repository_id, $operation->provider_repository_id, $repository_id );
			self::assertSame( $repository_id, $operation->expected_package['provider_repository_id'] ?? null, $repository_id );
			self::assertSame( $branch, $operation->expected_package['branch'] ?? null, $repository_id );

			$redirect = $harness['dashboard']->post_package_operation( 'edit-plugin', $unslashed_input );
			self::assertIsString( $redirect, $repository_id );
			self::assertSame( 1, $harness['edit_calls'](), $repository_id );
			self::assertSame( $repository_id, $package->get_provider_repository_id(), $repository_id );
			self::assertSame( $branch, $package->get_branch(), $repository_id );
			self::assertSame( DeploymentPolicy::MANUAL, $package->get_deployment_policy(), $repository_id );
		}
	}

	/**
	 * Models WordPress wp_magic_quotes() slashing applied to $_POST values.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private static function wp_magic_quotes_slash( array $input ): array {
		$slashed = array();
		foreach ( $input as $key => $value ) {
			$slashed[ $key ] = is_string( $value ) ? addslashes( $value ) : $value;
		}

		return $slashed;
	}

	/** @param 'plugin'|'theme' $type */
	private function stored_package(
		string $type,
		string $repository_id,
		string $branch,
		DeploymentPolicy $policy
	): Package {
		return 'plugin' === $type
			? $this->stored_plugin( $repository_id, $branch, $policy )
			: $this->stored_theme( $repository_id, $branch, $policy );
	}

	private function stored_plugin(
		string $repository_id,
		string $branch,
		DeploymentPolicy $policy
	): Plugin {
		$package = Plugin::from_wp_array(
			'example/example.php',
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
		$this->configure_stored_package( $package, $repository_id, $branch, $policy );

		return $package;
	}

	private function stored_theme(
		string $repository_id,
		string $branch,
		DeploymentPolicy $policy
	): Theme {
		$package = new SnapshotUnslashTheme( 'example' );
		$this->configure_stored_package( $package, $repository_id, $branch, $policy );

		return $package;
	}

	private function configure_stored_package(
		Plugin|Theme $package,
		string $repository_id,
		string $branch,
		DeploymentPolicy $policy
	): void {
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', $repository_id, $branch, false, null ) );
		$package->set_deployment_policy( $policy );
		$package->set_subdirectory( null );
		$package->set_source( PackageSource::BRANCH, 1 );
		$package->set_adoption_token( AdoptionIdentity::create( 'gh', $repository_id ) );
	}

	/**
	 * @param 'plugin'|'theme' $type
	 * @return array{
	 *     dispatcher: SnapshotUnslashDispatcher,
	 *     dashboard: Dashboard,
	 *     coordinator: SnapshotUnslashCoordinator,
	 *     edit_calls: \Closure(): int
	 * }
	 */
	private function harness( string $type, Package $package ): array {
		$plugin = $package instanceof Plugin ? $package : $this->stored_plugin( 'R_other', 'main', DeploymentPolicy::MANUAL );
		$theme  = $package instanceof Theme ? $package : $this->stored_theme( 'R_other', 'main', DeploymentPolicy::MANUAL );

		$plugins     = new SnapshotUnslashPluginRepository( $plugin );
		$themes      = new SnapshotUnslashThemeRepository( $theme );
		$coordinator = new SnapshotUnslashCoordinator();
		$lock        = new SnapshotUnslashUpdaterLock();
		$provider    = new SnapshotUnslashProvider( (string) $package->get_provider_repository_id(), (string) $package->get_branch() );
		$providers   = new ProviderRegistry( array( $provider ) );

		$removals      = new PackageRemovalService(
			$plugins,
			$themes,
			$this->createMock( PackageRemovalGateway::class ),
			null,
			$lock
		);
		$database_stub = $this->createStub( Database::class );
		$service       = new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			$removals,
			$lock,
			new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $database_stub )
		);

		$controller = new PackageAdminController(
			operations: $service,
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		);

		$dashboard = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			package_operations: $service
		);

		$secrets    = ( new \ReflectionClass( SecretsFile::class ) )->newInstanceWithoutConstructor();
		$dispatcher = new SnapshotUnslashDispatcher(
			$dashboard,
			$providers,
			$secrets,
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			$controller,
			$lock
		);

		return array(
			'dispatcher'  => $dispatcher,
			'dashboard'   => $dashboard,
			'coordinator' => $coordinator,
			'edit_calls'  => static fn (): int => 'plugin' === $type ? $plugins->edit_calls : $themes->edit_calls,
		);
	}

	private function dispatch_capturing_redirect( SnapshotUnslashDispatcher $dispatcher ): ?string {
		try {
			$dispatcher->dispatch_post_requests();
		} catch ( SnapshotUnslashRedirect $redirect ) {
			return $redirect->url;
		}

		return null;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused dispatcher spy belongs to this test.
final class SnapshotUnslashDispatcher extends Dispatcher {
	protected function redirect_to( string $url ): never {
		throw new SnapshotUnslashRedirect( $url );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect sentinel belongs to this test.
final class SnapshotUnslashRedirect extends \RuntimeException {
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirected.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused theme double belongs to this test.
final class SnapshotUnslashTheme extends Theme {
	public function __construct( string $stylesheet = '' ) {
		$this->stylesheet = $stylesheet;
		$this->name       = 'Example Theme';
		$this->version    = '1.0.0';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused coordinator double belongs to this test.
final class SnapshotUnslashCoordinator extends DeploymentCoordinator {
	public ?PackageOperation $last_command = null;

	public function __construct() {
	}

	/** @return array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string} */
	public function execute_manual( PackageOperation $command ): array {
		$this->last_command = $command;

		return array(
			'status'         => 'succeeded',
			'correlation_id' => str_repeat( 'a', 32 ),
			'outcome_code'   => DeploymentOutcome::CODE_DEPLOYED,
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused plugin repository double belongs to this test.
final class SnapshotUnslashPluginRepository extends PluginRepository {
	public int $edit_calls = 0;

	public function __construct( public Plugin $package ) {
	}

	public function booster_plugin_from_file( $file ): Plugin {
		if ( $file !== $this->package->get_identifier() ) {
			throw new PluginNotFound( (string) $file );
		}

		return $this->package;
	}

	/** @param array<string, mixed> $input */
	public function edit_plugin( $file, $input ): PackageMutationResult {
		unset( $file );
		++$this->edit_calls;
		if ( $input['repository'] instanceof ManagedRepository ) {
			$this->package->set_repository( $input['repository'] );
		}
		if ( is_string( $input['deployment_policy'] ?? null ) ) {
			$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		}
		$this->package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
		$this->package->set_source( $this->package->get_source(), $this->package->get_source_revision() + 1 );

		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused theme repository double belongs to this test.
final class SnapshotUnslashThemeRepository extends ThemeRepository {
	public int $edit_calls = 0;

	public function __construct( public Theme $package ) {
	}

	public function booster_theme_from_stylesheet( $stylesheet ): Theme {
		if ( $stylesheet !== $this->package->get_identifier() ) {
			throw new ThemeNotFound( (string) $stylesheet );
		}

		return $this->package;
	}

	/** @param array<string, mixed> $input */
	public function edit_theme( $stylesheet, $input ): PackageMutationResult {
		unset( $stylesheet );
		++$this->edit_calls;
		if ( $input['repository'] instanceof ManagedRepository ) {
			$this->package->set_repository( $input['repository'] );
		}
		if ( is_string( $input['deployment_policy'] ?? null ) ) {
			$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		}
		$this->package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
		$this->package->set_source( $this->package->get_source(), $this->package->get_source_revision() + 1 );

		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused lock double belongs to this test.
final class SnapshotUnslashUpdaterLock extends WordPressUpdaterLock {
	public function __construct() {
	}

	public function try_acquire_without_reclaim( ?string $operation = null ): string {
		unset( $operation );

		return 'snapshot-unslash-lock';
	}

	public function release( string $token ): bool {
		return 'snapshot-unslash-lock' === $token;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider double belongs to this test.
final class SnapshotUnslashProvider implements RepositoryProvider {
	public function __construct(
		private string $provider_repository_id,
		private string $default_branch
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://github.com/',
			'Owner'
		);
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );

				return array();
			}
		};
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return new RepositoryDescriptor(
			ProviderCode::parse( 'gh' ),
			$request->locator,
			'example',
			$this->provider_repository_id,
			false,
			$this->default_branch,
			$request->credential_id
		);
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );

		return new class() implements PreparedArchive {
			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				return 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
			}
		};
	}
}
