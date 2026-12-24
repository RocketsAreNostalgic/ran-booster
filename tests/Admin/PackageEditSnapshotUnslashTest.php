<?php
/**
 * Verifies browser-submitted expected_* snapshot fields are unslashed exactly once at the HTTP/admin boundary.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\{ManagedPackageWebhookAuthorityResolver, PackageAdminController, PackagePagePresenter, ProviderSettingsPresenter};
use RAN\{AdoptionIdentity, Booster, Dashboard, Dispatcher, ManagedRepository, Package, PackageOperation, PackageOperationService, PackageRepositoryRequestResolver, PackageSource, Plugin, Theme};
use RAN\Deployment\{DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\{PreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider};
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, Database, PackageMutationResult, PackageStorageOperation, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeNotFound, ThemeRepository};
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\WordPressUpdaterLock;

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
		$package              = $this->stored_package( $type, $repository_id, $branch, $initial_policy );
		$harness              = $this->harness( $package );
		$raw_form             = $this->edit_form_input( $type, $package, $target_policy, array( 'action' => 'edit-' . $type ) );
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
			'changed stored branch'        => array( 'branch', array( 'expected_branch' => "release/'stale'\"v0" ) ),
			'changed stored repository id' => array( 'provider_repository_id', array( 'expected_provider_repository_id' => "opaque\\other'99\"" ) ),
			'changed source revision'      => array( 'source_revision', array( 'expected_source_revision' => '99' ) ),
		);
	}

	/** @param array<string, string> $stale_overrides */
	#[DataProvider( 'genuine_conflict_cases' )]
	public function test_slashed_post_edit_still_returns_conflict_on_genuine_snapshot_mismatch(
		string $label,
		array $stale_overrides
	): void {
		$package              = $this->stored_package( 'plugin', "opaque\\id'42\"<1>", "release/'quoted'\"v1", DeploymentPolicy::DISABLED );
		$harness              = $this->harness( $package );
		$raw_form             = $this->edit_form_input( 'plugin', $package, DeploymentPolicy::MANUAL, array( 'action' => 'edit-plugin' ) + $stale_overrides );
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
		$harness       = $this->harness( $package );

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

	/** @return array<string, array{string}> */
	public static function programmatic_repository_ids(): array {
		return array(
			'single backslash and quote' => array( "opaque\\id'42" ),
			'double backslash and tags'  => array( "opaque\\\\id'42\"<1>" ),
		);
	}

	#[DataProvider( 'programmatic_repository_ids' )]
	public function test_programmatic_unslashed_edit_does_not_double_unslash_literal_backslashes( string $repository_id ): void {
		$branch          = "release/'quoted'\"v1";
		$package         = $this->stored_package( 'plugin', $repository_id, $branch, DeploymentPolicy::DISABLED );
		$harness         = $this->harness( $package );
		$unslashed_input = $this->edit_form_input( 'plugin', $package, DeploymentPolicy::MANUAL, array( 'provider_repository_identity_source' => 'resolved' ) );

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

	/**
	 * Models WordPress wp_magic_quotes() slashing applied to $_POST values.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private static function wp_magic_quotes_slash( array $input ): array {
		return array_map( static fn ( mixed $value ): mixed => is_string( $value ) ? addslashes( $value ) : $value, $input );
	}

	/**
	 * @param 'plugin'|'theme'      $type
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function edit_form_input(
		string $type,
		Package $package,
		DeploymentPolicy $target_policy,
		array $overrides = array()
	): array {
		return array_merge(
			array(
				'plugin' === $type ? 'file' : 'stylesheet' => (string) $package->get_identifier(),
				'provider'                                 => 'gh',
				'repository'                               => 'owner/example',
				'provider_repository_id'                   => (string) $package->get_provider_repository_id(),
				'provider_repository_identity_source'      => 'stored',
				'branch'                                   => (string) $package->get_branch(),
				'subdirectory'                             => '',
				'credential_id'                            => '',
				'private'                                  => '0',
				'deployment_policy'                        => $target_policy->value,
			),
			PackagePagePresenter::expected_package_fields( $package ),
			$overrides
		);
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

	private function stored_plugin( string $repository_id, string $branch, DeploymentPolicy $policy ): Plugin {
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

	private function stored_theme( string $repository_id, string $branch, DeploymentPolicy $policy ): Theme {
		$package = new class( 'example' ) extends Theme {
			public function __construct( string $stylesheet = '' ) {
				$this->stylesheet = $stylesheet;
				$this->name       = 'Example Theme';
				$this->version    = '1.0.0';
			}
		};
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
	 * @param array<string, mixed> $input
	 */
	private static function apply_package_edit( Plugin|Theme $package, array $input ): PackageMutationResult {
		if ( $input['repository'] instanceof ManagedRepository ) {
			$package->set_repository( $input['repository'] );
		}
		if ( is_string( $input['deployment_policy'] ?? null ) ) {
			$package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		}
		$package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
		$package->set_source( $package->get_source(), $package->get_source_revision() + 1 );

		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	/**
	 * @return array{
	 *     dispatcher: Dispatcher,
	 *     dashboard: Dashboard,
	 *     coordinator: SnapshotUnslashCoordinator,
	 *     edit_calls: \Closure(): int
	 * }
	 */
	private function harness( Package $package ): array {
		$plugin = $package instanceof Plugin ? $package : $this->stored_plugin( 'R_other', 'main', DeploymentPolicy::MANUAL );
		$theme  = $package instanceof Theme ? $package : $this->stored_theme( 'R_other', 'main', DeploymentPolicy::MANUAL );

		$edit_calls = 0;
		$apply_edit = static function ( Plugin|Theme $target, array $input ) use ( &$edit_calls ): PackageMutationResult {
			++$edit_calls;

			return self::apply_package_edit( $target, $input );
		};

		$plugins = new class( $plugin, $apply_edit ) extends PluginRepository {
			/** @param \Closure(Plugin|Theme, array<string, mixed>): PackageMutationResult $apply_edit */
			public function __construct( private Plugin $package, private \Closure $apply_edit ) {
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

				return ( $this->apply_edit )( $this->package, $input );
			}
		};

		$themes = new class( $theme, $apply_edit ) extends ThemeRepository {
			/** @param \Closure(Plugin|Theme, array<string, mixed>): PackageMutationResult $apply_edit */
			public function __construct( private Theme $package, private \Closure $apply_edit ) {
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

				return ( $this->apply_edit )( $this->package, $input );
			}
		};

		$coordinator = new SnapshotUnslashCoordinator();
		$lock        = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'snapshot-unslash-lock' );
		$lock->method( 'release' )->willReturnCallback( static fn ( string $token ): bool => 'snapshot-unslash-lock' === $token );

		$repository_id = (string) $package->get_provider_repository_id();
		$branch        = (string) $package->get_branch();
		$provider      = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$request->locator,
				'example',
				$repository_id,
				false,
				$branch,
				$request->credential_id
			)
		);
		$archive = $this->createStub( PreparedArchive::class );
		$archive->method( 'get_url' )->willReturn( 'https://example.test/archive.zip' );
		$archive->method( 'get_resolved_ref' )->willReturn( 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678' );
		$provider->method( 'prepare_archive' )->willReturn( $archive );
		$providers = new ProviderRegistry( array( $provider ) );

		$removals   = new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock );
		$service    = new PackageOperationService( $plugins, $themes, $coordinator, $removals, $lock, new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ) );
		$controller = new PackageAdminController( operations: $service, repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers );
		$secrets    = new SecretsFile( '/path/that/does/not/exist.php', array() );
		$dashboard  = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ),
			package_operations: $service
		);

		$dispatcher = new class(
			$dashboard,
			$providers,
			$secrets,
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			$controller,
			$lock
		) extends Dispatcher {
			protected function redirect_to( string $url ): never {
				throw new SnapshotUnslashRedirect( $url );
			}
		};

		return array(
			'dispatcher'  => $dispatcher,
			'dashboard'   => $dashboard,
			'coordinator' => $coordinator,
			'edit_calls'  => static function () use ( &$edit_calls ): int {
				return $edit_calls;
			},
		);
	}

	private function dispatch_capturing_redirect( Dispatcher $dispatcher ): ?string {
		try {
			$dispatcher->dispatch_post_requests();
		} catch ( SnapshotUnslashRedirect $redirect ) {
			return $redirect->url;
		}

		return null;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect sentinel belongs to this test.
final class SnapshotUnslashRedirect extends \RuntimeException {
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirected.' );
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
