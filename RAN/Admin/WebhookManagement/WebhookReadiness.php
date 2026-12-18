<?php
/**
 * Evaluates local site/repository webhook readiness and credential-gated profile choices.
 *
 * @package RAN\Booster
 */

declare( strict_types = 1 );

namespace RAN\Admin\WebhookManagement;

use RAN\Webhook\WebhookStateStore;
use Closure;
use RAN\Admin\AdminRoutes;
use RAN\Secrets\CredentialAuthority;
use RAN\Deployment\PackageMutationGuard;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use Throwable;

/**
 * Evaluates local site/repository readiness, credential choices, signing-secret
 * choices, and package credential preselection for Core webhook management.
 *
 * @internal Core webhook management readiness and target projection.
 * @phpstan-import-type WebhookStateRecord from WebhookStateStore
 * @phpstan-type RepositoryReadiness array{
 *   provider_code: string,
 *   repository_id: ?string,
 *   repository: string,
 *   label: string,
 *   package_references: list<string>,
 *   credential_ids: list<string>,
 *   deployment_policies: array{automatic: int, manual: int, disabled: int},
 *   status: string,
 *   reason_codes: list<string>,
 *   local_secret_coverage: string,
 *   last_verified_at: ?string,
 *   last_verified_secret_id: ?string,
 *   created_secret_id: ?string,
 *   verified: bool,
 *   eligible: bool
 * }
 * @phpstan-type ReadinessProjection array{
 *   site: array{status: string, reason_codes: list<string>, callback_url: string, storage_state?: string},
 *   repositories: list<RepositoryReadiness>,
 *   conflicting_repository_keys?: list<string>
 * }
 * @phpstan-type WebhookTarget array{
 *   provider_code: string,
 *   repository_id: string,
 *   repository: string,
 *   label: string,
 *   package_references: list<string>,
 *   deployment_policies: array{automatic: int, manual: int, disabled: int},
 *   endpoint: string,
 *   preselected_credential_id: ?string
 * }
 */
final class WebhookReadiness {
	public const READY   = 'ready';
	public const BLOCKED = 'blocked';

	public const STORAGE_READY           = 'ready';
	public const STORAGE_SETUP_AVAILABLE = 'setup_available';
	public const STORAGE_NOT_CONFIGURED  = 'not_configured';
	public const STORAGE_UNAVAILABLE     = 'unavailable';

	public const SECRET_REPOSITORY = 'repository';
	public const SECRET_SHARED     = 'shared';
	public const SECRET_NONE       = 'none';
	public const SECRET_UNKNOWN    = 'unknown';

	/** @var Closure(): bool */
	private Closure $can_manage;

	/** @var Closure(string): string */
	private Closure $endpoint;

	/**
	 * @param callable(): bool|null        $can_manage
	 * @param callable(string): string|null $endpoint
	 */
	public function __construct(
		private readonly PluginRepository $plugins,
		private readonly ThemeRepository $themes,
		private readonly SecretsFile $secrets,
		private readonly Database $database,
		?callable $can_manage = null,
		?callable $endpoint = null,
		private readonly ?WebhookStateStore $state = null,
		private readonly ?SecretsStorageProvisioner $secrets_storage = null
	) {
		$this->can_manage = null === $can_manage
			? static fn (): bool => current_user_can( 'manage_options' )
			: Closure::fromCallable( $can_manage );
		$this->endpoint   = null === $endpoint
			? static fn ( string $provider_code ): string => rest_url( 'ran-booster/v1/webhooks/' . rawurlencode( $provider_code ) )
			: Closure::fromCallable( $endpoint );
	}

	/** @return ReadinessProjection */
	public function evaluate( string $provider, ?string $callback_url = null ): array {
		$provider_code = ProviderCode::parse( $provider )->value;
		$callback_url  = $callback_url ?? ( $this->endpoint )( $provider_code );

		if ( ! ( $this->can_manage )() ) {
			return array(
				'site'         => array(
					'status'       => self::BLOCKED,
					'reason_codes' => array( 'managed_packages_unavailable' ),
					'callback_url' => $callback_url,
				),
				'repositories' => array(),
			);
		}

		$site_reasons   = array();
		$database_ready = true;
		try {
			$this->database->require_ready();
		} catch ( Throwable ) {
			$database_ready = false;
			$site_reasons[] = 'database_unavailable';
		}

		$storage  = $this->inspect_storage( $provider_code );
		$profiles = $storage['profiles'];
		if ( self::STORAGE_UNAVAILABLE === $storage['state'] ) {
			$site_reasons[] = 'secrets_storage_unavailable';
		} elseif ( self::STORAGE_NOT_CONFIGURED === $storage['state'] ) {
			$site_reasons[] = 'secrets_storage_not_configured';
		}

		if ( ! $this->is_structurally_public_https( $callback_url, $provider_code ) ) {
			$site_reasons[] = 'callback_requires_public_https';
		}

		$repositories                = array();
		$conflicting_repository_keys = array();
		if ( $database_ready ) {
			try {
				$repositories = $this->repository_readiness( $provider_code, $site_reasons, $profiles, $conflicting_repository_keys );
			} catch ( Throwable ) {
				$site_reasons[] = 'managed_packages_unavailable';
			}
		}

		return array(
			'site'                        => array(
				'status'        => array() === $site_reasons ? self::READY : self::BLOCKED,
				'reason_codes'  => $site_reasons,
				'callback_url'  => $callback_url,
				'storage_state' => $storage['state'],
			),
			'repositories'                => $repositories,
			'conflicting_repository_keys' => $conflicting_repository_keys,
		);
	}

	/** @return WebhookTarget|null */
	public function target( string $provider_code, string $repository_id, bool $allow_release_only = false ): ?array {
		$provider_code = ProviderCode::parse( $provider_code )->value;
		if ( ! $this->valid_repository_id( $repository_id ) ) {
			return null;
		}

		$readiness = $this->evaluate( $provider_code );
		if ( self::READY !== $readiness['site']['status'] ) {
			return null;
		}

		foreach ( $readiness['repositories'] as $repository ) {
			if ( null !== $repository['repository_id']
				&& hash_equals( $repository_id, $repository['repository_id'] )
				&& $repository['eligible'] ) {
				return array(
					'provider_code'             => $provider_code,
					'repository_id'             => $repository_id,
					'repository'                => $repository['repository'],
					'label'                     => $repository['label'],
					'package_references'        => $repository['package_references'],
					'deployment_policies'       => $repository['deployment_policies'],
					'endpoint'                  => $readiness['site']['callback_url'],
					'preselected_credential_id' => $this->preselected_credential_id(
						$provider_code,
						$repository['credential_ids']
					),
				);
			}
		}

		if ( ! $allow_release_only ) {
			return null;
		}

		return $this->release_only_target( $provider_code, $repository_id, $readiness['site']['callback_url'] );
	}

	/** Classify local encrypted credential storage into ready, auto-provisionable, unconfigured, or unavailable. */
	public function storage_state( string $provider_code ): string {
		return $this->inspect_storage( ProviderCode::parse( $provider_code )->value )['state'];
	}

	/** Evaluate local webhook-secret coverage for one managed repository regardless of package source. */
	public function repository_secret_coverage( string $provider_code, string $repository, ?string $repository_id ): string {
		$provider_code = ProviderCode::parse( $provider_code )->value;
		if ( ! ( $this->can_manage )() ) {
			return self::SECRET_UNKNOWN;
		}

		$storage = $this->inspect_storage( $provider_code );
		if ( null === $storage['profiles'] ) {
			return self::SECRET_UNKNOWN;
		}

		return self::local_secret_coverage( $repository, $repository_id, $storage['profiles'] );
	}

	/**
	 * Return eligible credential choices for webhook management, admitting mutable
	 * file-backed credentials when storage is ready and the configured deployment-constant
	 * credential across both setup-available and ready storage.
	 *
	 * @return list<array{id:string,label:string,kind:string,destroy_on:?string}>
	 */
	public function credential_choices( string $provider_code ): array {
		$provider_code = ProviderCode::parse( $provider_code )->value;
		if ( ! $this->can_manage_credentials() || ! $this->database_ready() ) {
			return array();
		}
		$storage_state = $this->storage_state( $provider_code );
		if ( ! in_array( $storage_state, array( self::STORAGE_READY, self::STORAGE_SETUP_AVAILABLE ), true ) ) {
			return array();
		}

		try {
			$choices = array();
			foreach ( $this->secrets->credential_profiles( $provider_code ) as $profile_id => $profile ) {
				if ( ! $this->credential_profile_eligible( $profile_id, $profile, $storage_state )
					|| ! is_string( $profile['id'] ?? null )
					|| ! is_string( $profile['label'] ?? null )
					|| ! is_string( $profile['kind'] ?? null ) ) {
					continue;
				}
				$choices[] = array(
					'id'         => $profile['id'],
					'label'      => $profile['label'],
					'kind'       => $profile['kind'],
					'destroy_on' => is_string( $profile['destroy_on'] ?? null ) ? $profile['destroy_on'] : null,
				);
			}

			return $choices;
		} catch ( Throwable ) {
			return array();
		}
	}

	/** Verify whether a credential profile ID can authorize webhook lifecycle operations. */
	public function credential_profile_available( string $provider_code, string $credential_id ): bool {
		$provider_code = ProviderCode::parse( $provider_code )->value;
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $credential_id ) ) {
			return false;
		}
		$storage_state = $this->storage_state( $provider_code );
		if ( ! in_array( $storage_state, array( self::STORAGE_READY, self::STORAGE_SETUP_AVAILABLE ), true ) ) {
			return false;
		}

		try {
			$profile = $this->secrets->credential_profiles( $provider_code )[ $credential_id ] ?? null;

			return is_array( $profile ) && $this->credential_profile_eligible( $credential_id, $profile, $storage_state );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Admit mutable file-backed profiles only once storage is ready, and keep the
	 * configured deployment-constant profile eligible across setup-available and ready
	 * storage so first-save retries, validation, and removal keep working.
	 *
	 * @param array<string, mixed> $profile
	 */
	private function credential_profile_eligible( string $profile_id, array $profile, string $storage_state ): bool {
		if ( false === ( $profile['configured'] ?? true ) ) {
			return false;
		}
		if ( self::STORAGE_READY === $storage_state
			&& 'file' === ( $profile['source'] ?? null )
			&& empty( $profile['immutable'] ) ) {
			return true;
		}

		return in_array( $storage_state, array( self::STORAGE_READY, self::STORAGE_SETUP_AVAILABLE ), true )
			&& 'constant' === ( $profile['source'] ?? null )
			&& SecretsFile::CONSTANT_PROFILE === $profile_id
			&& SecretsFile::CONSTANT_PROFILE === ( $profile['id'] ?? $profile_id );
	}

	/** @return list<array{id:string,label:string,scope:string}> */
	public function webhook_profile_choices( string $provider_code, string $repository_id ): array {
		$provider_code = ProviderCode::parse( $provider_code )->value;
		if ( ! $this->can_manage_credentials() || ! $this->managed_storage_available() || ! $this->valid_repository_id( $repository_id ) ) {
			return array();
		}

		$target = $this->target( $provider_code, $repository_id );
		if ( null === $target ) {
			return array();
		}

		try {
			$choices = array();
			foreach ( $this->secrets->webhook_profiles( $provider_code ) as $profile_id => $profile ) {
				if ( ! is_string( $profile_id )
					|| ! $this->valid_mutable_webhook_profile_id( $profile_id )
					|| ! is_array( $profile )
					|| 'file' !== ( $profile['source'] ?? null )
					|| ! empty( $profile['immutable'] )
					|| ! self::applies_to( $target['repository_id'], $target['repository'], $profile )
					|| ! is_string( $profile['label'] ?? null ) ) {
					continue;
				}
				$choices[] = array(
					'id'    => $profile_id,
					'label' => $profile['label'],
					'scope' => (string) $profile['scope'],
				);
			}

			return $choices;
		} catch ( Throwable ) {
			return array();
		}
	}

	/**
	 * Resolve a selected mutable signing secret and its secret material for upsert.
	 *
	 * @return array{id:string,revision:int,created_by_booster:bool,secret:string}|null
	 */
	public function resolve_webhook_secret( string $provider_code, string $repository_id, string $repository, string $profile_id ): ?array {
		$provider_code = ProviderCode::parse( $provider_code )->value;
		if ( ! $this->valid_mutable_webhook_profile_id( $profile_id ) ) {
			return null;
		}

		try {
			$material = $this->secrets->webhook_materials( $provider_code )[ $profile_id ] ?? null;
			if ( ! is_array( $material )
				|| 'file' !== ( $material['source'] ?? null )
				|| ! empty( $material['immutable'] )
				|| ! is_string( $material['secret'] ?? null )
				|| '' === $material['secret']
				|| ! self::applies_to( $repository_id, $repository, $material ) ) {
				return null;
			}

			$revision = (int) ( $material['revision'] ?? 1 );
			if ( $revision < 1 ) {
				return null;
			}

			return array(
				'id'                 => $profile_id,
				'revision'           => $revision,
				'created_by_booster' => 'assisted' === ( $material['origin'] ?? 'manual' ) && 'repository' === ( $material['scope'] ?? null ),
				'secret'             => $material['secret'],
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The callback URL alone decides whether a provider can reach this site; the
	 * environment type never does. Accepts pretty permalinks, WordPress plain
	 * `?rest_route=` permalinks for this provider's exact webhook route, and
	 * explicit non-default HTTPS ports (#1129).
	 */
	public function is_structurally_public_https( string $callback_url, string $provider_code ): bool {
		$parts = wp_parse_url( $callback_url );

		if ( ! is_array( $parts )
			|| 'https' !== ( $parts['scheme'] ?? null )
			|| ! is_string( $parts['host'] ?? null )
			|| '' === $parts['host']
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['fragment'] ) ) {
			return false;
		}

		if ( isset( $parts['port'] ) && ( ! is_int( $parts['port'] ) || 1 > $parts['port'] || 65535 < $parts['port'] ) ) {
			return false;
		}

		if ( isset( $parts['query'] ) ) {
			if ( ! is_string( $parts['query'] ) || '' === $parts['query'] || 1 === preg_match( '/[\x00-\x1F\x7F]/', $parts['query'] ) ) {
				return false;
			}
			parse_str( $parts['query'], $query );
			$expected_route = '/ran-booster/v1/webhooks/' . rawurlencode( ProviderCode::parse( $provider_code )->value );
			if ( array( 'rest_route' ) !== array_keys( $query )
				|| ! is_string( $query['rest_route'] )
				|| ! hash_equals( $expected_route, $query['rest_route'] ) ) {
				return false;
			}
		}

		$host    = rtrim( strtolower( $parts['host'] ), '.' );
		$ip_host = trim( $host, '[]' );

		return ! in_array( $ip_host, array( 'localhost', '::1' ), true )
			&& ! str_ends_with( $host, '.local' )
			&& ! str_ends_with( $host, '.localhost' )
			&& ! str_ends_with( $host, '.test' )
			&& ( ! filter_var( $ip_host, FILTER_VALIDATE_IP ) || false !== filter_var( $ip_host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
	}

	/** @return array{state: string, profiles: ?array<string, array<string, mixed>>} */
	private function inspect_storage( string $provider_code ): array {
		$state = self::STORAGE_READY;
		try {
			$this->secrets->assert_managed_storage_ready();
		} catch ( SecretsStorageUnavailable $failure ) {
			if ( SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED !== $failure->reason() ) {
				return array(
					'state'    => self::STORAGE_UNAVAILABLE,
					'profiles' => null,
				);
			}
			$state = $this->unconfigured_storage_state();
			if ( self::STORAGE_UNAVAILABLE === $state ) {
				return array(
					'state'    => self::STORAGE_UNAVAILABLE,
					'profiles' => null,
				);
			}
		} catch ( Throwable ) {
			return array(
				'state'    => self::STORAGE_UNAVAILABLE,
				'profiles' => null,
			);
		}

		try {
			return array(
				'state'    => $state,
				'profiles' => $this->secrets->webhook_profiles( $provider_code ),
			);
		} catch ( Throwable ) {
			return array(
				'state'    => self::STORAGE_UNAVAILABLE,
				'profiles' => null,
			);
		}
	}

	private function unconfigured_storage_state(): string {
		try {
			$status = ( $this->secrets_storage ?? new SecretsStorageProvisioner( secrets: $this->secrets ) )
				->status();
		} catch ( Throwable ) {
			return self::STORAGE_NOT_CONFIGURED;
		}

		// Any explicitly configured but invalid/broken path stays unavailable for Settings recovery.
		if ( 'configured_path_invalid' === $status->code()
			|| SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION === $status->status()
		) {
			return self::STORAGE_UNAVAILABLE;
		}

		if ( ! PackageMutationGuard::file_mods_disabled() && $status->can_provision_automatically() ) {
			return self::STORAGE_SETUP_AVAILABLE;
		}

		return self::STORAGE_NOT_CONFIGURED;
	}

	private function database_ready(): bool {
		try {
			$this->database->require_ready();

			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	private function managed_storage_available(): bool {
		if ( ! $this->database_ready() ) {
			return false;
		}

		try {
			$this->secrets->assert_managed_storage_ready();

			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	private function can_manage_credentials(): bool {
		return ( $this->can_manage )() && CredentialAuthority::held();
	}

	/**
	 * Preselect the package credential only when the provider has a single
	 * eligible management credential profile and the repository's packages
	 * reference it. Leave the choice unselected when multiple eligible
	 * credentials exist so separate download and webhook tokens do not
	 * preselect a read-only package token.
	 *
	 * @param list<string> $credential_ids
	 */
	private function preselected_credential_id( string $provider_code, array $credential_ids ): ?string {
		$eligible = $this->credential_choices( $provider_code );
		if ( 1 !== count( $eligible ) ) {
			return null;
		}
		$distinct = array_values(
			array_unique(
				array_filter(
					array_map( 'trim', $credential_ids ),
					static fn ( string $id ): bool => '' !== $id
				)
			)
		);
		if ( 1 !== count( $distinct ) ) {
			return null;
		}

		return hash_equals( $eligible[0]['id'], $distinct[0] )
			&& $this->credential_profile_available( $provider_code, $distinct[0] )
			? $distinct[0]
			: null;
	}

	/**
	 * @param list<string>                             $site_reasons
	 * @param array<string, array<string, mixed>>|null $profiles
	 * @param list<string>                             $conflicting_repository_keys
	 * @return list<RepositoryReadiness>
	 */
	private function repository_readiness( string $provider, array $site_reasons, ?array $profiles, array &$conflicting_repository_keys = array() ): array {
		$repositories = array();
		$packages     = array_values(
			array_filter(
				array_merge( $this->plugins->all_deployment_plugins(), $this->themes->all_deployment_themes() ),
				static fn ( mixed $package ): bool => $package instanceof Package && $provider === $package->get_provider_code()
			)
		);
		// All package sources contribute identities, as on the Repositories list.
		$conflicting_keys = array();
		foreach ( array_keys( self::identity_conflicts( $packages ) ) as $index ) {
			$conflicting_keys[ self::repository_key( (string) $packages[ $index ]->get_repository() ) ] = true;
		}
		$conflicting_repository_keys = array_keys( $conflicting_keys );
		foreach ( $packages as $package ) {
			$repository    = (string) $package->get_repository();
			$key           = self::repository_key( $repository );
			$repository_id = $package->get_provider_repository_id();
			$repository_id = is_string( $repository_id ) && $this->valid_repository_id( $repository_id ) ? $repository_id : null;
			if ( PackageSource::BRANCH !== $package->get_source() ) {
				continue;
			}

			$entry = $repositories[ $key ] ?? array(
				'repository'       => $repository,
				'packages'         => array(),
				'repository_id'    => null,
				'missing_identity' => false,
				'credential_ids'   => array(),
				'automatic'        => 0,
				'manual'           => 0,
				'disabled'         => 0,
			);
			// Prefer less padding and break ties by byte order, keeping a saved locator.
			$length_order = strlen( $repository ) <=> strlen( $entry['repository'] );
			if ( 0 > $length_order || ( 0 === $length_order && 0 > strcmp( $repository, $entry['repository'] ) ) ) {
				$entry['repository'] = $repository;
			}
			$entry['repository_id']  ??= $repository_id;
			$entry['missing_identity'] = $entry['missing_identity'] || null === $repository_id;
			$entry['packages'][]       = (string) $package->get_identifier();
			$credential_id             = trim( $package->get_credential_id() );
			if ( '' !== $credential_id ) {
				$entry['credential_ids'][] = $credential_id;
			}
			++$entry[ $package->get_deployment_policy()->value ];
			$repositories[ $key ] = $entry;
		}

		ksort( $repositories, SORT_NATURAL | SORT_FLAG_CASE );
		$states               = $this->read_webhook_states();
		$credential_authority = $this->can_manage_credentials();
		$readiness            = array();
		foreach ( $repositories as $key => $entry ) {
			$reasons       = array();
			$repository_id = $entry['repository_id'];
			if ( isset( $conflicting_keys[ $key ] ) || ( null !== $repository_id && $entry['missing_identity'] ) ) {
				$reasons[]     = 'repository_identity_conflict';
				$repository_id = null;
			} elseif ( null === $repository_id ) {
				$reasons[] = 'repository_identity_unavailable';
			}

			sort( $entry['packages'], SORT_STRING );
			$eligible                = array() === $site_reasons && array() === $reasons;
			$coverage                = self::local_secret_coverage( $entry['repository'], $repository_id, $profiles );
			$record                  = null !== $repository_id ? ( $states[ WebhookStateStore::key( $provider, $repository_id ) ] ?? null ) : null;
			$last_verified_at        = is_array( $record ) ? $record['last_verified_at'] : null;
			$last_verified_secret_id = $credential_authority && is_array( $record ) ? $record['last_verified_secret_id'] : null;
			$created_secret_id       = $credential_authority && is_array( $record ) ? $record['created_secret_id'] : null;
			$readiness[]             = array(
				'provider_code'           => $provider,
				'repository_id'           => $repository_id,
				'repository'              => $entry['repository'],
				'label'                   => $entry['repository'],
				'package_references'      => $entry['packages'],
				'credential_ids'          => $credential_authority ? $entry['credential_ids'] : array(),
				'deployment_policies'     => array(
					'automatic' => $entry['automatic'],
					'manual'    => $entry['manual'],
					'disabled'  => $entry['disabled'],
				),
				'status'                  => $eligible ? self::READY : self::BLOCKED,
				'reason_codes'            => $reasons,
				'local_secret_coverage'   => $coverage,
				'last_verified_at'        => $last_verified_at,
				'last_verified_secret_id' => $last_verified_secret_id,
				'created_secret_id'       => $created_secret_id,
				'verified'                => self::is_repository_verified( $coverage, $last_verified_at ),
				'eligible'                => $eligible,
			);
		}

		return $readiness;
	}

	/**
	 * Resolve a Releases-only repository target for webhook removal after
	 * confirming unambiguous provider identity across all packages sharing it.
	 *
	 * @return WebhookTarget|null
	 */
	private function release_only_target( string $provider_code, string $repository_id, string $callback_url ): ?array {
		try {
			$packages = array_values(
				array_filter(
					array_merge( $this->plugins->all_deployment_plugins(), $this->themes->all_deployment_themes() ),
					static fn ( mixed $package ): bool => $package instanceof Package && $provider_code === $package->get_provider_code()
				)
			);
		} catch ( Throwable ) {
			return null;
		}

		$conflicting_keys = array();
		foreach ( array_keys( self::identity_conflicts( $packages ) ) as $index ) {
			$conflicting_keys[ self::repository_key( (string) $packages[ $index ]->get_repository() ) ] = true;
		}

		$matched_key = null;
		foreach ( $packages as $package ) {
			$package_id = $package->get_provider_repository_id();
			if ( is_string( $package_id ) && $this->valid_repository_id( $package_id ) && hash_equals( $repository_id, $package_id ) ) {
				$key = self::repository_key( (string) $package->get_repository() );
				if ( '' === $key || isset( $conflicting_keys[ $key ] ) ) {
					return null;
				}
				if ( null !== $matched_key && $matched_key !== $key ) {
					return null;
				}
				$matched_key = $key;
			}
		}
		if ( null === $matched_key ) {
			return null;
		}

		$repository     = null;
		$references     = array();
		$credential_ids = array();
		$policies       = array(
			'automatic' => 0,
			'manual'    => 0,
			'disabled'  => 0,
		);
		foreach ( $packages as $package ) {
			$locator = (string) $package->get_repository();
			if ( self::repository_key( $locator ) !== $matched_key ) {
				continue;
			}
			// Branch repositories are adjudicated exclusively by evaluate().
			if ( PackageSource::BRANCH === $package->get_source() ) {
				return null;
			}
			$package_id = $package->get_provider_repository_id();
			if ( ! is_string( $package_id ) || ! $this->valid_repository_id( $package_id ) || ! hash_equals( $repository_id, $package_id ) ) {
				return null;
			}
			if ( null === $repository ) {
				$repository = $locator;
			} else {
				$length_order = strlen( $locator ) <=> strlen( $repository );
				if ( 0 > $length_order || ( 0 === $length_order && 0 > strcmp( $locator, $repository ) ) ) {
					$repository = $locator;
				}
			}
			$references[]  = (string) $package->get_identifier();
			$credential_id = trim( $package->get_credential_id() );
			if ( '' !== $credential_id ) {
				$credential_ids[] = $credential_id;
			}
			++$policies[ $package->get_deployment_policy()->value ];
		}
		if ( null === $repository || array() === $references ) {
			return null;
		}
		sort( $references, SORT_STRING );

		return array(
			'provider_code'             => $provider_code,
			'repository_id'             => $repository_id,
			'repository'                => $repository,
			'label'                     => $repository,
			'package_references'        => $references,
			'deployment_policies'       => $policies,
			'endpoint'                  => $callback_url,
			'preselected_credential_id' => $this->preselected_credential_id( $provider_code, $credential_ids ),
		);
	}

	/**
	 * Option B verified count rule: a Branch repository counts as verified only
	 * when it has both a readable signing secret and a recorded signed delivery
	 * timestamp (`last_verified_at`), with no expiry or age rule.
	 */
	public static function is_repository_verified( string $local_secret_coverage, ?string $last_verified_at ): bool {
		return in_array( $local_secret_coverage, array( self::SECRET_REPOSITORY, self::SECRET_SHARED ), true )
			&& null !== $last_verified_at
			&& '' !== trim( $last_verified_at );
	}

	/**
	 * Shared Push-to-Deploy readiness disclosure roll-up for a connection page.
	 * Checks only push-blocking rows in order: webhook receiver, webhook secrets,
	 * then a verified webhook on each Branch repository.
	 *
	 * @return array{state: string, summary: string, badge: string, badge_intent: string, open: bool, verified_label: string}
	 */
	public static function push_readiness_summary(
		bool $provider_capable,
		bool $site_ready,
		bool $storage_unavailable,
		int $ready_secret_count,
		bool $secrets_over_limit,
		int $branch_repository_count,
		int $verified_branch_repository_count
	): array {
		$verified_label = 0 >= $branch_repository_count
			? __( 'No Branch repositories', 'ran-booster' )
			: sprintf(
				/* translators: 1: number of verified Branch repositories, 2: total number of Branch repositories. */
				__( '%1$d of %2$d Branch repositories verified', 'ran-booster' ),
				$verified_branch_repository_count,
				$branch_repository_count
			);

		if ( ! $provider_capable || ! $site_ready ) {
			return array(
				'state'          => 'not_ready',
				'summary'        => __( 'Webhook receiver is not ready', 'ran-booster' ),
				'badge'          => __( 'Not ready', 'ran-booster' ),
				'badge_intent'   => 'medium',
				'open'           => true,
				'verified_label' => $verified_label,
			);
		}

		if ( $storage_unavailable || $secrets_over_limit || 0 >= $ready_secret_count ) {
			$summary = $storage_unavailable
				? __( 'Secure credential storage is unavailable', 'ran-booster' )
				: ( $secrets_over_limit
					? __( 'Webhook secrets exceed the limit', 'ran-booster' )
					: __( 'No webhook secret yet', 'ran-booster' ) );

			return array(
				'state'          => 'not_ready',
				'summary'        => $summary,
				'badge'          => __( 'Not ready', 'ran-booster' ),
				'badge_intent'   => 'medium',
				'open'           => true,
				'verified_label' => $verified_label,
			);
		}

		if ( 0 >= $branch_repository_count ) {
			return array(
				'state'          => 'neutral',
				'summary'        => __( 'No Branch repositories yet', 'ran-booster' ),
				'badge'          => __( 'No Branch repositories', 'ran-booster' ),
				'badge_intent'   => 'none',
				'open'           => false,
				'verified_label' => $verified_label,
			);
		}

		if ( $verified_branch_repository_count < $branch_repository_count ) {
			return array(
				'state'          => 'not_ready',
				'summary'        => $verified_label,
				'badge'          => __( 'Not ready', 'ran-booster' ),
				'badge_intent'   => 'medium',
				'open'           => true,
				'verified_label' => $verified_label,
			);
		}

		return array(
			'state'          => 'set_up',
			'summary'        => $verified_label,
			'badge'          => __( 'Set up', 'ran-booster' ),
			'badge_intent'   => 'stable',
			'open'           => false,
			'verified_label' => $verified_label,
		);
	}

	/**
	 * Shared Overview Needs attention rules for one provider's stateless
	 * readiness projection. Scoped strictly to repositories with a Branch
	 * package set to Automatic. Silence, missing `last_verified_at`, stale
	 * timestamps, and Manual/Disabled/Releases packages never raise attention.
	 *
	 * @param ReadinessProjection $readiness
	 * @return list<array{label:string,url:string,badge:string,critical:bool,type:string}>
	 */
	public static function overview_attention_items(
		array $readiness,
		string $provider_label,
		string $provider_url,
		string $settings_storage_url,
		bool &$storage_attention_added = false,
		bool &$receiver_attention_added = false
	): array {
		$automatic = array();
		foreach ( $readiness['repositories'] as $repository ) {
			$policies = is_array( $repository['deployment_policies'] ?? null ) ? $repository['deployment_policies'] : array();
			if ( 0 < (int) ( $policies['automatic'] ?? 0 ) ) {
				$automatic[] = $repository;
			}
		}
		if ( array() === $automatic ) {
			return array();
		}

		$items                  = array();
		$site_reasons           = $readiness['site']['reason_codes'];
		$storage_down           = in_array( 'secrets_storage_unavailable', $site_reasons, true );
		$storage_not_configured = in_array( 'secrets_storage_not_configured', $site_reasons, true );

		if ( $storage_down ) {
			if ( ! $storage_attention_added ) {
				$storage_attention_added = true;
				$items[]                 = array(
					'label'    => __( 'Webhook secrets are unavailable', 'ran-booster' ),
					'url'      => $settings_storage_url,
					'badge'    => __( 'Webhook secret unavailable', 'ran-booster' ),
					'critical' => true,
					'type'     => 'webhook',
				);
			}
		} elseif ( $storage_not_configured ) {
			if ( ! $storage_attention_added ) {
				$storage_attention_added = true;
				$items[]                 = array(
					'label'    => __( 'Secure credential storage is not set up yet', 'ran-booster' ),
					'url'      => $settings_storage_url,
					'badge'    => __( 'Storage setup required', 'ran-booster' ),
					'critical' => true,
					'type'     => 'webhook',
				);
			}
		} else {
			foreach ( $automatic as $repository ) {
				$reasons = is_array( $repository['reason_codes'] ?? null ) ? $repository['reason_codes'] : array();
				if ( array() !== array_intersect( $reasons, array( 'repository_identity_unavailable', 'repository_identity_conflict' ) ) ) {
					continue;
				}
				$coverage = is_string( $repository['local_secret_coverage'] ?? null ) ? $repository['local_secret_coverage'] : self::SECRET_UNKNOWN;
				if ( self::SECRET_NONE !== $coverage ) {
					continue;
				}
				$repository_id = is_string( $repository['repository_id'] ?? null ) ? $repository['repository_id'] : '';
				$name          = is_string( $repository['repository'] ?? null ) ? $repository['repository'] : '';
				$target_url    = '' !== $repository_id
					? add_query_arg(
						array(
							'panel'      => 'repositories',
							'repository' => rawurlencode( $repository_id ),
						),
						$provider_url
					)
					: add_query_arg( 'view', 'signing-secrets', $provider_url );

				$items[] = array(
					'label'    => $provider_label . ': ' . $name,
					'url'      => $target_url,
					'badge'    => __( 'No webhook secret', 'ran-booster' ),
					'critical' => true,
					'type'     => 'repository',
				);
			}
		}

		if ( ! $receiver_attention_added && in_array( 'callback_requires_public_https', $site_reasons, true ) ) {
			$receiver_attention_added = true;
			$items[]                  = array(
				'label'    => Display\WebhookDisplayModel::receiver_unavailable_message(),
				'url'      => add_query_arg( 'panel', 'push-to-deploy', $provider_url ),
				'badge'    => __( 'Not ready', 'ran-booster' ),
				'critical' => false,
				'type'     => 'webhook',
			);
		}

		return $items;
	}

	/** @return array<string, WebhookStateRecord> */
	private function read_webhook_states(): array {
		$store = $this->state ?? ( function_exists( 'get_option' ) ? new WebhookStateStore() : null );
		if ( null === $store ) {
			return array();
		}

		try {
			return $store->all();
		} catch ( Throwable ) {
			return array();
		}
	}

	/** @param array<string, array<string, mixed>>|null $profiles */
	public static function local_secret_coverage( string $repository, ?string $repository_id, ?array $profiles ): string {
		if ( null === $profiles ) {
			return self::SECRET_UNKNOWN;
		}

		$key = self::repository_key( $repository );
		if ( '' === $key ) {
			return self::SECRET_NONE;
		}

		$owner  = explode( '/', $key, 2 )[0];
		$shared = false;
		foreach ( $profiles as $profile ) {
			if ( false === ( $profile['configured'] ?? true ) ) {
				continue;
			}
			$scope = strtolower( trim( (string) ( $profile['scope'] ?? '' ) ) );
			if ( 'repository' === $scope
				&& null !== $repository_id
				&& is_string( $profile['authority_id'] ?? null )
				&& hash_equals( $repository_id, $profile['authority_id'] )
			) {
				return self::SECRET_REPOSITORY;
			}
			$target = self::repository_key( (string) ( $profile['target'] ?? '' ) );
			if ( 'owner' === $scope && $owner === $target ) {
				$shared = true;
			}
		}

		return $shared ? self::SECRET_SHARED : self::SECRET_NONE;
	}

	/**
	 * Branch repositories whose deliveries may be signed with a saved secret.
	 * An owner secret covers every Branch repository under its owner, even one
	 * with its own repository secret, because intake accepts either signature.
	 * A repository without one provider identity is matched by its locator.
	 *
	 * @param array<array-key, mixed> $repositories evaluate()'s repositories; other entries are skipped.
	 * @param array<string, mixed>    $profile      A saved webhook profile.
	 * @return list<array{repository: string, repository_id: ?string}>
	 */
	public static function covered_repositories( array $repositories, array $profile ): array {
		$covered = array();
		foreach ( $repositories as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$repository = (string) ( $entry['repository'] ?? '' );
			if ( '' === self::repository_key( $repository ) ) {
				continue;
			}
			$repository_id = is_string( $entry['repository_id'] ?? null ) ? $entry['repository_id'] : null;
			$matches       = null !== $repository_id || 'owner' === ( $profile['scope'] ?? null )
				? self::applies_to( $repository_id ?? '', $repository, $profile )
				: false !== ( $profile['configured'] ?? true ) && 'repository' === ( $profile['scope'] ?? null )
					&& self::repository_key( (string) ( $profile['target'] ?? '' ) ) === self::repository_key( $repository );
			if ( $matches ) {
				$covered[] = array(
					'repository'    => $repository,
					'repository_id' => $repository_id,
				);
			}
		}

		return $covered;
	}

	/**
	 * The one rule for whether two saved addresses name the same repository.
	 * Every screen that groups or matches packages by repository uses it:
	 * surrounding whitespace and slashes are ignored, and case never matters.
	 */
	public static function repository_key( string $repository ): string {
		return strtolower( trim( $repository, " \t\n\r\0\x0B/" ) );
	}

	/**
	 * The one rule for packages that disagree about a repository's identity:
	 * two provider IDs under one repository key, or one ID under two keys.
	 * IDs compare exactly; a package without an ID takes no part.
	 *
	 * @template TKey of array-key
	 * @param array<TKey, Package> $packages One provider's packages.
	 * @return array<TKey, list<TKey>> Each conflicting package's key, mapped to the keys of the packages it disagrees with.
	 */
	public static function identity_conflicts( array $packages ): array {
		$identities = array();
		foreach ( $packages as $index => $package ) {
			$id = AdminRoutes::repository_id( $package->get_provider_repository_id() );
			if ( '' !== $id ) {
				$identities[ $index ] = array( $id, self::repository_key( (string) $package->get_repository() ) );
			}
		}
		$conflicts = array();
		foreach ( $identities as $index => list( $id, $key ) ) {
			foreach ( $identities as $other => list( $other_id, $other_key ) ) {
				if ( ( $other_key === $key ) !== ( $other_id === $id ) ) {
					$conflicts[ $index ][] = $other;
				}
			}
		}

		return $conflicts;
	}

	/**
	 * Select and rank saved webhook profiles that apply to one managed repository,
	 * reusing applies_to() for exact authority_id/owner matching and identifying
	 * the first replaceable manual repository-scoped secret (never Booster-created).
	 *
	 * @param array<array-key, mixed> $profiles
	 * @param array<string, string>   $scope_labels
	 * @return array{
	 *   profiles: list<array{id: string, label: string, scope: string, scope_label: string, is_repository: bool}>,
	 *   replaceable_repository_profile: ?array{id: string, label: string, target: string}
	 * }
	 */
	public static function applicable_webhook_profiles(
		string $repository_id,
		string $repository,
		array $profiles,
		array $scope_labels = array()
	): array {
		$applicable  = array();
		$replaceable = null;
		foreach ( $profiles as $candidate ) {
			if ( ! is_array( $candidate ) || empty( $candidate['configured'] ) || ! empty( $candidate['retired'] ) ) {
				continue;
			}
			$id    = is_string( $candidate['id'] ?? null ) ? $candidate['id'] : '';
			$label = is_string( $candidate['label'] ?? null ) ? $candidate['label'] : '';
			$scope = is_string( $candidate['scope'] ?? null ) ? $candidate['scope'] : '';
			if ( '' === $id || '' === $label || ! self::applies_to( $repository_id, $repository, $candidate ) ) {
				continue;
			}
			$is_repository = 'repository' === $scope;
			$applicable[]  = array(
				'id'            => $id,
				'label'         => $label,
				'scope'         => $scope,
				'scope_label'   => $scope_labels[ $scope ] ?? ucfirst( $scope ),
				'is_repository' => $is_repository,
				'rank'          => $is_repository ? 0 : 1,
			);
			$origin        = is_string( $candidate['origin'] ?? null ) ? $candidate['origin'] : 'manual';
			$source        = is_string( $candidate['source'] ?? null ) ? $candidate['source'] : 'file';
			$is_editable   = ! empty( $candidate['editable'] ) && empty( $candidate['immutable'] ) && 'constant' !== $source;
			if ( $is_repository && null === $replaceable && $is_editable && 'manual' === $origin ) {
				$stored_target = is_string( $candidate['target'] ?? null ) ? trim( $candidate['target'] ) : '';
				$replaceable   = array(
					'id'     => $id,
					'label'  => $label,
					'target' => '' !== $stored_target ? $stored_target : $repository,
				);
			}
		}

		usort(
			$applicable,
			static fn ( array $left, array $right ): int => $left['rank'] <=> $right['rank']
		);

		return array(
			'profiles'                       => array_map(
				static fn ( array $item ): array => array(
					'id'            => $item['id'],
					'label'         => $item['label'],
					'scope'         => $item['scope'],
					'scope_label'   => $item['scope_label'],
					'is_repository' => $item['is_repository'],
				),
				$applicable
			),
			'replaceable_repository_profile' => $replaceable,
		);
	}

	/**
	 * Resolve display-safe identity metadata for a repository's active or
	 * highest-ranked applicable saved webhook secret without reading secret
	 * material or making any provider call.
	 *
	 * Prefers the first matching ID in `$preferred_secret_ids` (for example
	 * `last_verified_secret_id`, then `created_secret_id`), falling back to
	 * scope rank (repository before owner).
	 *
	 * @param array<array-key, mixed> $profiles             Saved webhook profiles for the provider.
	 * @param array<string, string>   $scope_labels         Display labels keyed by scope code.
	 * @param list<string>            $preferred_secret_ids Ordered secret IDs to prefer when applicable.
	 * @param list<string>|null       $offered_scopes       Supported scope codes; null allows any non-retired scope.
	 * @return array{
	 *     id: string,
	 *     label: string,
	 *     scope: string,
	 *     scope_label: string,
	 *     target: string,
	 *     can_edit: bool,
	 *     config_managed: bool
	 * }|null
	 */
	public static function active_repository_webhook_secret(
		string $repository_id,
		string $repository,
		array $profiles,
		array $scope_labels = array(),
		array $preferred_secret_ids = array(),
		?array $offered_scopes = null
	): ?array {
		$locator = trim( $repository );
		if ( '' === $locator ) {
			return null;
		}

		$applicable = array();
		foreach ( $profiles as $profile_key => $profile ) {
			if ( ! is_array( $profile ) || empty( $profile['configured'] ) || ! empty( $profile['retired'] ) ) {
				continue;
			}
			$id    = is_string( $profile['id'] ?? null ) && '' !== $profile['id']
				? $profile['id']
				: ( is_string( $profile_key ) ? $profile_key : '' );
			$label = is_string( $profile['label'] ?? null ) ? trim( $profile['label'] ) : '';
			$scope = is_string( $profile['scope'] ?? null ) ? $profile['scope'] : '';
			if ( '' === $id || '' === $label || '' === $scope ) {
				continue;
			}
			if ( null !== $offered_scopes && ! in_array( $scope, $offered_scopes, true ) ) {
				continue;
			}
			if ( ! self::applies_to( $repository_id, $locator, $profile ) ) {
				continue;
			}
			$source         = is_string( $profile['source'] ?? null ) ? $profile['source'] : 'file';
			$origin         = is_string( $profile['origin'] ?? null ) ? $profile['origin'] : 'manual';
			$immutable      = ! empty( $profile['immutable'] );
			$config_managed = 'constant' === $source || $immutable;
			$editable       = array_key_exists( 'editable', $profile )
				? ! empty( $profile['editable'] )
				: ! $config_managed;

			$applicable[ $id ] = array(
				'id'             => $id,
				'label'          => $label,
				'scope'          => $scope,
				'scope_label'    => $scope_labels[ $scope ] ?? ucfirst( $scope ),
				'target'         => is_string( $profile['target'] ?? null ) ? trim( $profile['target'] ) : '',
				'can_edit'       => $editable && ! $config_managed && 'manual' === $origin,
				'config_managed' => $config_managed,
				'rank'           => 'repository' === $scope ? 0 : 1,
			);
		}
		if ( array() === $applicable ) {
			return null;
		}

		$selected = null;
		foreach ( $preferred_secret_ids as $preferred_id ) {
			if ( '' !== $preferred_id && isset( $applicable[ $preferred_id ] ) ) {
				$selected = $applicable[ $preferred_id ];
				break;
			}
		}
		if ( null === $selected ) {
			$ranked = array_values( $applicable );
			usort(
				$ranked,
				static fn ( array $left, array $right ): int => $left['rank'] <=> $right['rank']
			);
			$selected = $ranked[0];
		}

		return array(
			'id'             => $selected['id'],
			'label'          => $selected['label'],
			'scope'          => $selected['scope'],
			'scope_label'    => $selected['scope_label'],
			'target'         => $selected['target'],
			'can_edit'       => $selected['can_edit'],
			'config_managed' => $selected['config_managed'],
		);
	}

	/** @param array<string, mixed> $profile */
	public static function applies_to( string $repository_id, string $repository, array $profile ): bool {
		$key = self::repository_key( $repository );
		if ( '' === $key || false === ( $profile['configured'] ?? true ) ) {
			return false;
		}
		if ( 'repository' === ( $profile['scope'] ?? null ) ) {
			return '' !== $repository_id
				&& is_string( $profile['authority_id'] ?? null )
				&& '' !== $profile['authority_id']
				&& hash_equals( $repository_id, $profile['authority_id'] );
		}

		$owner = explode( '/', $key, 2 )[0];

		return 'owner' === ( $profile['scope'] ?? null )
			&& is_string( $profile['target'] ?? null )
			&& self::repository_key( $profile['target'] ) === $owner;
	}

	private function valid_repository_id( string $repository_id ): bool {
		return '' !== AdminRoutes::repository_id( $repository_id );
	}

	private function valid_mutable_webhook_profile_id( string $profile_id ): bool {
		return 1 === preg_match( '/\Awh_[a-f0-9]{24}\z/D', $profile_id );
	}
}
