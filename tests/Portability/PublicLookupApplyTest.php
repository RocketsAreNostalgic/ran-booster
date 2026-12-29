<?php
/**
 * Unit tests for applying reviewed public repository lookup decisions independently of package rows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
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
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once __DIR__ . '/../Support/InMemoryPublicRepositoryLookupProfileStore.php';

/** Apply of one reviewed public lookup decision, apart from any package row. */
final class PublicLookupApplyTest extends TestCase {

	private string $path = '';

	private SecretsFile $secrets;

	private InMemoryPublicRepositoryLookupProfileStore $lookups;

	/** @var list<string> Each bump records the saved profile it saw, so a bump before the save shows. */
	private array $bumps = array();

	/** Bumps still to fail after they are recorded. */
	private int $failing_bumps = 0;

	#[Before]
	protected function set_up(): void {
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

	#[After]
	protected function tear_down(): void {
		if ( '' !== $this->path ) {
			foreach ( array( $this->path, $this->path . '.lock' ) as $file ) {
				if ( is_link( $file ) || is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup removes only its unique temporary sidecar.
					unlink( $file );
				}
			}
		}
	}

	public function test_import_sets_the_lookup_then_invalidates_public_checks_and_is_idempotent(): void {
		$result = $this->apply_lookup( BlueprintCredentialAction::IMPORT );
		$id     = $this->lookups->get( 'gh' );

		self::assertSame( 'lookup_set', $result['status'] );
		self::assertIsString( $id );
		self::assertSame( 'Lookup token', $this->secrets->credential_profiles( 'gh' )[ $id ]['label'] ?? null );
		self::assertSame( array( 'gh=' . $id ), $this->bumps );
		self::assertSame( 'unchanged', $this->apply_lookup( BlueprintCredentialAction::IMPORT, null, $id )['status'] );
		self::assertSame( array( 'gh=' . $id, 'gh=' . $id ), $this->bumps );
	}

	public function test_saved_credential_replaces_and_unchanged_or_leave_only_invalidates_again(): void {
		$this->lookups->profiles = array( 'gh' => 'old-profile' );

		self::assertSame( 'unchanged', $this->apply_lookup( BlueprintCredentialAction::LEAVE, null, 'old-profile' )['status'] );
		self::assertSame( 'failed', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'missing-profile', 'old-profile' )['status'] );
		self::assertSame( array( 'gh=old-profile' ), $this->bumps );
		self::assertSame( 'lookup_replaced', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'saved-profile', 'old-profile' )['status'] );
		self::assertSame( array( 'gh=old-profile', 'gh=saved-profile' ), $this->bumps );
		self::assertSame( array( 'gh' => 'saved-profile' ), $this->lookups->profiles );
		self::assertSame( 'unchanged', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'saved-profile', 'saved-profile' )['status'] );
		self::assertCount( 3, $this->bumps );
	}

	public function test_saved_choices_follow_current_provider_policy(): void {
		// A record the current GitHub policy no longer accepts stays listed but cannot become the lookup.
		$permissive = new ProviderSecretPolicyCatalog();
		$permissive->register( ProviderCode::parse( 'gh' ), $this->any_kind_policy(), ShippedSecretPolicyCatalog::create()->webhook_policy( 'gh' ) );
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

		self::assertTrue( $this->secrets->credential_profiles( 'gh' )['wrong-kind']['configured'] );
		self::assertFalse( $this->service()->accepts_lookup_profile( 'gh', 'wrong-kind' ) );
		self::assertSame( 'failed', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'wrong-kind' )['status'] );
		self::assertSame( array(), $this->lookups->profiles );

		$this->secrets = SecretsFileTestFactory::create( $this->path, array( 'RAN_BOOSTER_GH_TOKEN' => 'ghp_' . str_repeat( 'b', 36 ) ), ShippedSecretPolicyCatalog::create() );
		self::assertSame( 'lookup_set', $this->apply_lookup( BlueprintCredentialAction::TARGET, SecretsFile::CONSTANT_PROFILE )['status'] );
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
			$result                  = $this->apply_lookup( BlueprintCredentialAction::IMPORT, null, $expected );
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
		self::assertSame( 'changed', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'saved-profile', 'old-profile' )['status'] );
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
			self::assertSame( 'changed', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'saved-profile', $profiles['gh'] ?? '' )['status'] );
			self::assertSame( array( 'gh' => SecretsFile::CONSTANT_PROFILE ), $lookups->profiles );
		}

		// Import: the concurrent lookup stands, nothing is invalidated, and the imported credential is kept rather than
		// deleted from under a concurrent lookup save or package adoption that may already use it.
		$lookups->profiles     = array();
		$lookups->before_write = $race;
		self::assertSame( 'changed', $this->apply_lookup( BlueprintCredentialAction::IMPORT )['status'] );
		self::assertSame( array( 'gh' => SecretsFile::CONSTANT_PROFILE ), $lookups->profiles );
		self::assertSame( array(), $this->bumps );
		$kept = array_values( array_diff( array_keys( $this->secrets->credential_profiles( 'gh' ) ), array( 'saved-profile' ) ) );
		self::assertCount( 1, $kept );

		// A later Apply reuses the kept credential.
		$lookups->profiles = array();
		self::assertSame( 'lookup_set', $this->apply_lookup( BlueprintCredentialAction::IMPORT )['status'] );
		self::assertSame( array( 'gh' => $kept[0] ), $lookups->profiles );
		self::assertSame( array( 'gh=' . $kept[0] ), $this->bumps );

		$lookups->profiles     = array( 'gh' => SecretsFile::CONSTANT_PROFILE );
		$lookups->before_write = static function () use ( $lookups ): void {
			$lookups->profiles['bb'] = 'other-profile';
		};
		self::assertSame( 'lookup_replaced', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'saved-profile', SecretsFile::CONSTANT_PROFILE )['status'] );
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
		$result              = $this->apply_lookup( BlueprintCredentialAction::TARGET, 'saved-profile' );

		self::assertSame( 'lookup_set', $result['status'] );
		self::assertSame( array( 'gh' => 'saved-profile' ), $this->lookups->profiles );
		self::assertSame( array( 'gh=saved-profile' ), $this->bumps );
		self::assertSame( 'unchanged', $this->apply_lookup( BlueprintCredentialAction::TARGET, 'saved-profile', 'saved-profile' )['status'] );
		self::assertSame( array( 'gh=saved-profile', 'gh=saved-profile' ), $this->bumps );
	}

	public function test_an_unchanged_retry_whose_lookup_changes_meanwhile_is_refused_without_invalidation(): void {
		self::assertSame( 'lookup_set', $this->apply_lookup( BlueprintCredentialAction::IMPORT )['status'] );
		$imported    = (string) $this->lookups->get( 'gh' );
		$this->bumps = array();

		// Another request replaces the lookup while the retry imports the credential it already uses.
		$lookups                   = $this->lookups;
		$lookups->after_fresh_read = static function () use ( $lookups ): void {
			$lookups->profiles['gh'] = 'saved-profile';
		};
		self::assertSame( 'changed', $this->apply_lookup( BlueprintCredentialAction::IMPORT, null, $imported )['status'] );
		self::assertSame( array( 'gh' => 'saved-profile' ), $lookups->profiles );
		self::assertSame( array(), $this->bumps );

		$lookups->profiles = array( 'gh' => $imported );
		self::assertSame( 'unchanged', $this->apply_lookup( BlueprintCredentialAction::IMPORT, null, $imported )['status'] );
		self::assertSame( array( 'gh=' . $imported ), $this->bumps );
	}

	public function test_a_provider_without_default_lookup_is_unavailable_and_a_role_less_credential_is_invalid(): void {
		foreach ( array( false, null ) as $supports_default ) {
			self::assertSame( 'provider_unavailable', $this->service( $supports_default )->apply_public_lookup( $this->blueprint(), 0, BlueprintCredentialAction::IMPORT, null, '' )['status'] );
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

	/** @return array{status:string,message:string,credential_state:string} */
	private function apply_lookup( BlueprintCredentialAction $action, ?string $target_id = null, string $expected_current_id = '' ): array {
		return $this->service()->apply_public_lookup( $this->blueprint(), 0, $action, $target_id, $expected_current_id );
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
		$evidence = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$evidence->method( 'bump_provider_generation' )->willReturnCallback(
			function ( string $provider ): void {
				$this->bumps[] = $provider . '=' . ( $this->lookups->profiles[ $provider ] ?? '' );
				if ( 0 < $this->failing_bumps-- ) {
					throw new RuntimeException( 'Fixture evidence store unavailable.' );
				}
			}
		);
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$registry = new ProviderRegistry( null === $supports_default ? array() : array( $this->provider( $supports_default ) ), new ProviderSecretPolicyCatalog() );

		return new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $this->secrets ),
			new PackageOperationService(
				$plugins,
				$themes,
				$this->createStub( DeploymentCoordinator::class ),
				new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), new DeploymentAttemptRepository( null, 'wp_ran_booster_deployment_attempts' ), $lock ),
				$lock
			),
			$this->secrets,
			providers: $registry,
			public_lookup_profiles: $this->lookups,
			branch_check_evidence: $evidence
		);
	}

	private function any_kind_policy(): ProviderCredentialPolicy {
		$policy = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturn( ProviderCode::parse( 'gh' ) );
		$policy->method( 'normalize_credential' )->willReturnCallback(
			/**
			 * @param array{label:string,kind:string} $metadata
			 * @return array{label:string,kind:string,configuration:array<string,mixed>,secret:string}
			 */
			static fn ( array $metadata, #[\SensitiveParameter] mixed $secret ): array => array(
				'label'         => $metadata['label'],
				'kind'          => $metadata['kind'],
				'configuration' => array(),
				'secret'        => is_string( $secret ) ? $secret : '',
			)
		);

		return $policy;
	}

	private function provider( bool $supports_default ): RepositoryProvider&RepositoryBrowser {
		/** @var RepositoryProvider&RepositoryBrowser&Stub $provider */
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, RepositoryBrowser::class ) );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ) );
		$provider->method( 'get_public_repository_browse_metadata' )->willReturn( new PublicRepositoryBrowseMetadata( $supports_default ) );

		return $provider;
	}
}
