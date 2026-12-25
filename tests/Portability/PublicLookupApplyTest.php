<?php

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;

require_once __DIR__ . '/../Support/InMemoryPublicRepositoryLookupProfileStore.php';

/** Apply of one reviewed public lookup decision, apart from any package row. */
final class PublicLookupApplyTest extends TestCase {

	private string $path;

	private SecretsFile $secrets;

	private InMemoryPublicRepositoryLookupProfileStore $lookups;

	/** @var list<string> Each bump records the saved profile it saw, so a bump before the save shows. */
	private array $bumps = array();

	/** Bumps still to fail after they are recorded. */
	private int $failing_bumps = 0;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->path    = sys_get_temp_dir() . '/ran-booster-lookup-' . bin2hex( random_bytes( 8 ) ) . '.php';
		$this->secrets = SecretsFileTestFactory::create( $this->path, array(), ShippedSecretPolicyCatalog::create() );
		$this->lookups = new InMemoryPublicRepositoryLookupProfileStore();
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

	public function test_import_sets_the_lookup_then_invalidates_public_checks_and_is_idempotent(): void {
		$service   = $this->service();
		$blueprint = $this->blueprint();

		$result = $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, '' );
		$id     = $this->lookups->get( 'gh' );

		self::assertSame( 'lookup_set', $result['status'] );
		self::assertIsString( $id );
		self::assertSame( 'Lookup token', $this->secrets->credential_profiles( 'gh' )[ $id ]['label'] ?? null );
		self::assertSame( array( 'gh=' . $id ), $this->bumps );
		self::assertSame( 'unchanged', $service->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::IMPORT, null, $id )['status'] );
		self::assertSame( array( 'gh=' . $id, 'gh=' . $id ), $this->bumps );
	}

	public function test_saved_credential_replaces_and_unchanged_or_leave_only_invalidates_again(): void {
		$this->lookups->profiles = array( 'gh' => 'old-profile' );
		$service                 = $this->service();

		self::assertSame( 'unchanged', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::LEAVE, null, 'old-profile' )['status'] );
		self::assertSame( 'failed', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'missing-profile', 'old-profile' )['status'] );
		self::assertSame( array( 'gh=old-profile' ), $this->bumps );
		self::assertSame( 'lookup_replaced', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', 'old-profile' )['status'] );
		self::assertSame( array( 'gh=old-profile', 'gh=saved-profile' ), $this->bumps );
		self::assertSame( array( 'gh' => 'saved-profile' ), $this->lookups->profiles );
		self::assertSame( 'unchanged', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', 'saved-profile' )['status'] );
		self::assertCount( 3, $this->bumps );
	}

	public function test_saved_choices_follow_current_provider_policy(): void {
		// A record the current GitHub policy no longer accepts stays listed but cannot become the lookup.
		$permissive = new ProviderSecretPolicyCatalog();
		$permissive->register( ProviderCode::parse( 'gh' ), self::any_kind_policy(), ShippedSecretPolicyCatalog::create()->webhook_policy( 'gh' ) );
		SecretsFileTestFactory::create( $this->path, array(), $permissive )->save_credential(
			'gh',
			'wrong-kind',
			array(
				'label'         => 'Retained',
				'kind'          => 'app',
				'configuration' => array(),
			),
			'retained-secret'
		);
		$service = $this->service();

		self::assertTrue( $this->secrets->credential_profiles( 'gh' )['wrong-kind']['configured'] );
		self::assertFalse( $service->accepts_lookup_profile( 'gh', 'wrong-kind' ) );
		self::assertSame( 'failed', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'wrong-kind', '' )['status'] );
		self::assertSame( array(), $this->lookups->profiles );

		$this->secrets = SecretsFileTestFactory::create( $this->path, array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'b', 36 ) ), ShippedSecretPolicyCatalog::create() );
		self::assertSame( 'lookup_set', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, SecretsFile::CONSTANT_PROFILE, '' )['status'] );
		self::assertSame( array( 'gh' => SecretsFile::CONSTANT_PROFILE ), $this->lookups->profiles );
	}

	public function test_a_lookup_changed_since_review_is_refused_before_any_write(): void {
		foreach ( array(
			array( array(), 'old-profile' ),
			array( array( 'gh' => 'old-profile' ), '' ),
			array( array( 'gh' => 'new-profile' ), 'old-profile' ),
		) as list( $profiles, $expected ) ) {
			$this->lookups->profiles = $profiles;
			$sidecar                 = hash_file( 'sha256', $this->path );
			$result                  = $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, $expected );
			self::assertSame( $sidecar, hash_file( 'sha256', $this->path ) );
			self::assertSame( 'changed', $result['status'] );
			self::assertSame( 'Public repository lookup changed on this site. Review the Blueprint again.', $result['message'] );
			self::assertSame( $profiles, $this->lookups->profiles );
		}
		self::assertSame( array(), $this->bumps );
		self::assertSame( array(), array_diff( array_keys( $this->secrets->credential_profiles( 'gh' ) ), array( 'saved-profile' ) ) );

		// Neither the check nor the write trusts a stale cached read.
		$this->lookups->profiles   = array( 'gh' => 'new-profile' );
		$this->lookups->stale_read = array( 'gh' => 'old-profile' );
		self::assertSame( 'changed', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', 'old-profile' )['status'] );
	}

	public function test_a_change_during_the_write_is_refused_without_a_trace_and_retried_for_another_provider(): void {
		$lookups = $this->lookups;
		$race    = static function () use ( $lookups ): void {
			$lookups->profiles['gh'] = SecretsFile::CONSTANT_PROFILE;
		};

		// Saved choice: unset becomes the constant, and A becomes the constant, mid-write.
		foreach ( array( array(), array( 'gh' => 'old-profile' ) ) as $profiles ) {
			$lookups->profiles     = $profiles;
			$lookups->before_write = $race;
			self::assertSame( 'changed', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', $profiles['gh'] ?? '' )['status'] );
			self::assertSame( array( 'gh' => SecretsFile::CONSTANT_PROFILE ), $lookups->profiles );
		}

		// Import: the concurrent lookup stands, nothing is invalidated, and the imported credential is kept rather than
		// deleted from under a concurrent lookup save or package adoption that may already use it.
		$lookups->profiles     = array();
		$lookups->before_write = $race;
		self::assertSame( 'changed', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		self::assertSame( array( 'gh' => SecretsFile::CONSTANT_PROFILE ), $lookups->profiles );
		self::assertSame( array(), $this->bumps );
		$kept = array_values( array_diff( array_keys( $this->secrets->credential_profiles( 'gh' ) ), array( 'saved-profile' ) ) );
		self::assertCount( 1, $kept );

		// A later Apply reuses the kept credential.
		$lookups->profiles = array();
		self::assertSame( 'lookup_set', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		self::assertSame( array( 'gh' => $kept[0] ), $lookups->profiles );
		self::assertSame( array( 'gh=' . $kept[0] ), $this->bumps );

		$lookups->profiles     = array( 'gh' => SecretsFile::CONSTANT_PROFILE );
		$lookups->before_write = static function () use ( $lookups ): void {
			$lookups->profiles['bb'] = 'other-profile';
		};
		self::assertSame( 'lookup_replaced', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', SecretsFile::CONSTANT_PROFILE )['status'] );
		self::assertSame(
			array(
				'bb' => 'other-profile',
				'gh' => 'saved-profile',
			),
			$lookups->profiles
		);
	}

	public function test_a_committed_save_stands_when_invalidation_fails_and_a_retry_invalidates_again(): void {
		$this->failing_bumps = 1;
		$result              = $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', '' );

		self::assertSame( 'lookup_set', $result['status'] );
		self::assertSame( array( 'gh' => 'saved-profile' ), $this->lookups->profiles );
		self::assertSame( array( 'gh=saved-profile' ), $this->bumps );
		self::assertSame( 'unchanged', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::TARGET, 'saved-profile', 'saved-profile' )['status'] );
		self::assertSame( array( 'gh=saved-profile', 'gh=saved-profile' ), $this->bumps );
	}

	public function test_an_unchanged_retry_whose_lookup_changes_meanwhile_is_refused_without_invalidation(): void {
		self::assertSame( 'lookup_set', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		$imported    = (string) $this->lookups->get( 'gh' );
		$this->bumps = array();

		// Another request replaces the lookup while the retry imports the credential it already uses.
		$lookups                   = $this->lookups;
		$lookups->after_fresh_read = static function () use ( $lookups ): void {
			$lookups->profiles['gh'] = 'saved-profile';
		};
		self::assertSame( 'changed', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, $imported )['status'] );
		self::assertSame( array( 'gh' => 'saved-profile' ), $lookups->profiles );
		self::assertSame( array(), $this->bumps );

		$lookups->profiles = array( 'gh' => $imported );
		self::assertSame( 'unchanged', $this->service()->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, $imported )['status'] );
		self::assertSame( array( 'gh=' . $imported ), $this->bumps );
	}

	public function test_a_provider_without_default_lookup_is_unavailable_and_a_role_less_credential_is_invalid(): void {
		foreach ( array( $this->service( false ), $this->service( null ) ) as $service ) {
			self::assertSame( 'provider_unavailable', $service->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
		}
		self::assertSame( array(), $this->bumps );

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
		$evidence = new class(
			function ( string $provider ): void {
				$this->bumps[] = $provider . '=' . ( $this->lookups->profiles[ $provider ] ?? '' );
				if ( 0 < $this->failing_bumps-- ) {
					throw new \RuntimeException( 'Fixture evidence store unavailable.' );
				}
			}
		) extends RepositoryBranchCheckEvidenceStore {
			public function __construct( private \Closure $record ) {
				parent::__construct();
			}

			public function bump_provider_generation( string $provider ): void {
				( $this->record )( $provider );
			}
		};
		$database = new Database();
		$plugins  = new PluginRepository( $database );
		$themes   = new ThemeRepository( $database );
		$attempts = new DeploymentAttemptRepository( null, 'wp_ran_booster_deployment_attempts', database_lifecycle: $database );
		$lock     = new WordPressUpdaterLock();
		$registry = new ProviderRegistry( null === $supports_default ? array() : array( self::provider( $supports_default ) ), new ProviderSecretPolicyCatalog() );

		return new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $this->secrets ),
			new PackageOperationService(
				$plugins,
				$themes,
				new DeploymentCoordinator( $attempts, $plugins, $themes, $registry, new WordPressWorkerWakeup( $attempts ), sys_get_temp_dir() . '/ran-booster-lookup-maintenance', $lock ),
				new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), $attempts, $lock ),
				$lock
			),
			$this->secrets,
			providers: $registry,
			public_lookup_profiles: $this->lookups,
			branch_check_evidence: $evidence
		);
	}

	private static function any_kind_policy(): ProviderCredentialPolicy {
		return new class() implements ProviderCredentialPolicy {
			public function get_provider(): ProviderCode {
				return ProviderCode::parse( 'gh' );
			}

			/** @return array{label:string,kind:string,configuration:array<string,mixed>,secret:string} */
			public function normalize_credential( array $metadata, mixed $secret ): array {
				return array(
					'label'         => (string) $metadata['label'],
					'kind'          => (string) $metadata['kind'],
					'configuration' => array(),
					'secret'        => (string) $secret,
				);
			}

			public function get_constant_names(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture keeps the production contract; it has no constant credential.
			public function credential_from_constants( array $constants ): ?array {
				return null;
			}

			public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
				unset( $metadata, $secret );
			}
		};
	}

	private static function provider( bool $supports_default ): RepositoryProvider&RepositoryBrowser {
		return new class( $supports_default ) implements RepositoryProvider, RepositoryBrowser {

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
