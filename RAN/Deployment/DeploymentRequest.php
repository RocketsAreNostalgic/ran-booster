<?php
/**
 * Closed, secret-free deployment execution snapshot stored with a deployment attempt.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use InvalidArgumentException;
use JsonException;
use RAN\AdoptionIdentity;
use RAN\PackageArtifactLimit;
use RAN\PackageConnectionEligibility;
use RAN\UpdaterSupport\V1\PackageDirectory;

/**
 * The closed, secret-free execution snapshot stored with an attempt.
 */
final readonly class DeploymentRequest {

	private const MAX_JSON_BYTES = 4096;

	public int $maximum_artifact_bytes;

	public function __construct(
		public string $repository,
		public ?string $credential_id,
		public bool $is_private,
		public string $configured_branch,
		public string $package_slug,
		public ?string $subdirectory,
		public DeploymentPolicy $deployment_policy,
		public ?int $initiating_user_id,
		?int $maximum_artifact_bytes = null,
		public ?string $installed_identifier = null,
		public ?string $adoption_token = null,
		public ?string $selected_commit = null,
		public ?string $expected_identifier = null,
		public ?int $credential_generation = null,
		public ?string $connect_identifier = null
	) {
		if ( null !== $credential_generation && $credential_generation < 0 ) {
			throw new InvalidArgumentException( 'The credential generation must be non-negative.' );
		}
		if ( null !== $expected_identifier && ( null !== $installed_identifier || null !== $adoption_token || strlen( $expected_identifier ) > 191 || 1 !== preg_match( '#\A[a-z0-9][a-z0-9._-]*(?:/[a-zA-Z0-9][a-zA-Z0-9._-]*\.php)?\z#D', $expected_identifier ) || CredentialShapedRef::matches( $expected_identifier ) || ! PackageDirectory::installed_folder_matches( explode( '/', $expected_identifier )[0], $package_slug ) ) ) {
			throw new InvalidArgumentException( 'The expected initial package identity is invalid.' );
		}
		if ( null !== $connect_identifier && ( null !== $installed_identifier || null !== $adoption_token || null !== $expected_identifier || CredentialShapedRef::matches( $connect_identifier ) || ! self::is_valid_connect_identifier( $connect_identifier, $package_slug, self::reading_stored_connect_identifier() ) ) ) {
			throw new InvalidArgumentException( 'The connect package identity is invalid.' );
		}
		if ( null !== $selected_commit && 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $selected_commit ) ) {
			throw new InvalidArgumentException( 'The historical commit is invalid.' );
		}
		if ( ( null === $installed_identifier ) !== ( null === $adoption_token ) ) {
			throw new InvalidArgumentException( 'The adoption snapshot is incomplete.' );
		}
		if ( null !== $adoption_token ) {
			AdoptionIdentity::parse( $adoption_token );
			self::assert_safe_text( (string) $installed_identifier, 255 );
			self::assert_locator( (string) $installed_identifier );
		}
		self::assert_locator( $repository );
		self::assert_credential_id( $credential_id );
		self::assert_safe_text( $configured_branch, 255, true );
		self::assert_package_slug( $package_slug );
		self::assert_subdirectory( $subdirectory );
		if ( null !== $initiating_user_id && $initiating_user_id < 1 ) {
			throw new InvalidArgumentException( 'The initiating user ID must be positive.' );
		}
		$this->maximum_artifact_bytes = null === $maximum_artifact_bytes
			? PackageArtifactLimit::resolve()
			: PackageArtifactLimit::require_valid( $maximum_artifact_bytes );
		if ( strlen( $this->to_json() ) > self::MAX_JSON_BYTES ) {
			throw new InvalidArgumentException( 'The deployment request is too large.' );
		}
	}

	/** @return array{repository: string, credential_id: ?string, private: bool, configured_branch: string, package_slug: string, subdirectory: ?string, deployment_policy: string, initiating_user_id: ?int, maximum_artifact_bytes: int, installed_identifier?: string, adoption_token?: string, selected_commit?: string, expected_identifier?: string, credential_generation?: int, connect_identifier?: string} */
	public function to_array(): array {
		$data = array(
			'repository'             => $this->repository,
			'credential_id'          => $this->credential_id,
			'private'                => $this->is_private,
			'configured_branch'      => $this->configured_branch,
			'package_slug'           => $this->package_slug,
			'subdirectory'           => $this->subdirectory,
			'deployment_policy'      => $this->deployment_policy->value,
			'initiating_user_id'     => $this->initiating_user_id,
			'maximum_artifact_bytes' => $this->maximum_artifact_bytes,
		);
		if ( null !== $this->adoption_token && null !== $this->installed_identifier ) {
			$data['installed_identifier'] = $this->installed_identifier;
			$data['adoption_token']       = $this->adoption_token;
		}
		if ( null !== $this->selected_commit ) {
			$data['selected_commit'] = $this->selected_commit;
		}
		if ( null !== $this->expected_identifier ) {
			$data['expected_identifier'] = $this->expected_identifier;
		}
		if ( null !== $this->credential_generation ) {
			$data['credential_generation'] = $this->credential_generation;
		}
		if ( null !== $this->connect_identifier ) {
			$data['connect_identifier'] = $this->connect_identifier;
		}
		return $data;
	}

	public function to_json(): string {
		return self::encode( $this->to_array() );
	}

	public static function from_json( string $json ): self {
		if ( '' === $json || strlen( $json ) > self::MAX_JSON_BYTES ) {
			throw new InvalidArgumentException( 'The stored deployment request is invalid.' );
		}

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_decode_json_decode -- Value object remains usable at CLI and worker boundaries.
			$data = json_decode( $json, true, 8, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained for developers and never rendered.
			throw new InvalidArgumentException( 'The stored deployment request is invalid.', 0, $exception );
		}
		// Fail-safe for attempt rows stored before #1253: drop the retired selection generation and check the rest as canonical.
		if ( is_array( $data ) && array_key_exists( 'provider_selection_generation', $data ) ) {
			// The old encoder stored only a non-negative int, in canonical JSON.
			if ( ! is_int( $data['provider_selection_generation'] ) || $data['provider_selection_generation'] < 0 || self::encode( $data ) !== $json ) {
				throw new InvalidArgumentException( 'The stored deployment request is invalid.' );
			}
			unset( $data['provider_selection_generation'] );
			$json = self::encode( $data );
		}

		$expected_keys = array(
			'repository',
			'credential_id',
			'private',
			'configured_branch',
			'package_slug',
			'subdirectory',
			'deployment_policy',
			'initiating_user_id',
			'maximum_artifact_bytes',
		);
		if ( is_array( $data ) && array_key_exists( 'adoption_token', $data ) ) {
			$expected_keys[] = 'installed_identifier';
			$expected_keys[] = 'adoption_token';
		}
		if ( is_array( $data ) && array_key_exists( 'selected_commit', $data ) ) {
			$expected_keys[] = 'selected_commit';
		}
		if ( is_array( $data ) && array_key_exists( 'expected_identifier', $data ) ) {
			$expected_keys[] = 'expected_identifier';
		}
		if ( is_array( $data ) && array_key_exists( 'credential_generation', $data ) ) {
			$expected_keys[] = 'credential_generation';
		}
		if ( is_array( $data ) && array_key_exists( 'connect_identifier', $data ) ) {
			$expected_keys[] = 'connect_identifier';
		}
		$keys = is_array( $data ) ? array_keys( $data ) : array();
		if ( $keys !== $expected_keys
			|| ! is_array( $data )
			|| ! is_string( $data['repository'] )
			|| ( null !== $data['credential_id'] && ! is_string( $data['credential_id'] ) )
			|| ! is_bool( $data['private'] )
			|| ! is_string( $data['configured_branch'] )
			|| ! is_string( $data['package_slug'] )
			|| ( null !== $data['subdirectory'] && ! is_string( $data['subdirectory'] ) )
			|| ! is_string( $data['deployment_policy'] )
			|| ( null !== $data['initiating_user_id'] && ! is_int( $data['initiating_user_id'] ) )
			|| ! is_int( $data['maximum_artifact_bytes'] )
			|| ( array_key_exists( 'expected_identifier', $data ) && ! is_string( $data['expected_identifier'] ) )
			|| ( array_key_exists( 'selected_commit', $data ) && ! is_string( $data['selected_commit'] ) )
			|| ( array_key_exists( 'credential_generation', $data ) && ! is_int( $data['credential_generation'] ) )
			|| ( array_key_exists( 'connect_identifier', $data ) && ! is_string( $data['connect_identifier'] ) )
			|| ( isset( $data['adoption_token'] ) && ( ! is_string( $data['adoption_token'] ) || ! is_string( $data['installed_identifier'] ?? null ) ) ) ) {
			throw new InvalidArgumentException( 'The stored deployment request is invalid.' );
		}

		$policy   = DeploymentPolicy::from_database( $data['deployment_policy'] );
		$previous = self::reading_stored_connect_identifier( true );
		try {
			$request = new self(
				$data['repository'],
				$data['credential_id'],
				$data['private'],
				$data['configured_branch'],
				$data['package_slug'],
				$data['subdirectory'],
				$policy,
				$data['initiating_user_id'],
				$data['maximum_artifact_bytes'],
				$data['installed_identifier'] ?? null,
				$data['adoption_token'] ?? null,
				$data['selected_commit'] ?? null,
				$data['expected_identifier'] ?? null,
				$data['credential_generation'] ?? null,
				$data['connect_identifier'] ?? null
			);
		} finally {
			self::reading_stored_connect_identifier( $previous );
		}
		if ( ! hash_equals( $request->to_json(), $json ) ) {
			throw new InvalidArgumentException( 'The stored deployment request is not canonical.' );
		}

		return $request;
	}

	/** @param array<string, mixed> $value */
	private static function encode( array $value ): string {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Value object remains usable at CLI and worker boundaries.
			return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		} catch ( JsonException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained for developers and never rendered.
			throw new InvalidArgumentException( 'The deployment request cannot be encoded.', 0, $exception );
		}
	}

	private static function assert_locator( string $value ): void {
		self::assert_safe_text( $value, 512 );
		if ( str_starts_with( $value, '/' ) || str_contains( $value, '\\' ) || in_array( '..', explode( '/', $value ), true ) ) {
			throw new InvalidArgumentException( 'The repository locator is invalid.' );
		}
	}

	private static function assert_credential_id( ?string $value ): void {
		if ( null !== $value && preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $value ) !== 1 ) {
			throw new InvalidArgumentException( 'The credential profile ID is invalid.' );
		}
	}

	private static function reading_stored_connect_identifier( ?bool $allow = null ): bool {
		static $reading_stored = false;
		$previous              = $reading_stored;
		if ( null !== $allow ) {
			$reading_stored = $allow;
		}
		return $previous;
	}

	private static function is_valid_connect_identifier( string $identifier, string $package_slug, bool $allow_legacy = false ): bool {
		if ( str_contains( $identifier, '/' ) ) {
			$supported = PackageConnectionEligibility::is_supported_plugin_file( $identifier )
				|| ( $allow_legacy && self::is_legacy_connect_plugin_file( $identifier ) );

			return $supported
				&& PackageDirectory::installed_slug( 'plugin', $identifier ) === $package_slug;
		}

		return PackageConnectionEligibility::is_supported_theme_stylesheet( $identifier )
			&& $identifier === $package_slug;
	}

	/** Pre-PluginFileIdentifier Connect plugin-file contract retained strictly for reading stored attempt rows. */
	private static function is_legacy_connect_plugin_file( string $plugin_file ): bool {
		if ( '' === $plugin_file || strlen( $plugin_file ) > 255 || trim( $plugin_file ) !== $plugin_file
			|| str_contains( $plugin_file, '\\' ) || 1 !== preg_match( '//u', $plugin_file )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $plugin_file ) ) {
			return false;
		}
		$parts = explode( '/', $plugin_file );
		return 2 === count( $parts )
			&& PackageDirectory::is_valid_name( $parts[0] )
			&& trim( $parts[1] ) === $parts[1]
			&& ! str_starts_with( $parts[1], '.' )
			&& str_ends_with( $parts[1], '.php' )
			&& 0 === preg_match( '/[<>"\'`]/', $parts[1] );
	}

	private static function assert_package_slug( string $value ): void {
		if ( ! PackageDirectory::is_valid_name( $value ) || CredentialShapedRef::matches( $value ) ) {
			throw new InvalidArgumentException( 'The package slug is invalid.' );
		}
	}

	private static function assert_subdirectory( ?string $value ): void {
		if ( null === $value ) {
			return;
		}

		self::assert_safe_text( $value, 255 );
		try {
			$normalized = PackageDirectory::normalize( $value );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained for developers and never rendered.
			throw new InvalidArgumentException( 'The package subdirectory is invalid.', 0, $exception );
		}
		if ( null === $normalized ) {
			throw new InvalidArgumentException( 'The package subdirectory is invalid.' );
		}
	}

	private static function assert_safe_text( string $value, int $limit, bool $is_ref = false ): void {
		if ( '' === $value || strlen( $value ) > $limit || preg_match( '//u', $value ) !== 1
			|| preg_match( '/[[:cntrl:]]/', $value ) === 1 ) {
			throw new InvalidArgumentException( 'A deployment request field is unsafe.' );
		}
		try {
			CredentialShapedRef::assert_safe( $value );
		} catch ( CredentialShapedRef $failure ) {
			throw $is_ref ? $failure : new InvalidArgumentException( 'A deployment request field is unsafe.' );
		}
	}
}
