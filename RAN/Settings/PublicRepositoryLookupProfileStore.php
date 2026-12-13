<?php
/**
 * Non-secret default profile store for public repository lookups.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Settings;

use RAN\Storage\AtomicStorage;
use RuntimeException;

/**
 * Stores the non-secret default profile identity for public repository lookup.
 *
 * Credential material remains in the provider secrets sidecar. This option
 * contains only exact provider and profile IDs and is deliberately not
 * autoloaded.
 */
class PublicRepositoryLookupProfileStore {

	public const OPTION_NAME = 'ran_booster_public_repository_lookup_profiles';

	public function get( string $provider ): ?string {
		$profiles = $this->all( $this->read_option() );

		return $profiles[ $provider ] ?? null;
	}

	/** Reads past the option cache, for a decision that grants or changes access. */
	public function get_fresh( string $provider ): ?string {
		return $this->all( $this->read_option( true ) )[ $provider ] ?? null;
	}

	public function set( string $provider, ?string $profile_id ): void {
		$this->replace( $provider, $profile_id, null );
	}

	/**
	 * Saves only while this provider's profile still equals $expected ('' for unset), checked against every fresh
	 * snapshot the write compares; another provider's concurrent change is retried as usual.
	 */
	public function set_if_current( string $provider, ?string $profile_id, string $expected ): bool {
		return $this->replace( $provider, $profile_id, $expected );
	}

	private function replace( string $provider, ?string $profile_id, ?string $expected_current ): bool {
		$this->require_provider_id( $provider );
		if ( null !== $profile_id ) {
			$this->require_profile_id( $profile_id );
		}

		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$expected = $this->read_option( true );
			$profiles = $this->all( $expected );
			if ( null !== $expected_current && ! hash_equals( $expected_current, $profiles[ $provider ] ?? '' ) ) {
				return false;
			}
			if ( null === $profile_id ) {
				unset( $profiles[ $provider ] );
			} else {
				$profiles[ $provider ] = $profile_id;
			}
			ksort( $profiles );
			if ( $expected === $profiles || $this->write_option( $expected, $profiles ) ) {
				return true;
			}
		}
		throw new RuntimeException( 'Booster could not save the public repository lookup preference.' );
	}

	protected function read_option( bool $fresh = false ): mixed {
		return AtomicStorage::read_option( self::OPTION_NAME, $fresh );
	}

	/** @param array<string, mixed> $replacement Canonical option document. */
	protected function write_option( mixed $expected, array $replacement ): bool {
		return AtomicStorage::compare_and_swap_option( self::OPTION_NAME, $expected, $replacement );
	}

	/**
	 * @return array<string, string>
	 */
	private function all( mixed $document ): array {
		$profiles = array();

		foreach ( is_array( $document ) ? $document : array() as $provider => $profile_id ) {
			if ( ! is_string( $provider ) || ! is_string( $profile_id ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/^[a-z][a-z0-9-]{0,31}$/D', $provider )
				|| 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $profile_id ) ) {
				continue;
			}

			$profiles[ $provider ] = $profile_id;
		}

		return $profiles;
	}

	private function require_provider_id( string $provider ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9-]{0,31}$/D', $provider ) ) {
			throw new RuntimeException( 'Booster cannot save a public lookup preference for this provider.' );
		}
	}

	private function require_profile_id( string $profile_id ): void {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $profile_id ) ) {
			throw new RuntimeException( 'Booster cannot save this public repository lookup profile.' );
		}
	}
}
