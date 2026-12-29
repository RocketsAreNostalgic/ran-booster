<?php
/**
 * Shared pure static fixture builders for Portability unit and integration tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Plugin;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\WordPressUpdaterLock;

/** Pure static factories for Portability blueprint, credential, and service test fixtures. */
final class PortabilityTestFixtures {

	/** @var array<int, array{action: BlueprintCredentialAction, target_id: ?string}> */
	public const IMPORT_DECISIONS = array(
		0 => array(
			'action'    => BlueprintCredentialAction::IMPORT,
			'target_id' => null,
		),
	);

	/** Keep fixture token prefixes split from bodies so secret scanners never treat them as live PATs. */
	public static function classic_token( bool $rotated = false ): string {
		return self::fixture_token( $rotated ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcd' : 'abcdefghijklmnopqrstuvwxyz0123456789ABCD' );
	}

	/** Keep fixture token prefixes split from suffixes so secret scanners never flag them as live PATs. */
	public static function fixture_token( string $suffix, string $prefix = 'ghp_' ): string {
		return $prefix . $suffix;
	}

	/** @return array{type: string, identifier: string} */
	public static function package_ref( string $type = 'plugin', string $identifier = 'example/example.php' ): array {
		return array(
			'type'       => $type,
			'identifier' => $identifier,
		);
	}

	/** @param array<string, mixed>|null $selection */
	public static function package(
		string $type = 'plugin',
		string $identifier = 'example/example.php',
		string $display_name = 'Example Plugin',
		string $provider = 'gh',
		string $provider_repository_id = '123',
		string $repository = 'owner/repository',
		string $branch = 'main',
		?string $subdirectory = null,
		?ManagedReleaseConfiguration $release_configuration = null,
		?array $selection = null
	): BlueprintPackage {
		return new BlueprintPackage( $type, $identifier, $display_name, $provider, $provider_repository_id, $repository, $branch, $subdirectory, $release_configuration, $selection );
	}

	/**
	 * @param array<string, mixed>                             $configuration
	 * @param list<array{type: string, identifier: string}>|null $packages
	 */
	public static function credential(
		string $provider = 'gh',
		string $label = 'Token',
		string $kind = 'classic',
		array $configuration = array(),
		#[\SensitiveParameter] string $secret = 'secret',
		?array $packages = null,
		bool $public_lookup = false
	): BlueprintCredential {
		return new BlueprintCredential( $provider, $label, $kind, $configuration, $secret, $packages ?? array( self::package_ref() ), $public_lookup );
	}

	/**
	 * @param array<string, mixed> $configuration
	 * @param array<string, mixed> $extra
	 */
	public static function save_credential(
		SecretsFile $secrets,
		string $id,
		#[\SensitiveParameter] string $secret,
		string $provider = 'gh',
		string $label = 'Portable credential',
		string $kind = 'classic',
		array $configuration = array(),
		array $extra = array()
	): void {
		$secrets->save_credential(
			$provider,
			$id,
			array(
				'label'         => $label,
				'kind'          => $kind,
				'configuration' => $configuration,
			) + $extra,
			$secret
		);
	}

	public static function managed_plugin(
		string $identifier = 'example/example.php',
		string $display_name = 'Example',
		string $repository = 'owner/repository',
		string $provider_repository_id = 'repository-id',
		string $credential_id = '',
		bool $is_private = true,
		?string $subdirectory = null,
		string $provider = 'gh',
		string $branch = 'main',
		DeploymentPolicy $deployment_policy = DeploymentPolicy::DISABLED
	): Plugin {
		$plugin = Plugin::from_wp_array( $identifier, array( 'Name' => $display_name ) );
		$plugin->set_repository( new ManagedRepository( $provider, $repository, $provider_repository_id, $branch, $is_private, $credential_id ) );
		$plugin->set_subdirectory( $subdirectory );
		$plugin->set_deployment_policy( $deployment_policy );

		return $plugin;
	}

	public static function operations_service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		DeploymentCoordinator $deployments,
		PackageRemovalGateway $removal_gateway,
		WordPressUpdaterLock $lock,
		?RepositorySourceGuard $source_guard = null
	): PackageOperationService {
		return new PackageOperationService(
			$plugins,
			$themes,
			$deployments,
			new PackageRemovalService( $plugins, $themes, $removal_gateway, null, $lock ),
			$lock,
			$source_guard
		);
	}

	public static function with_blueprint_version( string $canonical_json, int $version ): string {
		return 2 === $version ? str_replace( '"version":3', '"version":2', $canonical_json ) : $canonical_json;
	}

	public static function encode_json( mixed $value, int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Produces exact canonical/wire JSON bytes for portability fixtures outside WordPress.
		return json_encode( $value, JSON_THROW_ON_ERROR | $flags );
	}

	public static function read_bytes( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads exact local fixture bytes for storage/envelope assertions without WordPress filesystem indirection.
		return (string) file_get_contents( $path );
	}
}
