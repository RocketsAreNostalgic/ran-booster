<?php
/**
 * Protocol-13 fake release session helper for FakeProtocol13ReleaseBridge.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use Closure;
use RuntimeException;

/**
 * Named release session double returning Protocol-13 list/inspect/acquire envelopes.
 */
final class FakeProtocol13ReleaseSession {

	/**
	 * @param array<string, mixed>                                                                                                       $context
	 * @param (Closure(string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null                          $list_override
	 * @param (Closure(string, string, string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null          $inspect_override
	 * @param (Closure(string, string, string, string, string, string, ?string, array<string, mixed>, mixed): array<string, mixed>)|null $acquire_override
	 */
	public function __construct(
		private readonly array $context,
		private readonly Closure $list_closure,
		private readonly Closure $resolve_closure,
		private readonly ?Closure $list_override,
		private readonly ?Closure $inspect_override,
		private readonly ?Closure $acquire_override
	) {
	}

	/**
	 * @param array<string, mixed> $conditional
	 * @return array<string, mixed>
	 */
	public function list( array $conditional = array() ): array {
		$raw = ( $this->list_closure )( $conditional, true );
		if ( null !== $this->list_override ) {
			return ( $this->list_override )(
				(string) $this->context['provider'],
				(string) $this->context['target_type'],
				(string) $this->context['locator'],
				(string) $this->context['channel'],
				$this->context,
				$raw
			);
		}
		if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
			return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'not_applicable', 'list' );
		}
		$candidates = array();
		foreach ( is_array( $raw['candidates'] ?? null ) ? $raw['candidates'] : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( true === ( $item['draft'] ?? false ) ) {
				continue;
			}
			$tag          = (string) ( $item['tag'] ?? '' );
			$version      = is_string( $item['version'] ?? null ) && '' !== $item['version'] ? $item['version'] : ltrim( $tag, 'vV' );
			$candidate    = array(
				'release_identity'      => (string) ( $item['release_identity'] ?? '' ),
				'tag'                   => $tag,
				'version'               => $version,
				'prerelease'            => (bool) ( $item['prerelease'] ?? false ),
				'published_at'          => (string) ( $item['published_at'] ?? '2026-08-17T12:00:00Z' ),
				'expected_asset_names'  => is_array( $item['expected_asset_names'] ?? null ) ? $item['expected_asset_names'] : array(),
				'details_url'           => (string) ( $item['details_url'] ?? ( $this->context['canonical_update_uri'] . '/releases/tag/' . rawurlencode( $tag ) ) ),
				'artifact_identity'     => (string) ( $item['artifact_identity'] ?? '' ),
				'artifact_sha256'       => is_string( $item['artifact_sha256'] ?? null ) ? $item['artifact_sha256'] : '',
				'publication_immutable' => $item['publication_immutable'] ?? null,
				'provenance_verified'   => $item['provenance_verified'] ?? ( $item['publication_immutable'] ?? null ),
			);
			$candidates[] = $candidate;
		}
		$value = array(
			'candidates'   => $candidates,
			'not_modified' => (bool) ( $raw['not_modified'] ?? false ),
		);
		if ( array_key_exists( 'search_exhausted', $raw ) ) {
			$value['search_exhausted'] = $raw['search_exhausted'];
		}
		if ( array_key_exists( 'diagnostics', $raw ) ) {
			$value['diagnostics'] = $raw['diagnostics'];
		}

		return array(
			'ok'             => true,
			'code'           => 'releases_listed',
			'value'          => $value,
			'retry_after'    => null,
			'cleanup_status' => 'not_applicable',
			'rejections'     => null,
			'fault'          => null,
		);
	}

	/** @return array<string, mixed> */
	public function inspect( string $release_identity, string $tag ): array {
		$raw = ( $this->resolve_closure )( $release_identity, $tag );
		if ( null !== $this->inspect_override ) {
			return ( $this->inspect_override )(
				(string) $this->context['provider'],
				(string) $this->context['target_type'],
				(string) $this->context['locator'],
				$release_identity,
				$tag,
				(string) $this->context['channel'],
				$this->context,
				$raw
			);
		}
		if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
			return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete', 'resolve' );
		}

		return array(
			'ok'             => true,
			'code'           => 'release_inspected',
			'value'          => FakeProtocol13ReleaseBridge::inspection_facts( $this->context, $raw ),
			'retry_after'    => null,
			'cleanup_status' => 'complete',
			'rejections'     => null,
			'fault'          => null,
		);
	}

	/** @return array<string, mixed> */
	public function acquire( string $release_identity, string $tag, ?string $expected_fingerprint = null ): array {
		$raw = ( $this->resolve_closure )( $release_identity, $tag );
		if ( null !== $this->acquire_override ) {
			return ( $this->acquire_override )(
				(string) $this->context['provider'],
				(string) $this->context['target_type'],
				(string) $this->context['locator'],
				$release_identity,
				$tag,
				(string) $this->context['channel'],
				$expected_fingerprint,
				$this->context,
				$raw
			);
		}
		if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
			return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete', 'resolve' );
		}
		$facts = FakeProtocol13ReleaseBridge::inspection_facts( $this->context, $raw );
		if ( null !== $expected_fingerprint && ! hash_equals( $expected_fingerprint, (string) $facts['fingerprint'] ) ) {
			return FakeProtocol13ReleaseBridge::failure_envelope(
				array(
					'ok'   => false,
					'code' => 'release_changed',
				),
				'complete'
			);
		}
		$temp_path = tempnam( sys_get_temp_dir(), 'ran-fake-p13-' );
		if ( false === $temp_path ) {
			throw new RuntimeException( 'Could not allocate temporary fake release artifact.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only artifact fixture.
		file_put_contents( $temp_path, 'fake-protocol-13-archive' );
		$artifact = new class( $temp_path ) {
			private bool $discarded = false;

			public function __construct( private readonly string $path ) {
			}

			/** @param callable(string): mixed $callback */
			public function inspect( callable $callback ): mixed {
				if ( $this->discarded || ! is_file( $this->path ) ) {
					throw new RuntimeException( 'Temporary fake artifact is unavailable.' );
				}

				return $callback( $this->path );
			}

			public function discard(): bool {
				if ( $this->discarded ) {
					return true;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
				$this->discarded = ! file_exists( $this->path ) || unlink( $this->path );

				return $this->discarded;
			}
		};

		return array(
			'ok'             => true,
			'code'           => 'release_acquired',
			'value'          => array(
				'inspection' => $facts,
				'artifact'   => $artifact,
			),
			'retry_after'    => null,
			'cleanup_status' => 'retained',
			'rejections'     => null,
			'fault'          => null,
		);
	}
}
