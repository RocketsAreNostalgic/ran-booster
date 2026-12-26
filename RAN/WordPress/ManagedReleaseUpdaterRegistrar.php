<?php
/**
 * Fail-closed host boundary over the selected `rocketsarenostalgic/wp-release-updater` registrar.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use Closure;
use LogicException;
use RuntimeException;

/** Fail-closed host boundary over the selected release-updater registrar. */
final readonly class ManagedReleaseUpdaterRegistrar {
	public function __construct( private object $registrar ) {
	}

	public function with_operation_guard( callable $guard ): self {
		return new self( $this->invoke( 'with_operation_guard', array( $guard ) ) );
	}

	public function with_native_mutation_callbacks( callable $begin, callable $complete ): self {
		return new self( $this->invoke( 'with_native_mutation_callbacks', array( $begin, $complete ) ) );
	}

	public function with_allow_mutable_automatic_updates( bool $allow = true ): self {
		return new self( $this->invoke( 'with_allow_mutable_automatic_updates', array( $allow ) ) );
	}

	public function with_release_source(
		string $source_identity,
		string $web_origin,
		callable $list_releases,
		callable $resolve_release,
		?string $canonical_update_uri = null
	): self {
		return new self(
			$this->invoke(
				'with_release_source',
				array( $source_identity, $web_origin, $list_releases, $resolve_release, $canonical_update_uri )
			)
		);
	}

	public function has_registered_target( string $target_type, string $installed_package_identity ): bool {
		$callable = array( $this->registrar, 'has_registered_target' );
		if ( ! is_callable( $callable ) ) {
			throw new RuntimeException( 'The managed release updater runtime cannot query registered targets.' );
		}

		return true === Closure::fromCallable( $callable )( $target_type, $installed_package_identity );
	}

	/** Return null when the selected runtime cannot install the live admission fence. */
	public function with_descriptor_admission( callable $descriptor_admission ): ?self {
		$callable = array( $this->registrar, 'with_descriptor_admission' );
		if ( ! is_callable( $callable ) ) {
			return null;
		}
		try {
			$result = Closure::fromCallable( $callable )( $descriptor_admission );
		} catch ( \Throwable ) {
			return null;
		}

		return is_object( $result ) ? new self( $result ) : null;
	}

	public function plugin( mixed ...$arguments ): object {
		return $this->invoke( 'plugin', $arguments );
	}

	public function theme( mixed ...$arguments ): object {
		return $this->invoke( 'theme', $arguments );
	}

	public function releases( mixed ...$arguments ): object {
		return $this->invoke( 'releases', $arguments );
	}

	/** @param array<array-key, mixed> $arguments */
	private function invoke( string $method, array $arguments ): object {
		$callable = array( $this->registrar, $method );
		if ( ! is_callable( $callable ) ) {
			throw new LogicException( 'The selected release updater registrar is incompatible.' );
		}

		$result = Closure::fromCallable( $callable )( ...$arguments );
		if ( ! is_object( $result ) ) {
			throw new LogicException( 'The selected release updater registrar returned an invalid handle.' );
		}

		return $result;
	}
}
