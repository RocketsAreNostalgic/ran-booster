<?php
/**
 * Unit tests for Portability locator validation, rate-limit classification, updater lock contention, and neutral copy.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\NativePortabilityFacade;
use RAN\AddOn\Portability\PortabilityApplyResult;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityReviewResult;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Plugin;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Throwable;

final class PortabilityValidationAndLockTest extends TestCase {
	// phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Split deliberately fake fixture token for credential scanners.
	private const CLASSIC_TOKEN = 'ghp_' . 'abcdefghijklmnopqrstuvwxyz0123456789ABCD';

	private string $directory;
	private string $secrets_path;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		$this->directory    = sys_get_temp_dir() . '/ran-booster-portability-val-' . bin2hex( random_bytes( 8 ) );
		$this->secrets_path = $this->directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable temp directory for test secrets storage.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		foreach ( array( $this->secrets_path, $this->secrets_path . '.lock' ) as $path ) {
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable test fixture file.
				unlink( $path );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable test fixture directory.
			rmdir( $this->directory );
		}
		parent::tearDown();
	}

	/** @return iterable<string, array{string}> */
	public static function credential_bearing_locators(): iterable {
		yield 'schemeless user:token@host/repo' => array( 'user:canary-token@github.com/owner/repo' );
		yield 'schemeless token@host/repo' => array( 'canary-token@github.com/owner/repo' );
		yield 'ssh user@host:owner/repo' => array( 'git@github.com:owner/repo' );
		yield 'schemeless self-hosted userinfo' => array( 'user:secret@gitlab.example.test/group/repo' );
	}

	/** @return iterable<string, array{string}> */
	public static function valid_repository_locators(): iterable {
		yield 'owner/repo' => array( 'owner/repo' );
		yield 'host/owner/repo' => array( 'gitlab.example.test/owner/repo' );
		yield 'host/group/subgroup/repo' => array( 'gitlab.example.test/group/subgroup/repo' );
	}

	#[DataProvider( 'credential_bearing_locators' )]
	public function test_blueprint_package_and_candidate_reject_credential_bearing_userinfo_locators( string $locator ): void {
		$package_rejected = false;
		try {
			new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-1', $locator, 'main', null );
		} catch ( InvalidArgumentException ) {
			$package_rejected = true;
		}
		self::assertTrue( $package_rejected );

		$candidate_rejected = false;
		try {
			new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', $locator, 'main' );
		} catch ( InvalidArgumentException ) {
			$candidate_rejected = true;
		}
		self::assertTrue( $candidate_rejected );
	}

	#[DataProvider( 'valid_repository_locators' )]
	public function test_blueprint_package_and_candidate_accept_clean_owner_and_host_locators( string $locator ): void {
		$package   = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-1', $locator, 'main', null );
		$candidate = new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', $locator, 'main' );

		self::assertSame( $locator, $package->repository );
		self::assertSame( $locator, $candidate->repository );
	}

	/** @return iterable<string, array{string}> */
	public static function rate_limit_403_reasons(): iterable {
		yield 'primary rate_limited with HTTP 403' => array( 'rate_limited' );
		yield 'secondary rate_limited with HTTP 403' => array( 'rate_limited_secondary' );
	}

	#[DataProvider( 'rate_limit_403_reasons' )]
	public function test_verifier_classifies_http_403_rate_limits_as_temporarily_unavailable_not_credential_required( string $reason ): void {
		$failure = new ProviderRequestFailed( new ProviderFailure( $reason, http_status: 403 ) );
		self::assertSame( 403, $failure->getCode() );

		$provider = $this->failing_provider( $failure );
		$catalog  = new ProviderSecretPolicyCatalog();
		$secrets  = SecretsFileTestFactory::create( $this->secrets_path, array(), $catalog );
		$registry = new ProviderRegistry( array( $provider ), $catalog );
		$verifier = new BlueprintRepositoryVerifier( $registry, $secrets );

		// Candidate resolution (public lookup) maps HTTP 403 rate limit to PROVIDER_TEMPORARILY_UNAVAILABLE.
		$candidate_result = $verifier->resolve_candidate(
			new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repo', 'main' )
		);
		self::assertNull( $candidate_result['package'] );
		self::assertSame( TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, $candidate_result['reason'] );

		// Anonymous Blueprint verification without saved credentials reports PROVIDER_TEMPORARILY_UNAVAILABLE.
		$item   = $this->install_item();
		$result = $verifier->verify( $item );
		self::assertSame( TargetPackageAction::BLOCKED, $result->action );
		self::assertSame( TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, $result->reason );

		// Preview rate-limit scoping stops subsequent rows in the same scope after a 403 rate limit.
		$preview = $verifier->for_preview();
		self::assertSame( TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, $preview->verify( $item )->reason );
		$other = new BlueprintPlanItem(
			new BlueprintPackage( 'plugin', 'other/other.php', 'Other', 'gh', 'repo-2', 'owner/other', 'main', null ),
			TargetPackageAction::INSTALL,
			TargetPackageReason::NONE
		);
		self::assertSame( TargetPackageReason::PREVIEW_RATE_LIMITED, $preview->verify( $other )->reason );

		// Verification with an imported credential reports PROVIDER_TEMPORARILY_UNAVAILABLE rather than CREDENTIAL_REQUIRED.
		$credential = new BlueprintCredential(
			'gh',
			'Imported',
			'classic',
			array(),
			self::CLASSIC_TOKEN,
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
			)
		);
		$imported   = $verifier->verify( $item, $credential, BlueprintCredentialAction::IMPORT );
		self::assertSame( TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, $imported->reason );

		// Verification with an explicit saved target credential also reports PROVIDER_TEMPORARILY_UNAVAILABLE.
		$secrets->save_credential(
			'gh',
			'target-pat',
			array(
				'label'         => 'Target PAT',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			self::CLASSIC_TOKEN
		);
		$targeted = $verifier->verify( $item, null, null, 'target-pat' );
		self::assertSame( TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, $targeted->reason );
	}

	/** @return iterable<string, array{Throwable}> */
	public static function genuine_auth_or_permission_failures(): iterable {
		yield 'HTTP 401 credential_rejected' => array( new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', http_status: 401 ) ) );
		yield 'HTTP 403 permission_denied' => array( new ProviderRequestFailed( new ProviderFailure( 'permission_denied', http_status: 403 ) ) );
		yield 'legacy HTTP 403 RuntimeException' => array( new RuntimeException( 'Forbidden.', 403 ) );
		yield 'private HTTP 404 repository_not_found_or_no_access' => array( new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access', http_status: 404 ) ) );
	}

	#[DataProvider( 'genuine_auth_or_permission_failures' )]
	public function test_verifier_continues_reporting_credential_required_for_genuine_auth_and_permission_denials( Throwable $failure ): void {
		$provider = $this->failing_provider( $failure );
		$catalog  = new ProviderSecretPolicyCatalog();
		$secrets  = SecretsFileTestFactory::create( $this->secrets_path, array(), $catalog );
		$registry = new ProviderRegistry( array( $provider ), $catalog );
		$verifier = new BlueprintRepositoryVerifier( $registry, $secrets );

		$candidate_result = $verifier->resolve_candidate(
			new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repo', 'main' )
		);
		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $candidate_result['reason'] );

		$anonymous = $verifier->verify( $this->install_item() );
		self::assertSame( TargetPackageReason::CREDENTIAL_REQUIRED, $anonymous->reason );
	}

	public function test_blueprint_reviewer_blocks_actionable_items_when_updater_lock_is_occupied_without_mutating_lock(): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => 'managed/managed.php' === $id || 'adopt/adopt.php' === $id );
		$plugins->method( 'has_management_record' )->willReturnCallback( static fn ( string $id ): bool => 'managed/managed.php' === $id );
		$managed_plugin = $this->managed_plugin( 'managed/managed.php', 'repo-managed', 'owner/managed' );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $managed_plugin );

		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'is_occupied' )->with( false )->willReturn( true );
		$lock->expects( self::never() )->method( 'acquire' );
		$lock->expects( self::never() )->method( 'release' );

		$reviewer  = new BlueprintReviewer( $plugins, $this->createStub( ThemeRepository::class ), updater_lock: $lock );
		$blueprint = new PackageBlueprint(
			array(
				new BlueprintPackage( 'plugin', 'install/install.php', 'Install', 'gh', 'repo-install', 'owner/install', 'main', null ),
				new BlueprintPackage( 'plugin', 'adopt/adopt.php', 'Adopt', 'gh', 'repo-adopt', 'owner/adopt', 'main', null ),
				new BlueprintPackage( 'plugin', 'managed/managed.php', 'Managed', 'gh', 'repo-managed', 'owner/managed', 'main', null ),
			)
		);

		$items = array();
		foreach ( $reviewer->review( $blueprint ) as $item ) {
			$items[ $item->package->identifier ] = $item;
		}

		self::assertSame( TargetPackageAction::BLOCKED, $items['install/install.php']->action );
		self::assertSame( TargetPackageReason::LOCK_UNAVAILABLE, $items['install/install.php']->reason );
		self::assertSame( TargetPackageAction::BLOCKED, $items['adopt/adopt.php']->action );
		self::assertSame( TargetPackageReason::LOCK_UNAVAILABLE, $items['adopt/adopt.php']->reason );
		self::assertSame( TargetPackageAction::MANAGED, $items['managed/managed.php']->action );
		self::assertSame( TargetPackageReason::ALREADY_MANAGED, $items['managed/managed.php']->reason );
	}

	public function test_portability_facade_review_and_apply_report_lock_unavailable_distinctly_for_both_review_and_race(): void {
		$occupied  = true;
		$candidate = new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repo', 'main' );
		$lock      = $this->createMock( WordPressUpdaterLock::class );
		$lock->method( 'is_occupied' )->with( false )->willReturnCallback(
			static function () use ( &$occupied ): bool {
				return $occupied;
			}
		);
		$lock->expects( self::never() )->method( 'release' );
		$lock->method( 'acquire' )->willThrowException( new RuntimeException( 'The WordPress updater is already running.' ) );

		$facade = $this->portability_facade( $lock );

		// 1. Review while lock is occupied reports lock_unavailable instead of ADOPT.
		$blocked_review = $facade->review( $candidate, 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::BLOCKED, $blocked_review->action );
		self::assertSame( TargetPackageReason::LOCK_UNAVAILABLE->value, $blocked_review->reason );
		self::assertStringNotContainsString( 'Blueprint', $blocked_review->message );

		// 2. Review while lock is free succeeds as ADOPT.
		$occupied     = false;
		$ready_review = $facade->review( $candidate, 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::ADOPT, $ready_review->action );
		self::assertSame( TargetPackageReason::NONE->value, $ready_review->reason );

		// 3. Apply when lock became occupied after review reports lock_unavailable (not review_changed or unexpected_failure).
		$occupied    = true;
		$post_review = $facade->apply( $candidate, $ready_review->fingerprint, 'valid-nonce' );
		self::assertSame( PortabilityApplyResult::BLOCKED, $post_review->status );
		self::assertSame( TargetPackageReason::LOCK_UNAVAILABLE->value, $post_review->reason );
		self::assertFalse( $post_review->target_verified );
		self::assertStringNotContainsString( 'Blueprint', $post_review->message );

		// 4. Apply race: lock appears free during candidate check, then acquire() hits contention during execute().
		$occupied    = false;
		$race_result = $facade->apply( $candidate, $ready_review->fingerprint, 'valid-nonce' );
		self::assertSame( PortabilityApplyResult::FAILED, $race_result->status );
		self::assertSame( TargetPackageReason::LOCK_UNAVAILABLE->value, $race_result->reason );
		self::assertFalse( $race_result->target_verified );
		self::assertSame( TargetPackageReason::LOCK_UNAVAILABLE->message(), $race_result->message );
	}

	public function test_portability_apply_does_not_misclassify_lock_storage_outage_as_lock_unavailable(): void {
		$candidate = new PortabilityCandidate( 'plugin', 'example/example.php', 'Example', 'gh', 'owner/repo', 'main' );
		$lock      = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'is_occupied' )->willReturn( false );
		$lock->method( 'acquire' )->willThrowException( DeploymentStorageFailure::unavailable() );

		$facade = $this->portability_facade( $lock );
		$review = $facade->review( $candidate, 'valid-nonce' );
		self::assertSame( PortabilityReviewResult::ADOPT, $review->action );

		$result = $facade->apply( $candidate, $review->fingerprint, 'valid-nonce' );
		self::assertSame( PortabilityApplyResult::FAILED, $result->status );
		self::assertSame( 'unexpected_failure', $result->reason );
		self::assertFalse( $result->target_verified );
	}

	public function test_pu039_updater_lock_retains_one_hour_stale_reclaim_window(): void {
		$reflection = new ReflectionClass( WordPressUpdaterLock::class );
		self::assertSame( 3600, $reflection->getConstant( 'STALE_SECONDS' ) );
	}

	public function test_shared_portability_reason_messages_use_source_neutral_wording_without_blueprint(): void {
		foreach ( TargetPackageReason::cases() as $reason ) {
			$message = $reason->message();
			self::assertNotSame( '', trim( $message ), $reason->value );
			self::assertLessThanOrEqual( 255, strlen( $message ), $reason->value );
			self::assertStringNotContainsStringIgnoringCase( 'blueprint', $message, $reason->value );
		}
	}

	private function provider_policy(): ProviderCredentialPolicy {
		return new class() implements ProviderCredentialPolicy {
			public function get_provider(): ProviderCode {
				return ProviderCode::parse( 'gh' );
			}

			public function normalize_credential( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
				return array(
					'label'         => is_string( $metadata['label'] ?? null ) ? $metadata['label'] : 'Fixture',
					'kind'          => is_string( $metadata['kind'] ?? null ) ? $metadata['kind'] : 'classic',
					'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
					'secret'        => is_string( $secret ) ? $secret : '',
				);
			}

			public function get_constant_names(): array {
				return array();
			}

			public function credential_from_constants( array $constants ): ?array {
				unset( $constants );
				return null;
			}

			public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
				unset( $metadata, $secret );
			}
		};
	}

	private function failing_provider( Throwable $failure ): RepositoryProvider {
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class ) );
		$provider->method( 'get_metadata' )->willReturn(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' )
		);
		$provider->method( 'get_credential_policy' )->willReturn( $this->provider_policy() );
		$provider->method( 'resolve_repository' )->willThrowException( $failure );
		self::assertInstanceOf( RepositoryProvider::class, $provider );

		return $provider;
	}

	private function install_item(): BlueprintPlanItem {
		return new BlueprintPlanItem(
			new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-1', 'owner/repo', 'main', null ),
			TargetPackageAction::INSTALL,
			TargetPackageReason::NONE
		);
	}

	private function managed_plugin( string $identifier, string $repo_id, string $locator ): Plugin {
		$plugin = Plugin::from_wp_array(
			$identifier,
			array(
				'Name'        => 'Managed',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Managed',
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new \RAN\ManagedRepository( 'gh', $locator, $repo_id, 'main', false, null ) );
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );

		return $plugin;
	}

	private function portability_facade( WordPressUpdaterLock $lock ): NativePortabilityFacade {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( false );

		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class ) );
		$provider->method( 'get_metadata' )->willReturn(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' )
		);
		$provider->method( 'get_credential_policy' )->willReturn( $this->provider_policy() );
		$provider->method( 'resolve_repository' )->willReturn(
			new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'example', 'repo-1', false, 'main', null )
		);
		self::assertInstanceOf( RepositoryProvider::class, $provider );

		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = SecretsFileTestFactory::create( $this->secrets_path, array(), $catalog );
		$registry   = new ProviderRegistry( array( $provider ), $catalog );
		$themes     = $this->createStub( ThemeRepository::class );
		$operations = new PackageOperationService(
			$plugins,
			$themes,
			$this->createStub( DeploymentCoordinator::class ),
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock,
			new RepositorySourceGuard( new stdClass(), $this->createStub( Database::class ) )
		);
		$service    = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes, updater_lock: $lock ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			$operations,
			$secrets
		);

		return new NativePortabilityFacade(
			$service,
			static fn (): bool => true,
			static fn (): bool => true
		);
	}
}
