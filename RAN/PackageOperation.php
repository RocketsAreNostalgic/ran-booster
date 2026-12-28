<?php
/**
 * Validated package-operation input value object for install, edit, update, and removal.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\UpdaterSupport\V1\PackageDirectory;
use InvalidArgumentException;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\ProviderCode;

/**
 * Validated input for one administrator-initiated package operation.
 */
final readonly class PackageOperation {

	private const OPERATIONS = array( 'install', 'edit', 'update', 'unlink', 'unlink-and-delete' );
	private const TYPES      = array( 'plugin', 'theme' );

	/**
	 * @param array{}|array{source_revision: int, adoption_token: string|null}|array{
	 *     provider: string|null,
	 *     provider_repository_id: string|null,
	 *     repository: string|null,
	 *     branch: string|null,
	 *     credential_id: string|null,
	 *     subdirectory: string|null,
	 *     private: bool|null,
	 *     package_slug: string|null,
	 *     deployment_policy: DeploymentPolicy|null,
	 *     source: PackageSource|null,
	 *     adoption_token: string|null,
	 *     source_revision: int|null
	 * } $expected_package
	 */
	private function __construct(
		public string $operation,
		public string $package_type,
		public ?string $identifier,
		public ?string $repository,
		public ?string $branch,
		public ?string $provider_code,
		public ?string $provider_repository_id,
		public string $provider_repository_identity_source,
		public ?string $credential_id,
		public bool $is_private,
		public DeploymentPolicy $deployment_policy,
		public bool $connect_existing,
		public ?string $subdirectory,
		public ?string $package_slug,
		public array $expected_package,
		public ?string $selected_commit = null,
		public ?string $expected_identifier = null
	) {
	}

	/**
	 * Validated typed input for an internal install or installed-package adoption.
	 *
	 * @internal
	 */
	public static function for_package_install(
		string $package_type,
		string $provider_code,
		string $repository,
		string $branch,
		?string $provider_repository_id,
		string $provider_repository_identity_source,
		?string $credential_id,
		bool $is_private,
		DeploymentPolicy $deployment_policy,
		string $package_slug,
		?string $subdirectory = null,
		bool $adopt = false,
		?string $identifier = null,
		?string $selected_commit = null,
		?string $expected_identifier = null
	): self {
		if ( ! in_array( $package_type, self::TYPES, true ) ) {
			throw new InvalidArgumentException( 'Choose a valid package operation.' );
		}
		if ( null !== $selected_commit && ( 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $selected_commit ) || $adopt ) ) {
			throw new InvalidArgumentException( 'Choose one valid historical commit without a current-head constraint.' );
		}
		if ( null !== $expected_identifier && ( $adopt || 1 !== preg_match( 'plugin' === $package_type ? '#\A[a-z0-9][a-z0-9._-]*/[a-zA-Z0-9][a-zA-Z0-9._-]*\.php\z#D' : '#\A[a-z0-9][a-z0-9._-]*\z#D', $expected_identifier ) ) ) {
			throw new InvalidArgumentException( 'Choose a valid initial package identity.' );
		}
		$identifier = self::nullable_scalar( $identifier );
		if ( ! $adopt && null !== $identifier ) {
			throw new InvalidArgumentException( 'Choose a valid package operation.' );
		}
		try {
			$provider_code = ProviderCode::parse( $provider_code )->value;
		} catch ( \Throwable ) {
			throw new InvalidArgumentException( 'Choose a repository provider.' );
		}

		$credential_id = null === $credential_id || '' === trim( $credential_id ) ? null : trim( $credential_id );
		if ( null !== $provider_repository_id ) {
			$provider_repository_id = '' === $provider_repository_id ? null : $provider_repository_id;
			if ( null !== $provider_repository_id && 1 === preg_match( '/[\x00-\x1F\x7F]/', $provider_repository_id ) ) {
				throw new InvalidArgumentException( 'Choose a valid repository identity.' );
			}
		}
		$subdirectory = PackageDirectory::normalize( $subdirectory );
		$package_slug = $adopt
			? PackageDirectory::installation_slug( $package_slug, $subdirectory )
			: PackageDirectory::deployment_slug( $package_slug, $subdirectory );
		if ( null !== $expected_identifier && ( strlen( $expected_identifier ) > 191 || ! PackageDirectory::installed_folder_matches( explode( '/', $expected_identifier )[0], $package_slug ) ) ) {
			throw new InvalidArgumentException( 'The expected package identity must match its installation slug.' );
		}

		return new self(
			'install',
			$package_type,
			$identifier,
			$repository,
			trim( $branch ),
			$provider_code,
			$provider_repository_id,
			in_array( $provider_repository_identity_source, array( 'stored', 'picker', 'manual', 'resolved' ), true ) ? $provider_repository_identity_source : '',
			$credential_id,
			$is_private,
			$deployment_policy,
			$adopt,
			$subdirectory,
			$package_slug,
			array(),
			$selected_commit,
			$expected_identifier
		);
	}

	/**
	 * Parse an already-decoded admin request into a validated package operation.
	 *
	 * Internal `$connect_existing` / `$link_identifier` adoption intent is supplied by
	 * admitted server callers only and is never accepted from raw `$input`.
	 *
	 * @param array<string, mixed> $input
	 */
	public static function from_input( string $action, array $input, bool $connect_existing = false, ?string $link_identifier = null ): self {
		$parts = self::action_parts( $action );
		if ( null === $parts ) {
			throw new InvalidArgumentException( 'Choose a valid package operation.' );
		}

		[$operation, $package_type] = $parts;
		if ( ( $connect_existing || null !== $link_identifier ) && 'install' !== $operation ) {
			throw new InvalidArgumentException( 'Choose a valid package operation.' );
		}
		$selected_commit = $input['selected_commit'] ?? null;
		if ( null !== $selected_commit && ( ! is_string( $selected_commit ) || 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $selected_commit ) || ! in_array( $operation, array( 'install', 'update', 'edit' ), true ) || $connect_existing ) ) {
			throw new InvalidArgumentException( 'Choose one valid historical commit without a current-head constraint.' );
		}
		$expected_identifier = $input['expected_identifier'] ?? null;
		if ( null !== $expected_identifier && ( ! is_string( $expected_identifier ) || 'install' !== $operation || $connect_existing || 1 !== preg_match( 'plugin' === $package_type ? '#\A[a-z0-9][a-z0-9._-]*/[a-zA-Z0-9][a-zA-Z0-9._-]*\.php\z#D' : '#\A[a-z0-9][a-z0-9._-]*\z#D', $expected_identifier ) ) ) {
			throw new InvalidArgumentException( 'Choose a valid initial package identity.' );
		}
		$identifier = 'install' === $operation
			? $link_identifier
			: self::required_identifier( $input, 'plugin' === $package_type ? 'file' : 'stylesheet' );

		if ( in_array( $operation, array( 'unlink', 'unlink-and-delete' ), true ) ) {
			$identifier = self::removal_identifier( $identifier, $package_type );
			if ( '1' !== (string) ( $input['confirm_package_removal'] ?? '' ) ) {
				throw new InvalidArgumentException( 'Confirm the package removal before continuing.' );
			}
			$expected_source_revision = self::expected_non_negative_int( $input['expected_source_revision'] ?? null );
			if ( null === $expected_source_revision || $expected_source_revision < 1 ) {
				throw new InvalidArgumentException( 'Refresh the package settings before continuing.' );
			}

			return new self(
				$operation,
				$package_type,
				$identifier,
				null,
				null,
				null,
				null,
				'',
				null,
				false,
				DeploymentPolicy::MANUAL,
				false,
				null,
				null,
				array(
					'source_revision' => $expected_source_revision,
					'adoption_token'  => self::expected_adoption_token( $input['expected_adoption_token'] ?? null ),
				)
			);
		}

		if ( 'update' === $operation ) {
			return new self(
				$operation,
				$package_type,
				$identifier,
				self::required_scalar( $input, 'repository' ),
				null,
				null,
				null,
				'',
				null,
				false,
				DeploymentPolicy::MANUAL,
				false,
				null,
				null,
				self::expected_package( $input ),
				$selected_commit
			);
		}

		$provider_input = $input['provider'] ?? null;
		if ( ! is_string( $provider_input ) ) {
			throw new InvalidArgumentException( 'Choose a repository provider.' );
		}
		$provider_code = wp_unslash( $provider_input );

		$credential_id   = isset( $input['credential_id'] ) && is_scalar( $input['credential_id'] )
			? sanitize_text_field( (string) $input['credential_id'] )
			: '';
		$identity_source = isset( $input['provider_repository_identity_source'] ) && is_scalar( $input['provider_repository_identity_source'] )
			? sanitize_key( wp_unslash( (string) $input['provider_repository_identity_source'] ) )
			: '';
		$provider_id     = isset( $input['provider_repository_id'] ) && is_scalar( $input['provider_repository_id'] )
			? self::provider_repository_id( (string) $input['provider_repository_id'] )
			: null;
		$subdirectory    = PackageDirectory::normalize( $input['subdirectory'] ?? null );
		$is_private      = ( '1' === (string) ( $input['private'] ?? '0' ) ) || ( 'resolved' !== $identity_source && '' !== $credential_id );

		if ( 'install' === $operation ) {
			$slug_input = $input['package_slug'] ?? '';
			return self::for_package_install(
				$package_type,
				$provider_code,
				self::required_scalar( $input, 'repository' ),
				self::nullable_scalar( $input['branch'] ?? null ) ?? '',
				$provider_id,
				$identity_source,
				'' === $credential_id ? null : $credential_id,
				$is_private,
				self::deployment_policy( $input ),
				is_string( $slug_input ) ? $slug_input : ( is_scalar( $slug_input ) ? (string) $slug_input : '' ),
				$subdirectory,
				$connect_existing,
				$identifier,
				$selected_commit,
				$expected_identifier
			);
		}

		try {
			$provider_code = ProviderCode::parse( $provider_code )->value;
		} catch ( \Throwable ) {
			throw new InvalidArgumentException( 'Choose a repository provider.' );
		}

		return new self(
			$operation,
			$package_type,
			$identifier,
			self::required_scalar( $input, 'repository' ),
			self::required_scalar( $input, 'branch' ),
			$provider_code,
			$provider_id,
			in_array( $identity_source, array( 'stored', 'picker', 'manual', 'resolved' ), true ) ? $identity_source : '',
			'' === $credential_id ? null : $credential_id,
			$is_private,
			self::deployment_policy( $input ),
			false,
			$subdirectory,
			null,
			self::expected_package( $input ),
			$selected_commit,
			null
		);
	}

	public static function update_from_saved_package( self $edit, Package $package ): self {
		$identifier = $package->get_identifier();
		$token      = AdoptionIdentity::of( $package );
		$repository = $package->find_repository();
		$is_private = $package->get_private();
		if ( 'edit' !== $edit->operation
			|| '' === $identifier
			|| $identifier !== $edit->identifier
			|| null === $repository
			|| null === $is_private
			|| null === $edit->get_expected_adoption_token()
			|| $token !== $edit->get_expected_adoption_token()
		) {
			throw new InvalidArgumentException( 'The saved package cannot be reinstalled.' );
		}

		return new self(
			'update',
			$edit->package_type,
			$identifier,
			(string) $repository,
			null,
			null,
			null,
			'',
			null,
			false,
			DeploymentPolicy::MANUAL,
			false,
			null,
			null,
			array(
				'provider'               => self::nullable_scalar( $package->get_provider_code() ),
				'provider_repository_id' => self::nullable_opaque_scalar( $package->get_provider_repository_id() ),
				'repository'             => self::nullable_scalar( (string) $repository ),
				'branch'                 => self::nullable_scalar( (string) $package->get_branch() ),
				'credential_id'          => trim( $package->get_credential_id() ),
				'subdirectory'           => trim( (string) $package->get_subdirectory() ),
				'private'                => $is_private,
				'package_slug'           => self::nullable_scalar( $package->get_slug() ),
				'deployment_policy'      => $package->get_deployment_policy(),
				'source'                 => $package->get_source(),
				'adoption_token'         => $token,
				'source_revision'        => $package->get_source_revision() >= 0 ? $package->get_source_revision() : null,
			),
			$edit->selected_commit
		);
	}

	public function is_deployment(): bool {
		return 'update' === $this->operation || ( 'install' === $this->operation && ! $this->connect_existing );
	}

	/**
	 * @phpstan-assert-if-true array{provider: string, provider_repository_id: string, repository: string, branch: string, credential_id: string, subdirectory: string, private: bool, package_slug: string, deployment_policy: DeploymentPolicy, source: PackageSource, source_revision: int, adoption_token: string} $this->expected_package
	 */
	public function has_expected_package(): bool {
		return 12 === count( $this->expected_package ) && ! in_array( null, $this->expected_package, true );
	}

	public function get_expected_source_revision(): ?int {
		$revision = $this->expected_package['source_revision'] ?? null;

		return is_int( $revision ) ? $revision : null;
	}

	public function get_expected_adoption_token(): ?string {
		return $this->expected_package['adoption_token'] ?? null;
	}

	private static function expected_adoption_token( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		try {
			AdoptionIdentity::parse( $value );
		} catch ( InvalidArgumentException ) {
			return null;
		}
		return $value;
	}

	/** @return array{string, string}|null */
	private static function action_parts( string $action ): ?array {
		if ( str_starts_with( $action, 'unlink-delete-' ) ) {
			$type = substr( $action, strlen( 'unlink-delete-' ) );

			return in_array( $type, self::TYPES, true )
				? array( 'unlink-and-delete', $type )
				: null;
		}

		$parts = explode( '-', $action, 2 );

		return 2 === count( $parts )
			&& in_array( $parts[0], self::OPERATIONS, true )
			&& in_array( $parts[1], self::TYPES, true )
				? array( $parts[0], $parts[1] )
				: null;
	}

	/** @param array<string, mixed> $input */
	private static function deployment_policy( array $input ): DeploymentPolicy {
		$policy = $input['deployment_policy'] ?? DeploymentPolicy::MANUAL->value;
		if ( ! is_string( $policy ) ) {
			throw new InvalidArgumentException( 'Choose a valid deployment policy.' );
		}
		try {
			return DeploymentPolicy::from_database( $policy );
		} catch ( InvalidArgumentException ) {
			throw new InvalidArgumentException( 'Choose a valid deployment policy.' );
		}
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{
	 *     provider: string|null,
	 *     provider_repository_id: string|null,
	 *     repository: string|null,
	 *     branch: string|null,
	 *     credential_id: string|null,
	 *     subdirectory: string|null,
	 *     private: bool|null,
	 *     package_slug: string|null,
	 *     deployment_policy: DeploymentPolicy|null,
	 *     source: PackageSource|null,
	 *     adoption_token: string|null,
	 *     source_revision: int|null
	 * }
	 */
	private static function expected_package( array $input ): array {
		return array(
			'provider'               => self::nullable_scalar( $input['expected_provider'] ?? null ),
			'provider_repository_id' => self::nullable_opaque_scalar( $input['expected_provider_repository_id'] ?? null ),
			'repository'             => self::nullable_scalar( $input['expected_repository'] ?? null ),
			'branch'                 => self::nullable_scalar( $input['expected_branch'] ?? null ),
			'credential_id'          => self::present_scalar( $input, 'expected_credential_id' ),
			'subdirectory'           => self::present_scalar( $input, 'expected_subdirectory' ),
			'private'                => self::expected_private( $input ),
			'package_slug'           => self::nullable_scalar( $input['expected_package_slug'] ?? null ),
			'deployment_policy'      => isset( $input['expected_deployment_policy'] ) && is_scalar( $input['expected_deployment_policy'] )
				? DeploymentPolicy::tryFrom( trim( (string) $input['expected_deployment_policy'] ) )
				: null,
			'source'                 => isset( $input['expected_source'] ) && is_scalar( $input['expected_source'] )
				? PackageSource::tryFrom( trim( (string) $input['expected_source'] ) )
				: null,
			'adoption_token'         => self::expected_adoption_token( $input['expected_adoption_token'] ?? null ),
			'source_revision'        => self::expected_non_negative_int( $input['expected_source_revision'] ?? null ),
		);
	}

	/** Parse a canonical non-negative integer revision without PHP 8.5 float-string overflow warnings. */
	private static function expected_non_negative_int( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]*)\z/D', $value ) ) {
			return null;
		}

		$revision = filter_var( $value, FILTER_VALIDATE_INT );

		return false !== $revision && $revision >= 0 ? $revision : null;
	}

	/** @param array<string, mixed> $input */
	private static function expected_private( array $input ): ?bool {
		if ( ! array_key_exists( 'expected_private', $input ) ) {
			return null;
		}
		return match ( $input['expected_private'] ) {
			true, 1, '1'  => true,
			false, 0, '0' => false,
			default       => null,
		};
	}

	/** @param array<string, mixed> $input */
	private static function required_identifier( array $input, string $key ): string {
		$identifier = trim( self::required_scalar( $input, $key ) );
		if ( '' === $identifier ) {
			throw new InvalidArgumentException( 'Complete every required package field.' );
		}

		return $identifier;
	}

	/** @param array<string, mixed> $input */
	private static function required_scalar( array $input, string $key ): string {
		if ( ! array_key_exists( $key, $input ) || ! is_scalar( $input[ $key ] ) ) {
			throw new InvalidArgumentException( 'Complete every required package field.' );
		}
		return (string) $input[ $key ];
	}

	private static function nullable_scalar( mixed $value ): ?string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';

		return '' === $value ? null : $value;
	}

	private static function nullable_opaque_scalar( mixed $value ): ?string {
		$value = is_scalar( $value ) ? (string) $value : '';

		return '' === $value ? null : $value;
	}

	/** @param array<string, mixed> $input */
	private static function present_scalar( array $input, string $key ): ?string {
		return array_key_exists( $key, $input ) && is_scalar( $input[ $key ] )
			? trim( (string) $input[ $key ] )
			: null;
	}

	private static function provider_repository_id( string $value ): ?string {
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', $value );

		return '' === $value ? null : $value;
	}

	private static function removal_identifier( ?string $identifier, string $package_type ): string {
		$identifier = null === $identifier ? '' : trim( $identifier );
		if ( '' === $identifier
			|| strlen( $identifier ) > ( 'plugin' === $package_type ? 255 : 191 )
			|| str_starts_with( $identifier, '/' )
			|| str_contains( $identifier, '\\' )
			|| preg_match( '/[\x00-\x1F\x7F]/', $identifier ) === 1
			|| preg_match( '#(^|/)\.\.?(/|$)#', $identifier ) === 1
			|| ( 'plugin' === $package_type && ! str_ends_with( strtolower( $identifier ), '.php' ) )
		) {
			throw new InvalidArgumentException( 'Choose a valid managed package.' );
		}

		return $identifier;
	}
}
