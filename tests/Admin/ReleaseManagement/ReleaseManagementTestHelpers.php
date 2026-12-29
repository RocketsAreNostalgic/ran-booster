<?php
/**
 * Shared pure one-way test helpers for Release Management admin PHPUnit suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

use Closure;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Assert;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\{ProviderCode, ProviderMetadata, ProviderRegistry, ProviderRequestFailed, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider, RepositoryReference, RepositoryReleaseArtifact, RepositoryReleaseInspection, RepositoryReleaseSupport};
use RAN\Storage\{PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Admin\ReleaseManagement\Support\{ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Support\{FakeProtocol13ReleaseBridge, StubRepositoryProvider};
use RAN\WordPress\{ManagedReleaseSourceBridge, WordPressUpdaterLock};
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use SplFileObject;
use Throwable;

/**
 * Pure one-way static helpers shared across Release Management admin test files.
 *
 * @phpstan-import-type ReleaseListCandidate from RepositoryReleaseSupport
 */
final class ReleaseManagementTestHelpers {

	/** @param callable(): void $render */
	public static function capture_output( callable $render ): string {
		ob_start();
		try {
			$render();

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public static function render_release_section( ReleaseManagementControls $controls, PackageDisplayProjection $package, string $view = '' ): string {
		return self::capture_output(
			static fn () => $controls->render_advanced_source_section( 'edit', $package->type(), '' === $view ? $package->source() : $view, $package, $package->settings_url() )
		);
	}

	/** @return array<int|string, mixed> */
	public static function parse_url_query( string $url ): array {
		$query  = \RAN\Admin\ReleaseManagement\wp_parse_url( $url, PHP_URL_QUERY );
		$parsed = array();
		\RAN\Admin\ReleaseManagement\wp_parse_str( is_string( $query ) ? $query : '', $parsed );

		return $parsed;
	}

	/** @return array<string, string> */
	public static function parse_url_query_strings( string $url ): array {
		$strings = array();
		foreach ( self::parse_url_query( $url ) as $key => $value ) {
			$strings[ (string) $key ] = is_string( $value ) ? $value : '';
		}

		return $strings;
	}

	public static function load_release_version(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
	}

	/** @return array<string, string> */
	public static function hidden_inputs_of( DOMXPath $xpath, DOMElement $form ): array {
		$fields  = $xpath->query( './/input[@type="hidden"]', $form );
		$request = array();
		if ( false !== $fields ) {
			foreach ( $fields as $field ) {
				if ( $field instanceof DOMElement ) {
					$request[ $field->getAttribute( 'name' ) ] = $field->getAttribute( 'value' );
				}
			}
		}

		return $request;
	}

	public static function write_temp_archive( string $directory, string $filename, string $contents = 'PK' ): string {
		$path = $directory . '/' . $filename;
		$file = new SplFileObject( $path, 'wb' );
		Assert::assertNotFalse( $file->fwrite( $contents ) );

		return $path;
	}

	public static function make_non_release_provider( string $code, string $label, string $locator = 'owner/example', string $repository_name = 'example', string $provider_id = 'repo-42' ): StubRepositoryProvider {
		$provider_code = ProviderCode::parse( $code );
		$descriptor    = new RepositoryDescriptor( $provider_code, $locator, $repository_name, $provider_id, false, 'main', null );

		return new StubRepositoryProvider(
			metadata: new ProviderMetadata( $provider_code, $label, 'https://' . $code . '.example.test/', 'Owner' ),
			resolve_repository: static fn (): RepositoryDescriptor => $descriptor
		);
	}

	/**
	 * Build a StubRepositoryProvider implementing RepositoryReleaseSupport for prospective release tests.
	 *
	 * @param list<ReleaseListCandidate>                     $candidates
	 * @param (callable(RepositoryLookupRequest): void)|null $on_lookup
	 */
	public static function make_release_provider(
		string $code,
		string $label,
		string $locator = 'owner/example',
		string $repository_name = 'example',
		string $provider_id = 'repo-42',
		?string $update_uri = null,
		array $candidates = array(),
		string $asset_name = 'example.zip',
		?callable $on_lookup = null
	): StubRepositoryProvider {
		$provider_code = ProviderCode::parse( $code );
		$parsed_uri    = null !== $update_uri ? \RAN\Admin\ReleaseManagement\wp_parse_url( $update_uri ) : false;
		$origin        = is_array( $parsed_uri ) && isset( $parsed_uri['scheme'], $parsed_uri['host'] )
			? $parsed_uri['scheme'] . '://' . $parsed_uri['host']
			: 'https://' . $code . '.example.test';
		$descriptor    = new RepositoryDescriptor( $provider_code, $locator, $repository_name, $provider_id, false, 'main', null );
		$lookup_hook   = null === $on_lookup ? null : Closure::fromCallable( $on_lookup );

		return new class(
			new ProviderMetadata( $provider_code, $label, $origin . '/', 'Owner' ),
			static function ( RepositoryLookupRequest $request ) use ( $descriptor, $lookup_hook ): RepositoryDescriptor {
				if ( null !== $lookup_hook ) {
					$lookup_hook( $request );
				}

				return $descriptor;
			},
			$origin,
			$provider_id,
			$update_uri,
			$candidates,
			$asset_name
		) extends StubRepositoryProvider implements RepositoryReleaseSupport {
			/**
			 * @param Closure(RepositoryLookupRequest): RepositoryDescriptor $resolve_repository
			 * @param list<array{
			 *     release_identity: string,
			 *     tag: string,
			 *     version?: ?string,
			 *     draft?: bool,
			 *     prerelease: bool,
			 *     publication_immutable: bool,
			 *     published_at: string,
			 *     details_url: string,
			 *     expected_asset_names?: list<string>,
			 *     artifact_identity?: string,
			 *     artifact_sha256?: ?string
			 * }> $candidates
			 */
			public function __construct(
				ProviderMetadata $metadata,
				Closure $resolve_repository,
				private readonly string $origin,
				private readonly string $provider_id,
				private readonly ?string $update_uri,
				private readonly array $candidates,
				private readonly string $asset_name
			) {
				parent::__construct( metadata: $metadata, resolve_repository: $resolve_repository );
			}

			public function expected_update_uri( RepositoryReference $repository ): string {
				return $this->update_uri ?? $this->origin . '/' . $repository->locator;
			}

			public function release_details_url( RepositoryReference $repository, string $tag ): string {
				return $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $tag );
			}

			public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
				unset( $repository, $conditional, $asset_binding );

				return array(
					'ok'         => true,
					'candidates' => $this->candidates,
				);
			}

			public function resolve_release( RepositoryReference $repository, string $provider_release_id, ?string $expected_tag = null ): array {
				$tag = $expected_tag ?? 'v1.2.3';
				$uri = $this->expected_update_uri( $repository );

				return array(
					'ok'                  => true,
					'repository_identity' => $this->provider_id,
					'release_identity'    => $provider_release_id,
					'tag'                 => $tag,
					'draft'               => false,
					'prerelease'          => false,
					'details_url'         => $uri . '/releases/tag/' . rawurlencode( $tag ),
					'commit_identity'     => str_repeat( 'a', 40 ),
					'artifact_filename'   => $this->asset_name,
					'artifact_identity'   => $provider_release_id,
					'artifact_size'       => 24,
					'artifact_sha256'     => str_repeat( 'a', 64 ),
					'assurance_facts'     => array(
						'provenance_verified'   => true,
						'publication_immutable' => true,
					),
					'download'            => array(
						'url'             => $uri . '/releases/download/' . rawurlencode( $tag ) . '/' . $this->asset_name,
						'allowed_origins' => array( $this->origin ),
					),
				);
			}
		};
	}

	/**
	 * Build a real NativeProspectiveReleaseFacade + ReleaseManagementControls backed by FakeProtocol13ReleaseBridge.
	 *
	 * @param list<RepositoryProvider>                                                                                                      $providers
	 * @param array<string, callable(string): RepositoryReleaseInspection>                                                                  $inspect_hooks
	 * @param array<string, callable(): array{inspection: RepositoryReleaseInspection, artifact: RepositoryReleaseArtifact, path: ?string}> $acquire_hooks
	 * @param (callable(): array{update_uri: string, version: string|null, working_copy: bool})|null                                        $connect_facts
	 * @param (callable(): bool)|null                                                                                                       $update_record
	 * @return array{facade: NativeProspectiveReleaseFacade, controls: ReleaseManagementControls}
	 */
	public static function build_prospective_controls(
		array $providers,
		WordPressCorePackageExecutor $executor,
		PluginRepository $plugins,
		ThemeRepository $themes,
		WordPressUpdaterLock $lock,
		array $inspect_hooks = array(),
		array $acquire_hooks = array(),
		?RepositorySourceGuard $source_guard = null,
		bool $destination_exists = false,
		?callable $connect_facts = null,
		?callable $update_record = null
	): array {
		$invoke = static function ( ?callable $hook, callable $on_success ): array {
			if ( null === $hook ) {
				return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'operation_failed' ), 'complete' );
			}
			try {
				return $on_success( $hook );
			} catch ( ProviderRequestFailed $failure ) {
				throw $failure;
			} catch ( Throwable $failure ) {
				return FakeProtocol13ReleaseBridge::failure_envelope( ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ), 'complete' );
			}
		};

		$resolve_hook = static fn ( array $hooks, string $code ): ?callable => $hooks[ $code ] ?? ( 'github' === $code ? ( $hooks['gh'] ?? null ) : null );
		$bridge       = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, array $context ) use ( $inspect_hooks, $invoke, $resolve_hook ): array {
				unset( $locator, $release_id, $tag, $channel );

				return $invoke(
					$resolve_hook( $inspect_hooks, $provider_code ),
					static fn ( callable $on_inspect ): array => array(
						'ok'             => true,
						'code'           => 'release_inspected',
						'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $on_inspect( $target_type ) ),
						'retry_after'    => null,
						'cleanup_status' => 'complete',
						'rejections'     => null,
						'fault'          => null,
					)
				);
			},
			acquire_override: array() === $acquire_hooks ? null : static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, ?string $expected_fingerprint, array $context ) use ( $acquire_hooks, $invoke, $resolve_hook ): array {
				unset( $target_type, $locator, $release_id, $tag, $channel, $expected_fingerprint );

				return $invoke(
					$resolve_hook( $acquire_hooks, $provider_code ),
					static function ( callable $on_acquire ) use ( $context ): array {
						$acquired = $on_acquire();

						return array(
							'ok'             => true,
							'code'           => 'release_acquired',
							'value'          => array(
								'inspection' => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $acquired['inspection'], $acquired['artifact'], $acquired['path'] ),
								'artifact'   => FakeProtocol13ReleaseBridge::wrap_artifact( $acquired['artifact'] ),
							),
							'retry_after'    => null,
							'cleanup_status' => 'retained',
							'rejections'     => null,
							'fault'          => null,
						);
					}
				);
			}
		) )->bridge();
		$registry     = new ProviderRegistry( $providers );
		$resolver     = new PackageRepositoryRequestResolver( $registry );
		$reader       = new ProspectiveReleaseCandidateReader( $resolver, $registry, $bridge );
		$facade       = new NativeProspectiveReleaseFacade(
			$resolver,
			$executor,
			$plugins,
			$themes,
			$lock,
			$registry,
			can_manage: static fn (): bool => true,
			current_user_id: static fn (): int => 7,
			source_guard: $source_guard,
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => $destination_exists,
			connect_facts: $connect_facts,
			update_record: $update_record,
			release_bridge: $bridge
		);

		return array(
			'facade'   => $facade,
			'controls' => new ReleaseManagementControls(
				new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() ),
				$facade,
				array( $reader, 'read' )
			),
		);
	}
}
