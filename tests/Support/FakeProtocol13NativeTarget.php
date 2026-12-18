<?php
/**
 * Protocol-13 fake native target adapter for FakeProtocol13ReleaseBridge.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;

/**
 * Named native target double returning Protocol-13 broker status shapes.
 */
final class FakeProtocol13NativeTarget {

	public function __construct( private readonly ?RepositoryReleaseNativeTarget $inner = null ) {
	}

	public function register(): bool {
		return null !== $this->inner ? $this->inner->register() : true;
	}

	public function refresh(): bool {
		return null !== $this->inner ? $this->inner->refresh() : true;
	}

	/** @return array<string, mixed> */
	public function status(): array {
		$status = null !== $this->inner
			? $this->inner->status()
			: new RepositoryReleaseNativeTargetStatus( true );

		return FakeProtocol13ReleaseBridge::status_to_broker_outer( $status );
	}
}
