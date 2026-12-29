<?php
/**
 * Shared fixture builders for WebhookManagement admin, readiness, display, and controller tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use PHPUnit\Framework\MockObject\Stub;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Webhook\WebhookStateStore;

/**
 * Reusable package, credential, webhook profile, state store, and global-policy builders.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
trait WebhookManagementFixtures {

	protected const array CAPS_FULL      = array(
		'manage_options'   => true,
		'activate_plugins' => true,
	);
	protected const array CAPS_READ_ONLY = array(
		'manage_options'   => true,
		'activate_plugins' => false,
	);

	protected function package_stub(
		string $identifier,
		string $repository,
		string $repository_id,
		string $credential_id,
		PackageSource $source = PackageSource::BRANCH,
		DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC
	): Package&Stub {
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( 'gh', $repository, '' === $repository_id ? 'placeholder-id' : $repository_id, 'main', '' !== $credential_id, '' === $credential_id ? null : $credential_id )
		);
		$package->method( 'get_provider_repository_id' )->willReturn( '' === $repository_id ? null : $repository_id );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		return $package;
	}

	/**
	 * @param list<Package> $plugins
	 * @param list<Package> $themes
	 * @return array{plugin_repo: PluginRepository&Stub, theme_repo: ThemeRepository&Stub}
	 */
	protected function package_repositories( array $plugins = array(), array $themes = array(), bool $plugins_readable = true ): array {
		$plugin_repo = $this->createStub( PluginRepository::class );
		if ( $plugins_readable ) {
			$plugin_repo->method( 'all_deployment_plugins' )->willReturn( $plugins );
		} else {
			$plugin_repo->method( 'all_deployment_plugins' )->willThrowException( new \RuntimeException( 'Packages unreadable.' ) );
		}
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( $themes );

		return array(
			'plugin_repo' => $plugin_repo,
			'theme_repo'  => $theme_repo,
		);
	}

	/**
	 * @param 'file'|'constant' $source
	 * @return CredentialProfile
	 */
	public static function credential_profile( string $id, string $label, string $source = 'file', bool $immutable = false ): array {
		return array(
			'id'            => $id,
			'provider'      => 'gh',
			'label'         => $label,
			'kind'          => 'fine_grained',
			'configuration' => array(),
			'source'        => $source,
			'immutable'     => $immutable || 'constant' === $source,
			'configured'    => true,
			'self_destruct' => false,
			'destroy_on'    => null,
		);
	}

	/** @return array<string, mixed> */
	public static function webhook_profile_entry(
		string $label,
		string $scope = 'repository',
		string $target = 'owner/repo',
		?string $authority_id = '101',
		string $source = 'file',
		bool $immutable = false,
		?string $origin = null
	): array {
		$profile = array(
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'source'     => $source,
			'immutable'  => $immutable,
			'configured' => true,
		);
		if ( null !== $authority_id ) {
			$profile['authority_id'] = $authority_id;
		}
		if ( null !== $origin ) {
			$profile['origin'] = $origin;
		}

		return $profile;
	}

	/** @return array<string, mixed> */
	protected static function state_row(
		?string $last_verified_at = null,
		?string $last_verified_secret_id = null,
		?string $created_secret_id = null,
		?int $created_secret_revision = null
	): array {
		return array(
			'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
			'last_verified_at'        => $last_verified_at,
			'last_verified_secret_id' => $last_verified_secret_id,
			'created_secret_id'       => $created_secret_id,
			'created_secret_revision' => $created_secret_revision,
		);
	}

	/** @return array<string, array<string, mixed>> */
	protected static function state_rows(
		?string $last_verified_at = null,
		?string $last_verified_secret_id = null,
		?string $created_secret_id = null,
		?int $created_secret_revision = null,
		string $key = 'gh:101'
	): array {
		return array( $key => self::state_row( $last_verified_at, $last_verified_secret_id, $created_secret_id, $created_secret_revision ) );
	}

	/** @param array{exists: bool, value: mixed} $storage */
	protected static function memory_state_store( array &$storage ): WebhookStateStore {
		return new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage['exists'] = true;
				$storage['value']  = $replacement;
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
	}

	/** @param array<string, array<string, mixed>> $state_rows */
	protected static function state_store_from_rows( array $state_rows = array() ): WebhookStateStore {
		$storage = array(
			'exists' => array() !== $state_rows,
			'value'  => $state_rows,
		);

		return self::memory_state_store( $storage );
	}

	/**
	 * @param array<string, CredentialProfile>    $credentials
	 * @param array<string, array<string, mixed>> $webhook_profiles
	 */
	protected function secrets_file_stub(
		array $credentials = array(),
		array $webhook_profiles = array(),
		?SecretsStorageUnavailable $storage_failure = null,
		bool $webhook_profiles_throw = false
	): SecretsFile&Stub {
		$secrets = $this->createStub( SecretsFile::class );
		if ( null !== $storage_failure ) {
			$secrets->method( 'assert_managed_storage_ready' )->willThrowException( $storage_failure );
		}
		$secrets->method( 'credential_profiles' )->willReturn( $credentials );
		if ( $webhook_profiles_throw ) {
			$secrets->method( 'webhook_profiles' )->willThrowException(
				new SecretsStorageUnavailable( 'Orphaned site key.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED )
			);
		} else {
			$secrets->method( 'webhook_profiles' )->willReturn( $webhook_profiles );
		}

		return $secrets;
	}

	protected function provisioner_stub( ?SecretsStorageProvisioningResult $status ): ?SecretsStorageProvisioner {
		if ( null === $status ) {
			return null;
		}
		$provisioner = $this->createStub( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( $status );

		return $provisioner;
	}

	/**
	 * Run a callback with temporary `$GLOBALS['ran_booster_*']` overrides and restore prior values afterward.
	 *
	 * @param array<string, mixed> $overrides
	 * @param callable(): void     $callback
	 */
	protected static function with_globals( array $overrides, callable $callback ): void {
		$previous = array();
		$existed  = array();
		foreach ( $overrides as $key => $value ) {
			$suffix                              = str_starts_with( $key, 'ran_booster_' ) ? substr( $key, 12 ) : $key;
			$existed[ $suffix ]                  = array_key_exists( 'ran_booster_' . $suffix, $GLOBALS );
			$previous[ $suffix ]                 = $GLOBALS[ 'ran_booster_' . $suffix ] ?? null;
			$GLOBALS[ 'ran_booster_' . $suffix ] = $value;
		}
		try {
			$callback();
		} finally {
			foreach ( $existed as $suffix => $was_present ) {
				if ( $was_present ) {
					$GLOBALS[ 'ran_booster_' . $suffix ] = $previous[ $suffix ];
				} else {
					unset( $GLOBALS[ 'ran_booster_' . $suffix ] );
				}
			}
		}
	}
}
