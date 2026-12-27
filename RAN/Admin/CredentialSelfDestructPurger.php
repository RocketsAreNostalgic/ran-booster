<?php
/**
 * Best-effort physical purger for expired encrypted repository credentials.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Logging\BoosterLogger;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\WordPress\ReleaseRecheck;

/**
 * Performs best-effort physical removal of credentials whose encrypted local
 * retention deadline has elapsed. SecretsFile independently withholds expired
 * material, so a failed cleanup can never keep a credential usable.
 */
final class CredentialSelfDestructPurger {

	public function __construct(
		private SecretsFile $secrets,
		private CredentialExpiryObservationStore $observations,
		private PublicRepositoryLookupProfileStore $public_lookup_profiles,
		private RepositoryBranchCheckEvidenceStore $branch_check_evidence
	) {
		$this->observations->read_material_tags_with( $this->secrets->credential_material_tag( ... ) );
	}

	/** Runs even when file changes are disallowed: removing expired credentials is protective (#1329). */
	public function purge(): void {
		if ( ! $this->request_allowed() ) {
			return;
		}

		try {
			$removed = $this->secrets->purge_expired_credentials();
			$purged  = false;
			foreach ( $removed as $provider => $ids ) {
				foreach ( $ids as $id ) {
					$purged = true;
					// One line per removed credential: its provider only, never its identifier.
					$this->log( 'Expired credential purged.', $provider );
					try {
						$this->observations->clear( $provider, $id );
					} catch ( \Throwable $failure ) {
						// Observation metadata is advisory. Continue clearing defaults, evidence, and conditional ETags.
						$this->log( 'Expired credential observation could not be cleared.', $provider, $failure );
					}
					try {
						$this->branch_check_evidence->bump_profile_generation( $provider, $id );
					} catch ( \Throwable $failure ) {
						// Evidence is advisory. Continue clearing an expired default profile.
						$this->log( 'Expired credential evidence could not be invalidated.', $provider, $failure );
					}
					try {
						if ( $id === $this->public_lookup_profiles->get( $provider ) ) {
							$this->public_lookup_profiles->set( $provider, null );
							$this->branch_check_evidence->bump_provider_generation( $provider );
						}
					} catch ( \Throwable $failure ) {
						// Expiry cleanup remains useful even if advisory evidence is unavailable.
						$this->log( 'Expired credential evidence could not be invalidated.', $provider, $failure );
					}
				}
			}
			if ( $purged ) {
				ReleaseRecheck::clear_conditional_etags();
			}
		} catch ( SecretsStorageUnavailable ) {
			// Read boundaries remain fail-closed. A site without usable encrypted storage reaches this on every
			// admin request and Installation diagnostics already report it, so it is not logged here.
			return;
		} catch ( \Throwable $failure ) {
			// Expiry cleanup must not interrupt ordinary WordPress bootstrap.
			$this->log( 'Expired credential purge failed.', null, $failure );
		}
	}

	/** Codes only: the operation, the provider and, for a failure, its class and code. */
	private function log( string $message, ?string $provider, ?\Throwable $failure = null ): void {
		$context = array_filter(
			array(
				'operation' => 'credential_purge',
				'provider'  => $provider,
			)
		);
		if ( null === $failure ) {
			BoosterLogger::log( $message, $context );
			return;
		}
		BoosterLogger::log_exception( $message, $failure, $context );
	}

	private function request_allowed(): bool {
		if ( $this->has_function( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}
		if ( $this->has_function( 'is_user_logged_in' ) && ! is_user_logged_in() ) {
			return false;
		}
		if ( $this->has_function( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		return true;
	}

	private function has_function( string $name ): bool {
		return function_exists( __NAMESPACE__ . '\\' . $name ) || function_exists( $name );
	}
}
