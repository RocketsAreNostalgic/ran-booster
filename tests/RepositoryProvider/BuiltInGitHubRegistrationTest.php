<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseFacade;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Internal\CoreContainer;
use RAN\PackageArtifactLimit;
use RAN\RepositoryProvider\Admin\ProviderNavigationPlacement;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\BoosterGitHubProvider\V1\Diagnostics as GitHubDiagnostics;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\WebhookPolicy as GitHubWebhookPolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseReadUnavailable;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookSettingsLink;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\RepositoryResolverSecretsStub;

require_once dirname( __DIR__ ) . '/Admin/Interaction/AdminInteractionWordPressFunctions.php';
require_once __DIR__ . '/BuiltInGitHubRegistrationWordPressFunctions.php';
require_once __DIR__ . '/GitHubExternalExtensionWordPressFunctions.php';
require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

final class BuiltInGitHubRegistrationTest extends TestCase {

	public function test_core_composition_preserves_fresh_services_shared_stores_and_late_dependencies(): void {
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );
		// Production seals the registry at plugins_loaded, before any consumer resolves.
		$container->make( ProviderRegistry::class )->seal();

		foreach ( array(
			\RAN\Admin\CredentialSelfDestructPurger::class,
			\RAN\Portability\ManagedPackageBlueprintExporter::class,
			\RAN\Portability\BlueprintReviewer::class,
			\RAN\Portability\BlueprintRepositoryVerifier::class,
			\RAN\Admin\PackageUpdateProgressController::class,
			\RAN\Deployment\WordPressWorkerWakeup::class,
			\RAN\Deployment\DeploymentWorker::class,
			\RAN\Admin\BulkPackageActionService::class,
			\RAN\Portability\PortabilityApplicationService::class,
			\RAN\Admin\PortabilityController::class,
		) as $type ) {
			$first = $container->make( $type );
			self::assertInstanceOf( $type, $first );
			self::assertNotSame( $first, $container->make( $type ), $type );
		}

		$registry = $container->make( ProviderRegistry::class );
		$secrets  = $container->make( SecretsFile::class );
		$container->bind( \RAN\Dashboard::class, $this->createStub( \RAN\Dashboard::class ) );
		$presenter = $container->make( \RAN\Admin\ProviderSettingsPresenter::class );
		$notice    = ( new \ReflectionProperty( $presenter, 'github_supplier' ) )->getValue( $presenter );
		self::assertInstanceOf( \RAN\Admin\GitHubSupplierNotice::class, $notice );
		self::assertSame( $registry, ( new \ReflectionProperty( $notice, 'providers' ) )->getValue( $notice ) );
		foreach ( array( $presenter, $container->make( \RAN\Admin\ProviderProfileAdminController::class ) ) as $consumer ) {
			self::assertSame( $secrets, ( new \ReflectionProperty( $consumer, 'secrets' ) )->getValue( $consumer ) );
		}
		self::assertTrue( $container->make( \RAN\Admin\AdminTabRegistry::class )->resolve( 'gh' )->is_provider() );
		$verifier = $container->make( \RAN\Portability\BlueprintRepositoryVerifier::class );
		self::assertSame( $secrets, ( new \ReflectionProperty( $verifier, 'secrets' ) )->getValue( $verifier ) );
		self::assertSame( $registry, ( new \ReflectionProperty( $verifier, 'providers' ) )->getValue( $verifier ) );
		$controller  = $container->make( \RAN\Admin\PortabilityController::class );
		$application = ( new \ReflectionProperty( $controller, 'application' ) )->getValue( $controller );
		self::assertInstanceOf( \RAN\Portability\PortabilityApplicationService::class, $application );
		$consumer_verifier = ( new \ReflectionProperty( $application, 'verifier' ) )->getValue( $application );
		self::assertInstanceOf( \RAN\Portability\BlueprintRepositoryVerifier::class, $consumer_verifier );

		$purger = $container->make( \RAN\Admin\CredentialSelfDestructPurger::class );
		self::assertInstanceOf( \RAN\Admin\CredentialSelfDestructPurger::class, $purger );
		$secrets_property = new \ReflectionProperty( $purger, 'secrets' );
		self::assertSame( $container->make( SecretsFile::class ), $secrets_property->getValue( $purger ) );
		$progress = $container->make( \RAN\Admin\PackageUpdateProgressController::class );
		$wakeup   = $container->make( \RAN\Deployment\WordPressWorkerWakeup::class );
		self::assertInstanceOf( \RAN\Admin\PackageUpdateProgressController::class, $progress );
		self::assertInstanceOf( \RAN\Deployment\WordPressWorkerWakeup::class, $wakeup );
		self::assertNotSame( ( new \ReflectionProperty( $progress, 'attempts' ) )->getValue( $progress ), ( new \ReflectionProperty( $wakeup, 'attempts' ) )->getValue( $wakeup ) );

		$replacement = new SecretsFile( '/unused/composition-test.php' );
		$container->bind( SecretsFile::class, $replacement );
		$changed = $container->make( \RAN\Admin\CredentialSelfDestructPurger::class );
		self::assertInstanceOf( \RAN\Admin\CredentialSelfDestructPurger::class, $changed );
		self::assertSame( $replacement, $secrets_property->getValue( $changed ) );
		self::assertNotSame( $replacement, $secrets_property->getValue( $purger ) );

		$resolved = array();
		foreach ( array( \RAN\Storage\PluginRepository::class, \RAN\Storage\ThemeRepository::class ) as $type ) {
			$container->bind(
				$type,
				static function () use ( $type, &$resolved ): never {
					$resolved[] = $type;
					throw new \RuntimeException( 'Composition dependency unavailable: ' . $type );
				}
			);
		}
		try {
			$container->make( \RAN\Portability\BlueprintReviewer::class );
			self::fail( 'A dependency construction failure must propagate.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Composition dependency unavailable: ' . \RAN\Storage\PluginRepository::class, $failure->getMessage() );
			self::assertSame( array( \RAN\Storage\PluginRepository::class ), $resolved );
		}
	}

	public function test_activity_resolver_keeps_provider_repository_and_managed_subjects_distinct(): void {
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );
		$container->make( ProviderRegistry::class )->seal();
		$reporter = $container->make( ProviderRegistry::class )->activity_reporter( 'gh' );
		$capture  = ( new \ReflectionProperty( \RAN\Activity\BoundActivityReporter::class, 'capture' ) )->getValue( $reporter );
		self::assertInstanceOf( \Closure::class, $capture );
		$provider = $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect' ) );
		self::assertSame( 'provider', $provider['subject_type'] );
		self::assertSame( 'gh', $provider['subject_identity'] );
		self::assertNull( $provider['adoption_token'] );
		$repository = new \RAN\RepositoryProvider\RepositoryReference( 'owner/example', '123', false, null );
		$unmanaged  = $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', $repository ) );
		self::assertSame( 'repository', $unmanaged['subject_type'] );
		self::assertSame( '123', $unmanaged['subject_identity'] );
		self::assertNull( $unmanaged['adoption_token'] );
		self::assertNull( $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', new \RAN\RepositoryProvider\RepositoryReference( 'owner/unresolved', null, false, null ) ) ) );

		$package = $this->createMock( \RAN\Plugin::class );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_provider_repository_id' )->willReturn( '123' );
		$plugins = $this->createMock( \RAN\Storage\PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->with( 'example/example.php' )->willReturn( $package );
		$container->bind( \RAN\Storage\PluginRepository::class, $plugins );
		$token = \RAN\AdoptionIdentity::create( 'gh', '123' );
		$package->method( 'get_adoption_token' )->willReturn( $token );
		$context  = array(
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'adoption_token'   => $token,
			'context'          => 'source-and-access',
			'purpose'          => 'branch.check',
			'provenance'       => 'core',
		);
		$evidence = $this->createMock( \RAN\Admin\RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::once() )->method( 'activity_context' )->with( 'plugin', $package, 'branch.check' )->willReturn( $context );
		$container->bind( \RAN\Admin\RepositoryBranchCheckEvidenceStore::class, $evidence );
		self::assertSame( $context, $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', $repository, 'plugin', 'example/example.php' ) ) );
		self::assertNull( $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', new \RAN\RepositoryProvider\RepositoryReference( 'owner/other', '124', false, null ), 'plugin', 'example/example.php' ) ) );
	}

	public function test_core_registers_the_bundled_git_hub_aggregate_without_reading_credentials(): void {
		$secrets   = null;
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		$updater = require dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		( new BoosterServiceProvider(
			static function ( ProviderSecretPolicyCatalog $policies ) use ( &$secrets ): RegistrationTrackingSecretsFile {
				$secrets = new RegistrationTrackingSecretsFile( $policies );

				return $secrets;
			}
		) )->register( $container, $runtime, $updater, $GLOBALS['wpdb']->basename );

		self::assertInstanceOf( RegistrationTrackingSecretsFile::class, $secrets );
		self::assertSame( array(), $container->make( ProviderRegistry::class )->all() );
		self::assertSame( 0, $secrets->credential_stores_issued );
		self::assertSame( 0, $secrets->credential_store->reads );
		$registry = $container->make( ProviderRegistry::class );
		$registry->seal();
		self::assertSame( ProviderRegistry::GITHUB_BUNDLED, $registry->github_supplier() );
		$provider = $registry->get( 'gh' );
		$metadata = $provider->get_metadata();

		self::assertInstanceOf( GitHubProvider::class, $provider );
		self::assertInstanceOf( CredentialValidator::class, $provider );
		self::assertInstanceOf( CredentialedPublicRepositoryBrowser::class, $provider );
		self::assertInstanceOf( RepositoryBranchLister::class, $provider );
		self::assertInstanceOf( ProviderCredentialPolicySupplier::class, $provider );
		self::assertInstanceOf( WebhookNormalizer::class, $provider );
		self::assertInstanceOf( RepositoryWebhookSettingsLink::class, $provider );
		self::assertInstanceOf( RepositoryWebhookLifecycle::class, $provider );
		self::assertInstanceOf( RepositoryReleaseAcquirer::class, $provider );
		self::assertInstanceOf( RepositoryReleaseOneShotAcquirer::class, $provider );
		self::assertInstanceOf( RepositoryReleaseCandidateListing::class, $provider );
		self::assertInstanceOf( RepositoryReleaseInspector::class, $provider );
		self::assertInstanceOf( RepositoryReleaseMetadata::class, $provider );
		self::assertInstanceOf( RepositoryReleaseNativeTargets::class, $provider );
		self::assertSame( $provider, $registry->require_capability( 'gh', RepositoryBranchLister::class ) );
		self::assertSame( $provider, $registry->require_capability( 'gh', RepositoryReleaseOneShotAcquirer::class ) );
		self::assertSame( array( 'gh' ), $container->make( ProspectiveReleaseFacade::class )->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array( 'gh' ), $container->make( ProspectiveReleaseFacade::class )->one_shot_provider_codes( 'theme' ) );
		self::assertTrue( is_callable( array( $updater, 'releases' ) ) );
		$source = $updater->releases(
			'github',
			'plugin',
			'owner/example',
			'123456',
			'stable',
			null,
			PackageArtifactLimit::resolve(),
			rejection_reasons: true
		);
		self::assertIsObject( $source );
		self::assertInstanceOf( GitHubDiagnostics::class, $provider->get_provider_diagnostics() );
		self::assertInstanceOf( GitHubCredentialPolicy::class, $provider->get_credential_policy() );
		self::assertInstanceOf( GitHubWebhookPolicy::class, $provider->get_webhook_policy() );
		self::assertSame( 'gh', $metadata->code->value );
		self::assertSame( 'GitHub', $metadata->label );
		self::assertSame( 'https://github.com/', $metadata->repository_url_base );
		self::assertSame( ProviderNavigationPlacement::GIT_HOST, $metadata->admin?->navigation?->group );
		self::assertSame( 100, $metadata->admin->navigation->slot );
		self::assertSame( 1, $secrets->credential_stores_issued );
		self::assertSame( 0, $secrets->credential_store->reads );

		$artifact_limit_supplier = ( new \ReflectionProperty( GitHubProvider::class, 'maximum_artifact_bytes' ) )->getValue( $provider );
		self::assertInstanceOf( \Closure::class, $artifact_limit_supplier );
		self::assertSame( PackageArtifactLimit::resolve(), $artifact_limit_supplier() );

		$first_controls  = $container->make( RepositoryWebhookManagementControls::class );
		$second_controls = $container->make( RepositoryWebhookManagementControls::class );
		self::assertSame( $first_controls, $second_controls );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_supplies_configured_artifact_limit_to_bundled_git_hub(): void {
		$configured_limit = 67_108_864;
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', $configured_limit );

		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );

		$container->make( ProviderRegistry::class )->seal();
		$provider                = $container->make( ProviderRegistry::class )->get( 'gh' );
		$artifact_limit_supplier = ( new \ReflectionProperty( GitHubProvider::class, 'maximum_artifact_bytes' ) )->getValue( $provider );

		self::assertInstanceOf( \Closure::class, $artifact_limit_supplier );
		self::assertSame( $configured_limit, $artifact_limit_supplier() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_invalid_configured_artifact_limit_does_not_abort_core_registration(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 512 );

		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );

		$container->make( ProviderRegistry::class )->seal();
		$provider                = $container->make( ProviderRegistry::class )->get( 'gh' );
		$artifact_limit_supplier = ( new \ReflectionProperty( GitHubProvider::class, 'maximum_artifact_bytes' ) )->getValue( $provider );

		self::assertInstanceOf( GitHubProvider::class, $provider );
		self::assertInstanceOf( \Closure::class, $artifact_limit_supplier );

		$this->expectException( \InvalidArgumentException::class );
		$artifact_limit_supplier();
	}

	public function test_bundled_git_hub_lists_branches_via_live_branch_lister_capability(): void {
		$provider   = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			new \stdClass()
		);
		$repository = new RepositoryReference( 'owner/example', '123456', false, null );
		self::assertInstanceOf( RepositoryBranchLister::class, $provider );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}',
				),
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '[{"name":"main"},{"name":"release/beta"}]',
				),
			)
		);
		$result = $provider->list_branches( new RepositoryBranchListRequest( $repository ) );
		self::assertSame( array( 'main', 'release/beta' ), $result->branches );
		self::assertSame( 'main', $result->default_branch );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":999999,"full_name":"owner/example","private":false,"default_branch":"main"}',
				),
			)
		);
		try {
			$provider->list_branches( new RepositoryBranchListRequest( $repository ) );
			self::fail( 'Changed repository identity must fail branch listing.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 409, $failure->getCode() );
			self::assertSame( 'repository_identity_changed', $failure->failure->reason );
		}
	}

	public function test_bundled_git_hub_preserves_one_shot_assurance_type_mismatch_and_identity_changed(): void {
		$repository = new RepositoryReference( 'owner/example', '123456', false, null );
		$sha256     = str_repeat( 'c', 64 );
		$facts      = array(
			'artifact_identity'      => 'asset-42',
			'artifact_sha256'        => $sha256,
			'artifact_size'          => 2048,
			'assurance_facts'        => array(
				'provenance_verified'   => false,
				'publication_immutable' => true,
			),
			'canonical_update_uri'   => 'https://github.com/owner/example',
			'channel'                => 'stable',
			'commit_identity'        => str_repeat( 'b', 40 ),
			'fingerprint'            => 'v2:' . str_repeat( 'a', 64 ),
			'main_file'              => 'example.php',
			'maximum_artifact_bytes' => 52_428_800,
			'package_root'           => 'example',
			'release_identity'       => '42',
			'repository_identity'    => '123456',
			'repository_locator'     => 'owner/example',
			'tag'                    => 'v1.2.3',
			'target_type'            => 'plugin',
			'version'                => '1.2.3',
		);
		$artifact   = new class() {
			public int $discards = 0;

			/**
			 * @param callable(string): mixed $callback
			 */
			public function inspect( callable $callback ): mixed {
				return $callback( '/unused/example.zip' );
			}

			public function discard(): bool {
				++$this->discards;
				return true;
			}
		};
		$registrar  = new class( $facts, $artifact ) {
			/** @var list<bool> */
			public array $rejection_flags = array();

			/** @var list<?string> */
			public array $acquire_fingerprints = array();

			/** @var array<string, mixed> */
			public array $next_inspect = array();

			/** @var array<string, mixed> */
			public array $next_acquire = array();

			/**
			 * @param array<string, mixed> $facts
			 */
			public function __construct(
				private array $facts,
				private object $artifact
			) {
			}

			public function releases(
				string $provider,
				string $package_type,
				string $repository,
				string $repository_id,
				string $channel = 'stable',
				?callable $credentials = null,
				mixed $maximum_artifact_bytes = 52_428_800,
				bool $rejection_reasons = false
			): object {
				unset( $provider, $package_type, $repository, $repository_id, $channel, $credentials, $maximum_artifact_bytes );
				$this->rejection_flags[] = $rejection_reasons;
				$inspect_response        = fn (): array => $this->next_inspect;
				$acquire_response        = function ( ?string $expected_fingerprint ): array {
					$this->acquire_fingerprints[] = $expected_fingerprint;
					if ( array() !== $this->next_acquire ) {
						return $this->next_acquire;
					}

					return array(
						'ok'             => true,
						'code'           => 'release_acquired',
						'value'          => array(
							'inspection' => $this->facts,
							'artifact'   => $this->artifact,
						),
						'retry_after'    => null,
						'cleanup_status' => 'retained',
						'rejection'      => null,
					);
				};

				return new class( $inspect_response, $acquire_response ) {
					/**
					 * @param \Closure(): array<string, mixed> $inspect_response
					 * @param \Closure(?string): array<string, mixed> $acquire_response
					 */
					public function __construct(
						private \Closure $inspect_response,
						private \Closure $acquire_response
					) {
					}

					/** @return array<string, mixed> */
					public function list(): array {
						return array(
							'ok'             => true,
							'code'           => 'releases_listed',
							'value'          => array(
								'candidates' => array(
									array(
										'release_identity' => '41',
										'tag'              => 'v1.2.2',
										'version'          => '1.2.2',
										'prerelease'       => false,
										'published_at'     => '2026-12-01T00:00:00Z',
										'expected_asset_names' => array( 'example.zip' ),
										'details_url'      => 'https://github.com/owner/example/releases/tag/v1.2.2',
										'publication_immutable' => false,
										'provenance_verified' => false,
									),
									array(
										'release_identity' => '42',
										'tag'              => 'v1.2.3',
										'version'          => '1.2.3',
										'prerelease'       => false,
										'published_at'     => '2026-12-10T00:00:00Z',
										'expected_asset_names' => array( 'example.zip' ),
										'details_url'      => 'https://github.com/owner/example/releases/tag/v1.2.3',
										'publication_immutable' => true,
										'provenance_verified' => true,
									),
								),
							),
							'retry_after'    => null,
							'cleanup_status' => 'not_applicable',
						);
					}

					/** @return array<string, mixed> */
					public function inspect( string $release_id, string $tag ): array {
						unset( $release_id, $tag );

						return ( $this->inspect_response )();
					}

					/** @return array<string, mixed> */
					public function acquire( string $release_id, string $tag, ?string $expected_fingerprint ): array {
						unset( $release_id, $tag );

						return ( $this->acquire_response )( $expected_fingerprint );
					}
				};
			}
		};

		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			$registrar,
			static fn (): int => 52_428_800
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		// #890: list_release_candidates preserves publication_immutable and provenance_verified.
		$listed = $provider->list_release_candidates( 'plugin', $repository, 'stable' );
		self::assertCount( 2, $listed->candidates );
		self::assertFalse( $listed->candidates[0]->publication_immutable );
		self::assertFalse( $listed->candidates[0]->provenance_verified );
		self::assertTrue( $listed->candidates[1]->publication_immutable );
		self::assertTrue( $listed->candidates[1]->provenance_verified );

		// #1434 + #890: acquire_release_one_shot requests rejection_reasons, skips fingerprint, preserves assurance.
		$acquired = $provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
		self::assertSame( array( false, true ), $registrar->rejection_flags );
		self::assertSame( array( null ), $registrar->acquire_fingerprints );
		self::assertTrue( $acquired->inspection->publication_immutable );
		self::assertFalse( $acquired->inspection->provenance_verified );
		self::assertSame( $sha256, $acquired->inspection->artifact_sha256 );
		self::assertSame( '1.2.3', $acquired->artifact->version() );
		self::assertTrue( $acquired->artifact->discard() );
		self::assertSame( 1, $artifact->discards );

		// #1534: inspect_release and acquire_release_one_shot preserve package_type_mismatch.
		$type_mismatch           = array(
			'ok'             => false,
			'code'           => 'package_incompatible',
			'value'          => null,
			'retry_after'    => null,
			'cleanup_status' => 'complete',
			'rejection'      => array(
				'reason' => 'package_type_mismatch',
				'detail' => null,
			),
		);
		$registrar->next_inspect = $type_mismatch;
		try {
			$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'inspect_release must preserve package_type_mismatch.' );
		} catch ( RepositoryReleaseInspectionRejected $rejected ) {
			self::assertSame( RepositoryReleaseInspectionRejected::INCOMPATIBLE, $rejected->reason );
			self::assertSame( 'package_type_mismatch', $rejected->detail );
		}

		$registrar->next_acquire = $type_mismatch;
		try {
			$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'acquire_release_one_shot must preserve package_type_mismatch.' );
		} catch ( RepositoryReleaseAcquisitionRejected $rejected ) {
			self::assertSame( RepositoryReleaseAcquisitionRejected::INCOMPATIBLE, $rejected->reason );
			self::assertSame( 'package_type_mismatch', $rejected->detail );
		}

		// #1662: inspect_release and acquire_release_one_shot preserve 409 repository_identity_changed.
		$identity_changed        = array(
			'ok'             => false,
			'code'           => 'repository_identity_changed',
			'value'          => null,
			'retry_after'    => null,
			'cleanup_status' => 'complete',
			'rejection'      => null,
		);
		$registrar->next_inspect = $identity_changed;
		try {
			$provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'inspect_release must report 409 repository_identity_changed.' );
		} catch ( RepositoryReleaseReadUnavailable $unavailable ) {
			self::assertSame( 409, $unavailable->getCode() );
			self::assertSame( 'repository_identity_changed', $unavailable->failure?->reason );
		}

		$registrar->next_acquire = $identity_changed;
		try {
			$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'acquire_release_one_shot must report 409 repository_identity_changed.' );
		} catch ( \RuntimeException $unavailable ) {
			self::assertInstanceOf( RepositoryReleaseReadUnavailable::class, $unavailable );
			self::assertSame( 409, $unavailable->getCode() );
			self::assertSame( 'repository_identity_changed', $unavailable->failure?->reason );
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class RegistrationTrackingSecretsFile extends SecretsFile {
	public int $credential_stores_issued = 0;
	public RegistrationTrackingCredentialStore $credential_store;

	public function __construct( ProviderSecretPolicyCatalog $policies ) {
		parent::__construct( '/unused/github-registration-secrets.php', array(), $policies );
		$this->credential_store = new RegistrationTrackingCredentialStore();
	}

	public function credentials_for( ProviderCode|string $provider ): ProviderCredentialStore {
		unset( $provider );
		++$this->credential_stores_issued;

		return $this->credential_store;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class RegistrationTrackingCredentialStore implements ProviderCredentialStore {
	public int $reads = 0;

	public function credential_profiles(): array {
		++$this->reads;
		return array();
	}

	public function credential_material( ?string $id = null ): ?array {
		unset( $id );
		++$this->reads;
		return null;
	}

	public function has_webhook_profile(): bool {
		++$this->reads;
		return false;
	}
}
