<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

// Native temporary-plugin materialization proves a physically separate extension layout.

require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';
require_once __DIR__ . '/Support/PrefixedGitHubExtensionWordPressFunctions.php';
require_once __DIR__ . '/AuthenticatedPreparedArchiveWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Admin/Interaction/AdminInteractionWordPressFunctions.php';
require_once __DIR__ . '/GitHubExternalExtensionWordPressFunctions.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\Secrets\SecretsFile;
use RAN_Booster_GitHubProviderExtensionFixture\ReleaseUpdaterRegistrar;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class GitHubExternalExtensionParityTest extends TestCase {
	private const ARTIFACT_LIMIT = 67_108_864;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_released_git_hub_package_composes_as_aphysically_separate_external_plugin(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_RUNTIME_MODE', 'single_site_supported' );
		$GLOBALS['ran_booster_external_fixture_actions'] = array();

		$extension = $this->materialize_external_extension();

		try {
			$this->load_generic_fixture();
			require $extension . '/ran-booster-github-provider-extension.php';

			$registry  = $this->registry( self::ARTIFACT_LIMIT );
			$callbacks = $GLOBALS['ran_booster_external_fixture_actions']['ran_booster_register_providers'] ?? array();
			self::assertCount( 2, $callbacks );
			foreach ( $callbacks as $callback ) {
				$callback( $registry );
			}
			$registry->seal();

			self::assertSame( basename( $extension ), $registry->github_supplier() );
			self::assertSame( array( 'fixture-provider', 'gh' ), array_keys( $registry->all() ) );
			$provider = $registry->get( 'gh' );
			self::assertSame(
				'RAN_Booster_GitHubProviderExtensionFixture\\PrefixedGitHubProvider\\V1\\GitHubProvider',
				$provider::class
			);
			self::assertNotInstanceOf( GitHubProvider::class, $provider );

			$source = ( new \ReflectionClass( $provider ) )->getFileName();
			self::assertIsString( $source );
			self::assertStringStartsWith(
				$extension . '/vendor/ran/booster-github-provider/src/',
				str_replace( '\\', '/', $source )
			);

			$metadata = $provider->get_metadata();
			self::assertSame( 'gh', $metadata->code->value );
			self::assertSame( 'GitHub', $metadata->label );
			self::assertSame( 'https://github.com/', $metadata->repository_url_base );

			foreach (
				array(
					CredentialedPublicRepositoryBrowser::class,
					RepositoryWebhookLifecycle::class,
					RepositoryReleaseMetadata::class,
					RepositoryReleaseCandidateListing::class,
					RepositoryReleaseInspector::class,
					RepositoryReleaseAcquirer::class,
					RepositoryReleaseNativeTargets::class,
				) as $capability
			) {
				self::assertSame( $provider, $registry->require_capability( 'gh', $capability ), $capability );
			}

			$this->prove_anonymous_public_browse( $registry );
			$this->prove_archive_composition( $provider );
			$this->prove_external_release_limit( $provider, $extension );
			$this->assert_no_private_booster_imports( $extension );
			$this->assert_self_update_is_provider_independent();
		} finally {
			$this->remove_tree( $extension );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_passes_the_same_configured_limit_to_release_operations(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', self::ARTIFACT_LIMIT );

		$updater   = new Phase5BundledReleaseUpdater();
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		( new BoosterServiceProvider(
			static fn ( ProviderSecretPolicyCatalog $policies ): SecretsFile => new Phase5SecretsFile( $policies )
		) )->register( $container, $runtime, $updater, $GLOBALS['wpdb']->basename );

		$container->make( ProviderRegistry::class )->seal();
		$provider = $container->make( ProviderRegistry::class )->get( 'gh' );
		try {
			$provider->list_release_candidates(
				'plugin',
				new RepositoryReference( 'RocketsAreNostalgic/example-plugin', '987654321', false, null ),
				'stable'
			);
			self::fail( 'The inert recorder must not produce a release listing.' );
		} catch ( RuntimeException ) {
			self::assertNotNull( $updater->release_arguments );
		}

		self::assertSame(
			array(
				'github',
				'plugin',
				'RocketsAreNostalgic/example-plugin',
				'987654321',
				'stable',
				null,
				self::ARTIFACT_LIMIT,
			),
			$updater->release_arguments
		);
	}

	public function test_fixture_declares_native_dependency_and_uses_only_public_composition_surfaces(): void {
		$root = dirname( __DIR__ ) . '/fixtures/ran-booster-github-provider-extension';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local fixture or source bytes whose exact contents this test verifies.
		$entrypoint = file_get_contents( $root . '/ran-booster-github-provider-extension.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local fixture or source bytes whose exact contents this test verifies.
		$plugin = file_get_contents( $root . '/src/Plugin.php' );

		self::assertIsString( $entrypoint );
		self::assertIsString( $plugin );
		self::assertStringContainsString( 'Requires Plugins: ran-booster', $entrypoint );
		self::assertStringNotContainsString( 'vendor/autoload.php', $entrypoint );
		self::assertStringContainsString( "require_once dirname( __DIR__ ) . '/vendor/autoload.php';", $plugin );
		self::assertStringContainsString( 'vendor/ran/wp-release-updater/bootstrap.php', $plugin );
		self::assertStringContainsString( 'supersede_github( $factory )', $plugin );
		self::assertStringNotContainsString( 'class_exists( ProviderRegistrationContext::class )', $plugin );
		self::assertStringContainsString( 'ProviderRegistrationContext $registration_context', $plugin );
		self::assertStringNotContainsString( 'RAN\\BoosterGitHubProvider\\', $plugin );
		self::assertMatchesRegularExpression(
			'/\$factory = static function \([\s\S]*?ProviderCredentialStore \$credentials,[\s\S]*?AuthenticatedWebhookDeliveryEvidenceReader \$delivery_evidence,[\s\S]*?ProviderRegistrationContext \$registration_context[\s\S]*?\): RepositoryProvider \{[\s\S]*?\$provider_class[\s\S]*?\$registrar,[\s\S]*?maximum_artifact_bytes\(\)[\s\S]*?\);[\s\S]*?\};/',
			$plugin
		);
		self::assertStringNotContainsString( 'CoreContainer', $plugin );

		$this->assert_no_forbidden_namespace_text( $root );
	}

	private function prove_anonymous_public_browse( ProviderRegistry $registry ): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					array(
						'login' => 'RocketsAreNostalgic',
						'type'  => 'Organization',
					)
				),
				$this->response(
					array(
						array(
							'id'             => 1319710173,
							'full_name'      => 'RocketsAreNostalgic/ran-booster',
							'private'        => false,
							'default_branch' => 'main',
						),
					)
				),
			)
		);

		$browser = $registry->require_capability( 'gh', CredentialedPublicRepositoryBrowser::class );
		$result  = $browser->browse_repositories( RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic' ) );

		self::assertCount( 1, $result->repositories );
		self::assertSame( 'RocketsAreNostalgic/ran-booster', $result->repositories[0]->locator );
		foreach ( \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() as $request ) {
			self::assertArrayNotHasKey( 'Authorization', $request['arguments']['headers'] );
		}
	}

	private function prove_archive_composition( object $provider ): void {
		self::assertInstanceOf( \RAN\RepositoryProvider\RepositoryProvider::class, $provider );
		$commit = '0123456789abcdef0123456789abcdef01234567';
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->response(
					array(
						'id'             => 987654321,
						'full_name'      => 'RocketsAreNostalgic/example-plugin',
						'private'        => false,
						'default_branch' => 'main',
					)
				),
				array(
					'response' => array( 'code' => 200 ),
					'body'     => $commit,
				),
			)
		);

		$archive = $provider->prepare_archive(
			new ArchiveRequest(
				new RepositoryReference( 'RocketsAreNostalgic/example-plugin', '987654321', false, null ),
				'main'
			)
		);

		self::assertSame( $commit, $archive->get_resolved_ref() );
		self::assertSame(
			'https://api.github.com/repos/RocketsAreNostalgic/example-plugin/zipball/' . $commit,
			$archive->get_url()
		);
		$archive->cleanup();
	}

	private function prove_external_release_limit( object $provider, string $extension ): void {
		self::assertInstanceOf( RepositoryReleaseCandidateListing::class, $provider );
		$registrar = ( new \ReflectionProperty( $provider::class, 'registrar' ) )->getValue( $provider );
		self::assertInstanceOf( ReleaseUpdaterRegistrar::class, $registrar );
		self::assertSame(
			$extension . '/vendor/ran/wp-release-updater/bootstrap.php',
			str_replace( '\\', '/', $registrar->inner_source() )
		);

		try {
			$provider->list_release_candidates(
				'plugin',
				new RepositoryReference( 'RocketsAreNostalgic/example-plugin', '987654321', false, null ),
				'stable'
			);
			self::fail( 'The copied updater runtime is intentionally inactive in this unit fixture.' );
		} catch ( RuntimeException ) {
			self::assertNotNull( $registrar->release_arguments() );
		}

		self::assertSame(
			array(
				'github',
				'plugin',
				'RocketsAreNostalgic/example-plugin',
				'987654321',
				'stable',
				null,
				self::ARTIFACT_LIMIT,
			),
			$registrar->release_arguments()
		);
	}

	private function assert_no_private_booster_imports( string $extension ): void {
		$this->assert_no_forbidden_namespace_text( $extension . '/src' );
		$this->assert_no_forbidden_namespace_text( $extension . '/vendor/ran/booster-github-provider/src' );
	}

	private function assert_no_forbidden_namespace_text( string $directory ): void {
		$forbidden = array(
			'RAN\\Admin\\',
			'RAN\\Internal\\',
			'RAN\\Logging\\',
			'RAN\\Secrets\\',
			'RAN\\Storage\\',
			'RAN\\WordPress\\',
		);
		$iterator  = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local fixture or source bytes whose exact contents this test verifies.
			$source = file_get_contents( $file->getPathname() );
			self::assertIsString( $source );
			foreach ( $forbidden as $namespace ) {
				self::assertStringNotContainsString( $namespace, $source, $file->getPathname() );
			}
		}
	}

	private function assert_self_update_is_provider_independent(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local fixture or source bytes whose exact contents this test verifies.
		$bootstrap = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );
		self::assertIsString( $bootstrap );
		$start = strpos( $bootstrap, '$core_policy         = static fn' );
		self::assertIsInt( $start );
		$end = strpos( $bootstrap, '$ran_booster_container->bind(', $start );
		self::assertIsInt( $end );
		$self_update = substr( $bootstrap, $start, $end - $start );

		self::assertStringContainsString( 'with_descriptor_admission(', $self_update );
		self::assertStringContainsString( 'new CoreSelfUpdateNativeTarget( $core_updater )', $self_update );
		self::assertStringNotContainsString( 'ProviderRegistry', $self_update );
		self::assertStringNotContainsString( 'GitHubProvider', $self_update );
		self::assertStringNotContainsString( 'require_capability', $self_update );
	}

	private function registry( int $artifact_limit ): ProviderRegistry {
		$credentials = new Phase5CredentialStore();
		$delivery    = new Phase5DeliveryEvidenceReader();

		return new ProviderRegistry(
			array(),
			new ProviderSecretPolicyCatalog(),
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Provider registration and dependency callbacks retain the production callback arguments; this fixture supplies a controlled provider or service.
			static fn ( ProviderCode $code ): ProviderCredentialStore => $credentials,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Provider registration and dependency callbacks retain the production callback arguments; this fixture supplies a controlled provider or service.
			static fn ( ProviderCode $code ): AuthenticatedWebhookDeliveryEvidenceReader => $delivery,
			new ProviderRegistrationContext( static fn (): int => $artifact_limit ),
			bundled_github_factory: static fn (): never => throw new \LogicException( 'A claimed gh must never build the bundled module.' )
		);
	}

	private function load_generic_fixture(): void {
		require dirname( __DIR__ ) . '/fixtures/ran-booster-fixture-provider/ran-booster-fixture-provider.php';
	}

	private function materialize_external_extension(): string {
		$root = sys_get_temp_dir() . '/ran-booster-github-extension-' . bin2hex( random_bytes( 6 ) );
		$this->copy_tree(
			dirname( __DIR__ ) . '/fixtures/ran-booster-github-provider-extension',
			$root
		);

		$repository_root = dirname( __DIR__, 2 );
		foreach ( array( 'booster-github-provider', 'wp-release-updater', 'updater-support' ) as $package ) {
			$this->copy_tree(
				$repository_root . '/vendor/ran/' . $package,
				$root . '/vendor/ran/' . $package
			);
		}
		$this->prefix_vendor_namespaces( $root . '/vendor/ran/booster-github-provider/src' );
		$this->prefix_vendor_namespaces( $root . '/vendor/ran/updater-support/src' );

		$autoload = <<<'PHP'
<?php
declare(strict_types=1);

$prefixes = array(
	'RAN_Booster_GitHubProviderExtensionFixture\\PrefixedGitHubProvider\\V1\\' => __DIR__ . '/ran/booster-github-provider/src/',
	'RAN_Booster_GitHubProviderExtensionFixture\\PrefixedUpdaterSupport\\V1\\' => __DIR__ . '/ran/updater-support/src/',
);

spl_autoload_register(
	static function ( string $class ) use ( $prefixes ): void {
		foreach ( $prefixes as $prefix => $directory ) {
			if ( ! str_starts_with( $class, $prefix ) ) {
				continue;
			}
			$file = $directory . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
			return;
		}
	}
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only the local test-owned fixture bytes exercised by this contract.
		self::assertNotFalse( file_put_contents( $root . '/vendor/autoload.php', $autoload ) );

		return $root;
	}

	private function prefix_vendor_namespaces( string $directory ): void {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $item ) {
			if ( ! $item->isFile() || 'php' !== $item->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Rewrite only copied test-owned temporary vendor files to simulate build-time prefixing.
			$source = file_get_contents( $item->getPathname() );
			self::assertIsString( $source );
			$prefixed = str_replace(
				array(
					'RAN\\BoosterGitHubProvider\\V1',
					'RAN\\UpdaterSupport\\V1',
				),
				array(
					'RAN_Booster_GitHubProviderExtensionFixture\\PrefixedGitHubProvider\\V1',
					'RAN_Booster_GitHubProviderExtensionFixture\\PrefixedUpdaterSupport\\V1',
				),
				$source
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only the prefixed test-owned temporary vendor file.
			self::assertNotFalse( file_put_contents( $item->getPathname(), $prefixed ) );
		}
	}

	private function copy_tree( string $source, string $destination ): void {
		self::assertDirectoryExists( $source );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create this isolated test-owned fixture directory without a WordPress filesystem runtime.
		self::assertTrue( is_dir( $destination ) || mkdir( $destination, 0700, true ) );

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $item ) {
			self::assertFalse( $item->isLink(), 'Fixture packages must not contain symlinks.' );
			$relative = substr( $item->getPathname(), strlen( $source ) + 1 );
			$target   = $destination . '/' . $relative;
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create this isolated test-owned fixture directory without a WordPress filesystem runtime.
				self::assertTrue( is_dir( $target ) || mkdir( $target, 0700, true ) );
			} else {
				self::assertTrue( copy( $item->getPathname(), $target ) );
			}
		}
	}

	private function remove_tree( string $root ): void {
		if ( ! is_dir( $root ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test-owned temporary fixture during cleanup.
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test-owned temporary fixture during cleanup.
		rmdir( $root );
	}

	/**
	 * @param array<string, mixed>|list<array<string, mixed>> $body
	 * @return array{response: array{code: int}, body: string}
	 */
	private function response( array $body ): array {
		return array(
			'response' => array( 'code' => 200 ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON encoding preserves the exact fixture payload or secret-containment evidence without a WordPress runtime.
			'body'     => json_encode( $body, JSON_THROW_ON_ERROR ),
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class Phase5CredentialStore implements ProviderCredentialStore {
	public function credential_profiles(): array {
		return array();
	}

	public function credential_material( ?string $id = null ): ?array {
		unset( $id );

		return null;
	}

	public function has_webhook_profile(): bool {
		return false;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class Phase5DeliveryEvidenceReader implements AuthenticatedWebhookDeliveryEvidenceReader {
	public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence {
		return null;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class Phase5BundledReleaseUpdater {
	/** @var array<array-key, mixed>|null */
	public ?array $release_arguments = null;

	public function with_operation_guard( callable $guard ): self {
		unset( $guard );
		return $this;
	}
	public function with_native_mutation_callbacks( callable $begin, callable $complete ): self {
		unset( $begin, $complete );
		return $this;
	}
	public function releases( mixed ...$arguments ): object {
		$this->release_arguments = $arguments;

		return new class() {
			/** @return array{ok:false,code:string,value:null,retry_after:null,cleanup_status:string} */
			public function list(): array {
				return array(
					'ok'             => false,
					'code'           => 'runtime_not_ready',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
				);
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class Phase5SecretsFile extends SecretsFile {
	private Phase5CredentialStore $credentials;

	public function __construct( ProviderSecretPolicyCatalog $policies ) {
		parent::__construct( '/unused/phase5-github-extension-secrets.php', array(), $policies );
		$this->credentials = new Phase5CredentialStore();
	}

	public function credentials_for( ProviderCode|string $provider ): ProviderCredentialStore {
		unset( $provider );

		return $this->credentials;
	}
}
