<?php
/**
 * Release-tracking eligibility value object for managed packages.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use RAN\UpdaterSupport\V1\PackageDirectory;
use InvalidArgumentException;

/**
 * Local, non-network eligibility for a managed package's release source.
 */
final readonly class ReleaseTrackingEligibility {

	public const ELIGIBLE                        = 'eligible';
	public const MISSING_UPDATE_URI              = 'missing_update_uri';
	public const MISMATCHED_UPDATE_URI           = 'mismatched_update_uri';
	public const UNSUPPORTED_PROVIDER            = 'unsupported_provider';
	public const INVALID_REPOSITORY              = 'invalid_repository';
	public const INVALID_PACKAGE_IDENTITY        = 'invalid_package_identity';
	public const SUBDIRECTORY_NOT_SUPPORTED      = 'subdirectory_not_supported';
	public const TARGET_ALREADY_USES_RAN_UPDATER = 'target_already_uses_ran_updater';
	public const PROVIDER_ACCESS_UNAVAILABLE     = 'provider_access_unavailable';

	public function __construct(
		private string $code,
		private string $expected_update_uri = '',
		private string $package_root = '',
		private string $provider_failure_reason = ''
	) {
		if ( ! in_array(
			$this->code,
			array(
				self::ELIGIBLE,
				self::MISSING_UPDATE_URI,
				self::MISMATCHED_UPDATE_URI,
				self::UNSUPPORTED_PROVIDER,
				self::INVALID_REPOSITORY,
				self::INVALID_PACKAGE_IDENTITY,
				self::SUBDIRECTORY_NOT_SUPPORTED,
				self::TARGET_ALREADY_USES_RAN_UPDATER,
				self::PROVIDER_ACCESS_UNAVAILABLE,
			),
			true
		) || strlen( $this->expected_update_uri ) > 255
			|| ( '' !== $this->package_root && ! PackageDirectory::is_valid_name( $this->package_root ) ) ) {
			throw new InvalidArgumentException( 'Release tracking eligibility is invalid.' );
		}
	}

	public function code(): string {
		return $this->code;
	}

	public function eligible(): bool {
		return self::ELIGIBLE === $this->code;
	}

	public function expected_update_uri(): string {
		return $this->expected_update_uri;
	}

	public function package_root(): string {
		return $this->package_root;
	}

	public function provider_failure_reason(): string {
		return $this->provider_failure_reason;
	}
}
