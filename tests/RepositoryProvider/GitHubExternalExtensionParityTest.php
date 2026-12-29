<?php

/**
 * Verify provider composition and release limits across bundled and separately prefixed GitHub packages.
 *
 * @package RAN\Booster
 */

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
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterServiceProvider;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Exercise both suppliers against the same public provider contracts. */
final class GitHubExternalExtensionParityTest extends TestCase {
	private const ARTIFACT_LIMIT = 67_108_864;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_released_git_hub_package_composes_as_aphysically_separate_external_plugin(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 17 );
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
				$extension . '/vendor/rocketsarenostalgic/booster-github/src/',
				str_replace( '\\', '/', $source )
			);

			$metadata = $provider->get_metadata();
			self::assertSame( 'gh', $metadata->code->value );
			self::assertSame( 'GitHub', $metadata->label );
			self::assertSame( 'https://github.com/', $metadata->repository_url_base );

			foreach (
				array(
					RepositoryBrowser::class,
					RepositoryWebhookLifecycle::class,
					RepositoryReleaseSupport::class,
				) as $capability
			) {
				self::assertSame( $provider, $registry->require_capability( 'gh', $capability ), $capability );
			}

			$this->prove_anonymous_public_browse( $registry );
			$this->prove_archive_composition( $provider );
			$this->prove_external_release_limit( $provider );
			$this->assert_no_private_booster_imports( $extension );
			$this->assert_self_update_is_provider_independent();
		} finally {
			$this->remove_tree( $extension );
		}
	}

	/** Check the configured limit through the bundled service graph. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_passes_the_same_configured_limit_to_release_operations(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', self::ARTIFACT_LIMIT );

		$updater   = $this->release_recorder();
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		try {
			( new BoosterServiceProvider() )->register( $container, $runtime, $updater, $GLOBALS['wpdb']->basename );

			$container->make( ProviderRegistry::class )->seal();
			$provider = $container->make( ProviderRegistry::class )->get( 'gh' );
			self::assertInstanceOf( RepositoryReleaseSupport::class, $provider );
			$bridge = $container->make( ManagedReleaseSourceBridge::class );
			$this->assert_release_limit( $bridge, $provider, $updater );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}

	/** Verify the fixture entrypoint and its public registration contract. */
	public function test_fixture_declares_native_dependency_and_uses_only_public_composition_surfaces(): void {
		$root       = dirname( __DIR__ ) . '/fixtures/ran-booster-github-provider-extension';
		$entrypoint = $this->read_file_bytes( $root . '/ran-booster-github-provider-extension.php' );
		$plugin     = $this->read_file_bytes( $root . '/src/Plugin.php' );

		self::assertStringContainsString( 'Requires Plugins: ran-booster', $entrypoint );
		self::assertStringNotContainsString( 'vendor/autoload.php', $entrypoint );
		self::assertStringContainsString( "require_once dirname( __DIR__ ) . '/vendor/autoload.php';", $plugin );
		self::assertStringNotContainsString( 'wp-release-updater', $plugin );
		self::assertStringContainsString( 'supersede_github( $factory )', $plugin );
		self::assertStringNotContainsString( 'class_exists( ProviderRegistrationContext::class )', $plugin );
		self::assertStringContainsString( 'ProviderRegistrationContext $registration_context', $plugin );
		self::assertStringNotContainsString( 'RAN\\BoosterGitHubProvider\\', $plugin );
		self::assertMatchesRegularExpression(
			'/\$factory = static function \([\s\S]*?ProviderCredentialStore \$credentials,[\s\S]*?AuthenticatedWebhookDeliveryEvidenceReader \$delivery_evidence,[\s\S]*?ProviderRegistrationContext \$registration_context[\s\S]*?\): RepositoryProvider \{[\s\S]*?\$provider_class[\s\S]*?\$credentials,[\s\S]*?\$delivery_evidence,[\s\S]*?\$registration_context[\s\S]*?\);[\s\S]*?\};/',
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

		$browser = $registry->require_capability( 'gh', RepositoryBrowser::class );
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

	private function prove_external_release_limit( object $provider ): void {
		self::assertInstanceOf( RepositoryReleaseSupport::class, $provider );
		$updater = $this->release_recorder();
		$bridge  = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => self::ARTIFACT_LIMIT
		);

		$this->assert_release_limit( $bridge, $provider, $updater );
	}

	/** @param object{release_arguments: array<array-key, mixed>|null} $updater */
	private function assert_release_limit( ManagedReleaseSourceBridge $bridge, RepositoryReleaseSupport $provider, object $updater ): void {
		try {
			$bridge->list_release_candidates(
				'gh',
				$provider,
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
				'plugin',
				'RocketsAreNostalgic/example-plugin',
				'987654321',
				'github',
				'stable',
				null,
				self::ARTIFACT_LIMIT,
			),
			$updater->release_arguments
		);
	}

	private function assert_no_private_booster_imports( string $extension ): void {
		$this->assert_no_forbidden_namespace_text( $extension . '/src' );
		$this->assert_no_forbidden_namespace_text( $extension . '/vendor/rocketsarenostalgic/booster-github/src' );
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
			$source = $this->read_file_bytes( $file->getPathname() );
			foreach ( $forbidden as $namespace ) {
				self::assertStringNotContainsString( $namespace, $source, $file->getPathname() );
			}
		}
	}

	private function assert_self_update_is_provider_independent(): void {
		$bootstrap = $this->read_file_bytes( dirname( __DIR__, 2 ) . '/ran-booster.php' );
		$start     = strpos( $bootstrap, '$core_policy         = static fn' );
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
		$credentials = $this->createStub( ProviderCredentialStore::class );
		$delivery    = $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class );

		return new ProviderRegistry(
			array(),
			new ProviderSecretPolicyCatalog(),
			static fn (): ProviderCredentialStore => $credentials,
			static fn (): AuthenticatedWebhookDeliveryEvidenceReader => $delivery,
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
		foreach ( array( 'booster-github', 'updater-support' ) as $package ) {
			$this->copy_tree(
				$repository_root . '/vendor/rocketsarenostalgic/' . $package,
				$root . '/vendor/rocketsarenostalgic/' . $package
			);
		}
		$this->prefix_vendor_namespaces( $root . '/vendor/rocketsarenostalgic/booster-github/src' );
		$this->prefix_vendor_namespaces( $root . '/vendor/rocketsarenostalgic/updater-support/src' );

		$autoload = <<<'PHP'
<?php
declare(strict_types=1);

$prefixes = array(
	'RAN_Booster_GitHubProviderExtensionFixture\\PrefixedGitHubProvider\\V1\\' => __DIR__ . '/rocketsarenostalgic/booster-github/src/',
	'RAN_Booster_GitHubProviderExtensionFixture\\PrefixedUpdaterSupport\\V1\\' => __DIR__ . '/rocketsarenostalgic/updater-support/src/',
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
		$this->write_file_bytes( $root . '/vendor/autoload.php', $autoload );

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
			$source   = $this->read_file_bytes( $item->getPathname() );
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
			$this->write_file_bytes( $item->getPathname(), $prefixed );
		}
	}

	private function copy_tree( string $source, string $destination ): void {
		self::assertDirectoryExists( $source );
		$this->ensure_directory( $destination );

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $item ) {
			self::assertFalse( $item->isLink(), 'Fixture packages must not contain symlinks.' );
			$relative = substr( $item->getPathname(), strlen( $source ) + 1 );
			$target   = $destination . '/' . $relative;
			if ( $item->isDir() ) {
				$this->ensure_directory( $target );
			} else {
				self::assertTrue( copy( $item->getPathname(), $target ) );
			}
		}
	}

	private function read_file_bytes( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local source and fixture bytes.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );
		return $contents;
	}

	private function write_file_bytes( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only copied fixture files.
		self::assertSame( strlen( $contents ), file_put_contents( $path, $contents ) );
	}

	private function ensure_directory( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only private fixture directories.
		self::assertTrue( is_dir( $directory ) || mkdir( $directory, 0700, true ) );
	}

	/** Remove fixture entries without following even a dangling root link. */
	private function remove_tree( string $root ): void {
		if ( is_link( $root ) || is_file( $root ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only fixture files and links.
			unlink( $root );
			return;
		}
		if ( ! is_dir( $root ) ) {
			return;
		}
		foreach ( new \DirectoryIterator( $root ) as $item ) {
			if ( ! $item->isDot() ) {
				$this->remove_tree( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty fixture directory.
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

	/** @return object{release_arguments: array<array-key, mixed>|null} */
	private function release_recorder(): object {
		return new class() {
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
			public function with_release_source( string $source_identity, string $web_origin, callable $list_releases, callable $resolve_release, ?string $canonical_update_uri = null ): self {
				unset( $source_identity, $web_origin, $list_releases, $resolve_release, $canonical_update_uri );
				return $this;
			}
			public function releases( #[\SensitiveParameter] mixed ...$arguments ): object {
				$this->release_arguments = $arguments;

				return new class() {
					/** @return array{ok:false,code:string,value:null,retry_after:null,cleanup_status:string,rejections:null,fault:null} */
					public function list(): array {
						return array(
							'ok'             => false,
							'code'           => 'runtime_not_ready',
							'value'          => null,
							'retry_after'    => null,
							'cleanup_status' => 'not_applicable',
							'rejections'     => null,
							'fault'          => null,
						);
					}
				};
			}
		};
	}
}
