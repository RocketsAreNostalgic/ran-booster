<?php
/**
 * Validated, immutable package-row attributes for managed storage reads and writes.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use InvalidArgumentException;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\RepositoryLocator;
use RAN\UpdaterSupport\V1\PackageDirectory;

/**
 * Validated immutable row attributes for `ran_booster_packages` persistence boundaries.
 *
 * Optional attributes remain null when absent from constructor input; a supplied
 * `package` identity is always a validated non-empty string after construction.
 *
 * @template-covariant TAttributes of array<string, mixed> = array<string, mixed>
 */
final readonly class PackageModel {

	/** @var (TAttributes is array{package: mixed} ? string : string|null) */
	public ?string $package;
	public ?string $repository;
	public ?string $branch;
	public string $deployment_policy;
	public string $source;
	public int $source_revision;
	public ?string $provider;
	public ?string $provider_repository_id;
	public ?int $private;
	public ?string $credential_id;
	public ?string $subdirectory;

	/**
	 * Validate untrusted package-row attributes into typed readonly fields.
	 *
	 * @param TAttributes $attributes Untrusted row values validated during hydration.
	 * @throws InvalidArgumentException When any provided attribute fails validation.
	 */
	public function __construct( array $attributes ) {
		$this->package                = array_key_exists( 'package', $attributes ) ? self::validate_package( $attributes['package'] ) : null;
		$this->repository             = array_key_exists( 'repository', $attributes ) ? RepositoryLocator::require_valid( $attributes['repository'] ) : null;
		$this->branch                 = array_key_exists( 'branch', $attributes ) ? self::validate_branch( $attributes['branch'] ) : null;
		$this->deployment_policy      = array_key_exists( 'deployment_policy', $attributes )
			? DeploymentPolicy::from_database( is_string( $attributes['deployment_policy'] ) ? $attributes['deployment_policy'] : '' )->value
			: DeploymentPolicy::MANUAL->value;
		$this->source                 = array_key_exists( 'source', $attributes )
			? PackageSource::from_database( $attributes['source'] )->value
			: PackageSource::BRANCH->value;
		$this->source_revision        = array_key_exists( 'source_revision', $attributes ) ? self::validate_source_revision( $attributes['source_revision'] ) : 1;
		$this->provider               = array_key_exists( 'provider', $attributes ) ? self::validate_provider( $attributes['provider'] ) : null;
		$this->provider_repository_id = array_key_exists( 'provider_repository_id', $attributes ) ? self::validate_provider_repository_id( $attributes['provider_repository_id'] ) : null;
		$this->private                = array_key_exists( 'private', $attributes ) ? self::validate_private( $attributes['private'] ) : null;
		$this->credential_id          = array_key_exists( 'credential_id', $attributes ) ? self::validate_credential_id( $attributes['credential_id'] ) : null;
		$this->subdirectory           = array_key_exists( 'subdirectory', $attributes ) ? PackageDirectory::normalize( $attributes['subdirectory'] ) : null;
	}

	private static function validate_package( mixed $value ): string {
		if ( ! is_string( $value )
			|| '' === $value
			|| trim( $value ) !== $value
			|| strlen( $value ) > 255
			|| preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			throw new InvalidArgumentException( 'The managed package identity is invalid.' );
		}

		return $value;
	}

	private static function validate_branch( mixed $value ): string {
		if ( ! is_string( $value )
			|| '' === $value
			|| trim( $value ) !== $value
			|| strlen( $value ) > 255
			|| 1 !== preg_match( '//u', $value )
			|| preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			throw new InvalidArgumentException( 'The managed package branch is invalid.' );
		}

		return $value;
	}

	private static function validate_source_revision( mixed $value ): int {
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
			$value = filter_var( $value, FILTER_VALIDATE_INT );
		}
		if ( ! is_int( $value ) || $value < 1 ) {
			throw new InvalidArgumentException( 'The managed package source revision is invalid.' );
		}

		return $value;
	}

	private static function validate_provider( mixed $value ): ?string {
		$normalized = is_string( $value ) ? trim( $value ) : '';

		return '' === $normalized ? null : ProviderCode::parse( $normalized )->value;
	}

	private static function validate_provider_repository_id( mixed $value ): ?string {
		$normalized = is_scalar( $value ) ? (string) $value : '';
		if ( strlen( $normalized ) > 191 || preg_match( '/[\x00-\x1F\x7F]/', $normalized ) ) {
			throw new InvalidArgumentException( 'The provider repository identity is invalid.' );
		}

		return '' === $normalized ? null : $normalized;
	}

	private static function validate_private( mixed $value ): int {
		$normalized = is_string( $value ) ? trim( $value ) : $value;

		return match ( $normalized ) {
			false, 0, '0' => 0,
			true, 1, '1'  => 1,
			default       => throw new InvalidArgumentException( 'The repository privacy setting is invalid.' ),
		};
	}

	private static function validate_credential_id( mixed $value ): ?string {
		$normalized = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' !== $normalized && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $normalized ) ) {
			throw new InvalidArgumentException( 'The repository credential identity is invalid.' );
		}

		return '' === $normalized ? null : $normalized;
	}
}
