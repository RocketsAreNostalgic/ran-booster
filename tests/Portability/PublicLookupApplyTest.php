<?php

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\PackageOperationService;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use ReflectionClass;

require_once __DIR__ . '/../Support/PackageOperationGlobalWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageOperationWordPressFunctions.php';

/** Apply of one reviewed public lookup decision, apart from any package row. */
final class PublicLookupApplyTest extends TestCase {

	private string $path;

	private SecretsFile $secrets;

	private PublicRepositoryLookupProfileStore $lookups;

	/** @var \ArrayObject<string, string> Saved lookup profiles by provider. */
	private \ArrayObject $profiles;

	/** @var \ArrayObject<int, string> Bumps and saves, in order. */
	private \ArrayObject $writes;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->path     = sys_get_temp_dir() . '/ran-booster-lookup-' . bin2hex( random_bytes( 8 ) ) . '.php';
		$this->secrets  = SecretsFileTestFactory::create( $this->path, array(), ShippedSecretPolicyCatalog::create() );
		$this->profiles = new \ArrayObject();
		$this->writes   = new \ArrayObject();
		$this->lookups  = new class( $this->profiles, $this->writes ) extends PublicRepositoryLookupProfileStore {
			/**
			 * @param \ArrayObject<string, string> $profiles
			 * @param \ArrayObject<int, string>    $writes
			 */
			public function __construct( private \ArrayObject $profiles, private \ArrayObject $writes ) {
			}

			public function set( string $provider, ?string $profile_id ): void {
				$this->writes[] = 'set:' . $provider . '=' . $profile_id;
				parent::set( $provider, $profile_id );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The in-memory fixture has no cache to bypass.
			protected function read_option( bool $fresh = false ): mixed {
				return $this->profiles->getArrayCopy();
			}

			/** @param array<string, string> $replacement */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- The in-memory fixture has no concurrent writer to compare against.
			protected function write_option( mixed $expected, array $replacement ): bool {
				$this->profiles->exchangeArray( $replacement );
				return true;
			}
		};
		$this->secrets->save_credential(
			'gh',
			'saved-profile',
			array(
				'label'         => 'Saved',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'saved-secret'
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		foreach ( array( $this->path, $this->path . '.lock' ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup removes only its unique temporary sidecar.
				unlink( $file );
			}
		}
	}

	public function test_import_sets_the_lookup_after_invalidating_public_checks_and_is_idempotent(): void {
		$service   = $this->service();
		$blueprint = $this->blueprint();

		$result = $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' );
		$id     = $this->lookups->get( 'gh' );

		self::assertSame( 'lookup_set', $result['status'] );
		self::assertIsString( $id );
		self::assertSame( 'Lookup token', $this->secrets->credential_profiles( 'gh' )[ $id ]['label'] ?? null );
		self::assertSame( array( 'bump:gh', 'set:gh=' . $id ), $this->writes->getArrayCopy() );
		self::assertSame( 'unchanged', $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, $id )['status'] );
		self::assertCount( 2, $this->writes->getArrayCopy() );
	}

	public function test_saved_credential_replaces_and_unchanged_or_leave_writes_nothing(): void {
		$this->profiles->exchangeArray( array( 'gh' => 'old-profile' ) );
		$service = $this->service();

		self::assertSame( 'unchanged', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::LEAVE, null, 'old-profile' )['status'] );
		self::assertSame( 'failed', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'missing-profile', 'old-profile' )['status'] );
		self::assertSame( array(), $this->writes->getArrayCopy() );
		self::assertSame( 'lookup_replaced', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', 'old-profile' )['status'] );
		self::assertSame( array( 'bump:gh', 'set:gh=saved-profile' ), $this->writes->getArrayCopy() );
		self::assertSame( 'unchanged', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', 'saved-profile' )['status'] );
		self::assertCount( 2, $this->writes->getArrayCopy() );
	}

	public function test_a_lookup_changed_since_review_is_refused_before_any_write(): void {
		foreach ( array(
			array( array(), 'old-profile' ),
			array( array( 'gh' => 'old-profile' ), '' ),
			array( array( 'gh' => 'new-profile' ), 'old-profile' ),
		) as list( $profiles, $expected ) ) {
			$this->profiles->exchangeArray( $profiles );
			$result = $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, $expected );
			self::assertSame( 'changed', $result['status'] );
			self::assertSame( 'Public repository lookup changed on this site. Review the Blueprint again.', $result['message'] );
		}
		self::assertSame( array(), $this->writes->getArrayCopy() );
		self::assertSame( array(), array_diff( array_keys( $this->secrets->credential_profiles( 'gh' ) ), array( 'saved-profile' ) ) );
	}

	public function test_a_provider_without_default_lookup_is_unavailable_and_a_role_less_credential_is_invalid(): void {
		foreach ( array( $this->service( false ), $this->service( null ) ) as $service ) {
			self::assertSame( 'provider_unavailable', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		}
		self::assertSame( array(), $this->writes->getArrayCopy() );

		$package = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', '123', 'owner/repository', 'main', null );
		$plain   = new PackageBlueprint(
			array( $package ),
			array(
				new BlueprintCredential(
					'gh',
					'Package token',
					'classic',
					array(),
					'package-secret',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'example/example.php',
						),
					)
				),
			)
		);
		$this->expectException( InvalidArgumentException::class );
		$this->service()->apply_public_lookup( $plain, 0, BlueprintCredentialAction::IMPORT, null, '' );
	}

	private function blueprint(): PackageBlueprint {
		return PackageBlueprint::from_json(
			( new PackageBlueprint(
				array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', '123', 'owner/repository', 'main', null ) ),
				array( new BlueprintCredential( 'gh', 'Lookup token', 'classic', array( 'owner' => '' ), 'ghp_' . str_repeat( 'a', 36 ), array(), true ) )
			) )->canonical_json()
		);
	}

	/** @param bool|null $supports_default Null registers no provider. */
	private function service( ?bool $supports_default = true ): PortabilityApplicationService {
		$evidence = new class( $this->writes ) extends RepositoryBranchCheckEvidenceStore {
			/** @param \ArrayObject<int, string> $writes */
			public function __construct( private \ArrayObject $writes ) {
				parent::__construct();
			}

			public function bump_provider_generation( string $provider ): void {
				$this->writes[] = 'bump:' . $provider;
			}
		};
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$registry = new ProviderRegistry( null === $supports_default ? array() : array( self::provider( $supports_default ) ), new ProviderSecretPolicyCatalog() );

		return new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $this->secrets ),
			( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
			$this->secrets,
			providers: $registry,
			public_lookup_profiles: $this->lookups,
			branch_check_evidence: $evidence
		);
	}

	private static function provider( bool $supports_default ): RepositoryProvider&CredentialedPublicRepositoryBrowser {
		return new class( $supports_default ) implements RepositoryProvider, CredentialedPublicRepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private bool $supports_default ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( $this->supports_default );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture keeps the production browse contract; its inputs do not affect this result.
			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				return new RepositoryBrowseResult( array() );
			}
		};
	}
}
