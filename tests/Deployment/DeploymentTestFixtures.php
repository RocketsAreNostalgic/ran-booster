<?php
/**
 * Shared one-way test fixture builders for Deployment test suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Assert;
use RAN\{ManagedRepository, PackageSource, Plugin};
use RAN\Deployment\DeploymentPolicy;
use ZipArchive;

/** Pure one-way fixture factories reused across Deployment lifecycle, lock, and rollback tests. */
final class DeploymentTestFixtures {

	public const string FIXED_UUID = '11111111-1111-4111-8111-111111111111';

	/** @return array{provider: string, provider_repository_id: string, repository: string, branch: string, private: int, credential_id: ?string, subdirectory: ?string, deployment_policy: string, source: string, source_revision: int} */
	public static function management_row(
		string $provider,
		string $repo_id,
		string $repository,
		string $branch = 'main',
		int $is_private = 0,
		?string $credential_id = null,
		?string $subdirectory = null,
		DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC,
		string $source = 'branch',
		int $source_revision = 1
	): array {
		return array(
			'provider'               => $provider,
			'provider_repository_id' => $repo_id,
			'repository'             => $repository,
			'branch'                 => $branch,
			'private'                => $is_private,
			'credential_id'          => $credential_id,
			'subdirectory'           => $subdirectory,
			'deployment_policy'      => $policy->value,
			'source'                 => $source,
			'source_revision'        => $source_revision,
		);
	}

	public static function managed_plugin(
		string $slug,
		string $version = '1.0.0',
		string $branch = 'main',
		DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC,
		?string $adoption_token = null,
		?string $subdirectory = null,
		int $source_revision = 1
	): Plugin {
		$repo_id = 'R_' . $slug;
		$plugin  = Plugin::from_wp_array(
			$slug . '/' . $slug . '.php',
			array(
				'Name'    => ucfirst( $slug ),
				'Version' => $version,
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/' . $slug, $repo_id, $branch ) );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_subdirectory( $subdirectory );
		$plugin->set_source( PackageSource::BRANCH, $source_revision );
		$plugin->set_adoption_token( $adoption_token ?? 'gh:' . $repo_id . ':' . self::FIXED_UUID );

		return $plugin;
	}

	public static function write_zip( string $path, string $entry, string $contents ): string {
		$zip = new ZipArchive();
		Assert::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( $entry, $contents );
		Assert::assertTrue( $zip->close() );

		return $path;
	}

	public static function write_wp_admin_file_stub( string $abspath ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Empty wp-admin/includes/file.php stub for preflight require_once.
		Assert::assertNotFalse( file_put_contents( $abspath . 'wp-admin/includes/file.php', "<?php\n" ) );
	}
}
