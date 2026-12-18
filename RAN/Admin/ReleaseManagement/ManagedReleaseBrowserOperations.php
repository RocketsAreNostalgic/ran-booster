<?php
/**
 * Revision-bound managed release browser discovery, inspection, and chosen-install operations.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

/**
 * @internal Projects only revision-bound managed release discovery and inspection.
 * @phpstan-type Candidate array{release_id:string,tag:string,version:string,prerelease:bool,published_at:string,version_relationship:string,artifact_identity?:string,artifact_sha256?:string,zip_count?:int,latest_eligible?:bool}
 */
final class ManagedReleaseBrowserOperations {
	public function __construct(
		private readonly NativeReleaseTrackingFacade $releases
	) {
	}

	/** @return array{code:string,successful:bool,data:array{candidates?:list<Candidate>,installed_version?:string,channel?:string,search_exhausted?:bool|null,diagnostics?:array<mixed>|null,rejection_reason?:string,provider_failure?:string,rate_limited_provider?:string,rate_limit?:array{provider:string,retry_at:int|null}|null}} */
	public function list_candidates( string $type, string $identifier, int $revision, string $channel, bool $on_branch = false ): array {
		if ( ! $this->valid_request( $type, $identifier, $revision, $channel ) ) {
			return $this->outcome( 'invalid_request' );
		}
		$source = $on_branch ? 'branch' : 'release_asset';
		$status = $this->releases->status( $type, $identifier );
		if ( $revision !== $status->source_revision() || $source !== $status->source() ) {
			return $this->outcome( 'source_changed' );
		}
		$candidates = $this->releases->list_candidates( $type, $identifier, $revision, $channel );
		if ( null === $candidates ) {
			$provider         = $this->releases->anonymous_rate_limit_provider();
			$data             = null === $provider ? array() : array( 'rate_limited_provider' => $provider );
			$provider_failure = $this->releases->lookup_provider_failure();
			if ( null !== $provider_failure && in_array( $provider_failure, ProviderFailure::REASONS, true ) ) {
				$data['provider_failure'] = $provider_failure;
			}
			$rate_limit = $this->releases->lookup_rate_limit();
			if ( null !== $rate_limit ) {
				$data['rejection_reason'] = 'rate_limited';
				$data['rate_limit']       = $rate_limit;
			}
			return $this->outcome( 'unable_to_check', false, $data );
		}
		$status = $this->releases->status( $type, $identifier );
		if ( $revision !== $status->source_revision() || $source !== $status->source() ) {
			return $this->outcome( 'source_changed' );
		}
		$eligible_candidates = $candidates->candidates;
		if ( array() === $eligible_candidates ) {
			return $this->outcome(
				'no_releases',
				true,
				array(
					'channel'           => $channel,
					'installed_version' => $status->installed_version(),
					'candidates'        => array(),
					'search_exhausted'  => $candidates->search_exhausted,
					'diagnostics'       => $candidates->diagnostics,
				)
			);
		}

		$projected = array_map( $this->candidate_projection( $status->installed_version(), $on_branch ), array_slice( $eligible_candidates, 0, 8 ) );
		if ( $on_branch ) {
			$latest = $status->eligible() && '' === ReleaseTrackingOperations::repository_blocker( $status )
				? self::latest_eligible_index( $projected, $channel, $status->installed_version() ) : null;
			foreach ( $projected as $index => $candidate ) {
				$projected[ $index ]['latest_eligible'] = $index === $latest;
			}
		}

		return $this->outcome(
			'release_candidates_available',
			true,
			array(
				'channel'           => $channel,
				'installed_version' => $status->installed_version(),
				'candidates'        => $projected,
				'search_exhausted'  => $candidates->search_exhausted,
				'diagnostics'       => $candidates->diagnostics,
			)
		);
	}

	/** @return array{code:string,successful:bool,data:array<mixed>} */
	public function inspect( string $type, string $identifier, int $revision, string $release_id, string $tag, string $channel, string $authorized_scope, bool $updates_forced_off = false ): array {
		if ( ! $this->valid_request( $type, $identifier, $revision, $channel )
			|| ! $this->valid_opaque( $release_id, 191 )
			|| ! $this->valid_opaque( $tag, 100 ) ) {
			return $this->outcome( 'invalid_request' );
		}

		$inspection = $this->releases->inspect_candidate( $type, $identifier, $revision, $release_id, $tag, $channel );
		if ( $authorized_scope !== $this->releases->nonce_action( 'inspect_candidate', $type, $identifier, $revision, $channel ) ) {
			return $this->outcome( 'source_changed' );
		}
		if ( null !== $inspection && ! $inspection->ready() && '' !== $inspection->reason_code() ) {
			$status = $this->releases->status( $type, $identifier );
			if ( $revision !== $status->source_revision() || 'release_asset' !== $status->source() ) {
				return $this->outcome( 'source_changed' );
			}
			$data   = array( 'rejection_reason' => $inspection->reason_code() );
			$compat = ManagedReleaseSourceBridge::decode_compatibility_requirements( $inspection->detail_text() );
			if ( '' !== $compat['requires_php'] ) {
				$data['requires_php'] = $compat['requires_php'];
			}
			if ( '' !== $compat['requires_wordpress'] ) {
				$data['requires_wordpress'] = $compat['requires_wordpress'];
			}
			if ( count( $inspection->rejection_reasons() ) > 1 ) {
				$data['rejection_reasons'] = $inspection->rejection_reasons();
			}
			if ( 'rate_limited' === $inspection->reason_code() ) {
				$provider_failure = $this->releases->lookup_provider_failure();
				if ( null !== $provider_failure && in_array( $provider_failure, ProviderFailure::REASONS, true ) ) {
					$data['provider_failure'] = $provider_failure;
				}
				$data['rate_limit'] = $this->releases->lookup_rate_limit();
				$provider           = $this->releases->anonymous_rate_limit_provider();
				if ( null !== $provider ) {
					$data['rate_limited_provider'] = $provider;
				}
			} elseif ( 'repository_identity_changed' === $inspection->reason_code() ) {
				$data['provider_failure'] = 'repository_identity_changed';
			}
			return $this->outcome( 'unable_to_check', false, $data );
		}
		if ( null === $inspection || ! $inspection->ready()
			|| ! hash_equals( $tag, $inspection->release_tag() ) ) {
			$data             = array();
			$provider_failure = $this->releases->lookup_provider_failure();
			if ( null === $inspection && null !== $provider_failure && in_array( $provider_failure, ProviderFailure::REASONS, true ) ) {
				$data['provider_failure'] = $provider_failure;
			}
			return $this->outcome( 'unable_to_check', false, $data );
		}
		$status = $this->releases->status( $type, $identifier );
		if ( $revision !== $status->source_revision() || 'release_asset' !== $status->source() ) {
			return $this->outcome( 'source_changed' );
		}

		$offered      = self::persisted_offer_version( $status );
		$relationship = self::version_relationship( $inspection->latest_version(), $status->installed_version() );
		$refusal      = $this->chosen_refusal( $status, $revision, $channel, $release_id, $inspection->latest_version(), $updates_forced_off );
		$has_artifact = '' !== $inspection->artifact_identity
			&& '' !== $inspection->artifact_sha256
			&& $inspection->release_identity() === $release_id;

		$chosen = array();
		if ( '' === $refusal && $has_artifact ) {
			$chosen             = array(
				'release_id'        => $release_id,
				'release_tag'       => $tag,
				'release_version'   => $inspection->latest_version(),
				'artifact_identity' => $inspection->artifact_identity,
				'artifact_sha256'   => $inspection->artifact_sha256,
				'installed_version' => $status->installed_version(),
			);
			$chosen['_wpnonce'] = wp_create_nonce( $this->chosen_action( $authorized_scope, $chosen ) );
		}

		$data = array(
			'tag'                  => $inspection->release_tag(),
			'version'              => $inspection->latest_version(),
			'details_url'          => $inspection->release_url(),
			'chosen_install'       => $chosen,
			'chosen_refusal'       => $refusal,
			'installed_version'    => $status->installed_version(),
			'version_relationship' => $relationship,
			'native_offer'         => array(
				'available'  => '' !== $offered,
				// The filtered WordPress offer supplies a version without an independently proven release identity.
				'release_id' => '',
				'version'    => $offered,
			),
		);
		if ( 'manual_required' === $refusal ) {
			$data['deployment_policy'] = $status->deployment_policy();
			if ( $has_artifact && in_array( $relationship, array( 'newer', 'same' ), true ) ) {
				$manual                 = array(
					'release_id'        => $release_id,
					'release_tag'       => $tag,
					'release_version'   => $inspection->latest_version(),
					'artifact_identity' => $inspection->artifact_identity,
					'artifact_sha256'   => $inspection->artifact_sha256,
					'installed_version' => $status->installed_version(),
					'switch_to_manual'  => '1',
				);
				$manual['_wpnonce']     = wp_create_nonce( $this->chosen_action( $authorized_scope, $manual ) );
				$data['manual_install'] = $manual;
			}
		}

		return $this->outcome( 'release_ready', true, $data );
	}

	/** @param array<string,mixed> $request */
	public function install_chosen( string $type, string $identifier, int $revision, string $channel, array $request, bool $updates_forced_off = false ): string {
		$chosen = array();
		foreach ( array( 'release_id', 'release_tag', 'release_version', 'artifact_identity', 'artifact_sha256', 'installed_version' ) as $key ) {
			if ( ! is_string( $request[ $key ] ?? null ) || ! $this->valid_opaque( $request[ $key ], 255 ) ) {
				return 'invalid_request';
			}
			$chosen[ $key ] = wp_unslash( $request[ $key ] );
		}
		$switch_to_manual = false;
		if ( array_key_exists( 'switch_to_manual', $request ) ) {
			if ( '1' !== $request['switch_to_manual'] ) {
				return 'invalid_request';
			}
			$switch_to_manual = true;
		}
		$nonce = $request['_wpnonce'] ?? null;
		if ( ! is_string( $nonce ) ) {
			return 'invalid_request';
		}
		$signed = $switch_to_manual ? $chosen + array( 'switch_to_manual' => '1' ) : $chosen;
		$scope  = $this->releases->nonce_action( 'inspect_candidate', $type, $identifier, $revision, $channel );
		if ( false === wp_verify_nonce( $nonce, $this->chosen_action( $scope, $signed ) ) ) {
			return 'invalid_request';
		}
		$relationship = self::version_relationship( $chosen['release_version'], $chosen['installed_version'] );
		if ( ! in_array( $relationship, array( 'same', 'newer', 'older' ), true ) ) {
			return 'invalid_request';
		}
		$older = 'older' === $relationship;
		if ( ! $switch_to_manual && $older && '1' !== ( $request['confirm_older'] ?? null ) ) {
			return 'invalid_request';
		}

		$check = function () use ( $type, $identifier, $revision, $channel, $chosen, $signed, $nonce, $updates_forced_off ): string {
			$status = $this->releases->status( $type, $identifier );
			$scope  = $this->releases->nonce_action( 'inspect_candidate', $type, $identifier, $revision, $channel );
			return match ( true ) {
				false === wp_verify_nonce( $nonce, $this->chosen_action( $scope, $signed ) ) => 'invalid_request',
				$status->installed_version() !== $chosen['installed_version'] => 'confirmation_changed',
				'' !== $this->chosen_refusal( $status, $revision, $channel, $chosen['release_id'], $chosen['release_version'], $updates_forced_off ) => 'invalid_request',
				default => '',
			};
		};

		$switched_to_manual = false;
		if ( $switch_to_manual ) {
			$status = $this->releases->status( $type, $identifier );
			if ( $status->installed_version() !== $chosen['installed_version'] ) {
				return 'confirmation_changed';
			}
			$refusal = $this->chosen_refusal( $status, $revision, $channel, $chosen['release_id'], $chosen['release_version'], $updates_forced_off );
			if ( '' !== $refusal && 'manual_required' !== $refusal ) {
				return match ( $refusal ) {
					'forced_off'     => 'chosen_forced_off',
					'source_changed' => 'source_changed',
					'blocked'        => 'chosen_blocked',
					'ineligible'     => 'chosen_ineligible',
					'self_target'    => 'chosen_self_target',
					'native_offer'   => 'chosen_native_offer',
					default          => 'invalid_request',
				};
			}
			if ( $older ) {
				return 'chosen_older_manual_required';
			}
			$policy_result = $this->releases->set_deployment_policy_manual( $type, $identifier, $revision, $channel );
			if ( ! in_array( $policy_result, array( 'changed', 'unchanged' ), true ) ) {
				return match ( $policy_result ) {
					'registration_failed'        => 'install_refused_manual_set',
					'lock_unavailable'           => 'chosen_lock_unavailable',
					'management_state_uncertain' => 'management_state_uncertain',
					'source_changed'             => 'source_changed',
					'blocked'                    => 'chosen_blocked',
					'ineligible'                 => 'chosen_ineligible',
					default                      => 'service_unavailable',
				};
			}
			$switched_to_manual = 'changed' === $policy_result;
		}

		$blocker = $check();
		if ( '' !== $blocker ) {
			if ( ! $switched_to_manual ) {
				return $blocker;
			}
			return 'confirmation_changed' === $blocker ? 'confirmation_changed_manual_set' : 'install_refused_manual_set';
		}

		try {
			$result = ManagedReleaseTargetRegistrar::install_release(
				$type,
				$identifier,
				$chosen['release_id'],
				$chosen['release_tag'],
				$older,
				$chosen['release_version'],
				array(
					'artifact_identity' => $chosen['artifact_identity'],
					'artifact_sha256'   => $chosen['artifact_sha256'],
					'installed_version' => $chosen['installed_version'],
				),
				static fn (): bool => '' === $check()
			);
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'Chosen release installation failed unexpectedly.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'chosen_release_install',
				)
			);
			$result = 'failed';
		}

		if ( $switched_to_manual ) {
			return match ( $result ) {
				'installed' => 'chosen_installed_manual_set',
				'confirmation_changed' => 'confirmation_changed_manual_set',
				'refused', 'policy_disabled', 'policy_forced_off', 'candidate_descriptor_mismatch', 'release_older' => 'install_refused_manual_set',
				default => 'install_failed_manual_set',
			};
		}

		return match ( $result ) {
			'installed' => 'chosen_installed',
			'confirmation_changed' => 'confirmation_changed',
			default => 'install_failed',
		};
	}

	/** @param array<string,string> $chosen */
	private function chosen_action( string $scope, array $chosen ): string {
		return 'ran_booster_install_chosen_' . hash( 'sha256', $scope . (string) wp_json_encode( $chosen, JSON_THROW_ON_ERROR ) );
	}

	private function chosen_refusal( ReleaseTrackingStatus $status, int $revision, string $channel, string $release_id, string $version, bool $updates_forced_off = false ): string {
		$core_file   = dirname( __DIR__, 3 ) . '/ran-booster.php';
		$core_base   = function_exists( __NAMESPACE__ . '\\plugin_basename' ) || function_exists( 'plugin_basename' )
			? plugin_basename( $core_file )
			: basename( dirname( $core_file ) ) . '/ran-booster.php';
		$core_target = 'plugin' === $status->type() && 0 === strcasecmp(
			ltrim( str_replace( '\\', '/', $status->identifier() ), '/' ),
			$core_base
		);
		if ( $core_target ) {
			return 'self_target';
		}
		if ( 'release_asset' !== $status->source() || $status->source_revision() !== $revision || $status->channel() !== $channel ) {
			return 'source_changed';
		}
		if ( '' !== ReleaseTrackingOperations::repository_blocker( $status ) ) {
			return 'blocked';
		}
		if ( ! $status->eligible() ) {
			return 'ineligible';
		}
		if ( $updates_forced_off ) {
			return 'forced_off';
		}
		$relationship = self::version_relationship( $version, $status->installed_version() );
		if ( ! in_array( $relationship, array( 'same', 'newer', 'older' ), true ) ) {
			return 'invalid';
		}
		$offered = self::persisted_offer_version( $status );
		if ( 'newer' === $relationship
			&& '' !== $offered
			&& ( '' !== $status->native_offer_release_id()
				? $release_id === $status->native_offer_release_id()
				: 'same' === self::version_relationship( $version, $offered ) ) ) {
			return 'native_offer';
		}
		if ( 'manual' !== $status->deployment_policy() ) {
			return 'manual_required';
		}
		return '';
	}

	/** The current native action uses WordPress's filtered offer. */
	public static function persisted_offer_version( ReleaseTrackingStatus $status ): string {
		return 'release_asset' === $status->source()
			&& $status->eligible()
			&& 'disabled' !== $status->deployment_policy()
			&& '' === ReleaseTrackingOperations::repository_blocker( $status )
			? ManagedReleaseTargetRegistrar::cached_offer_version( $status->type(), $status->identifier(), $status->installed_version() )
			: '';
	}

	/** @return \Closure(RepositoryReleaseCandidate):Candidate */
	private function candidate_projection( string $installed_version, bool $on_branch ): \Closure {
		return static fn ( RepositoryReleaseCandidate $candidate ): array => array(

			'release_id'           => $candidate->provider_release_id,
			'tag'                  => $candidate->tag,
			'version'              => $candidate->version,
			'prerelease'           => $candidate->prerelease,

			'published_at'         => $candidate->published_at,
			'version_relationship' => self::version_relationship( $candidate->version, $installed_version ),
		) + ( $on_branch ? array(
			'zip_count'         => count( $candidate->expected_asset_names ),
			'artifact_identity' => $candidate->artifact_identity,
			'artifact_sha256'   => $candidate->artifact_sha256,
		) : array() );
	}

	/** @param array<mixed> $candidate */
	public static function switch_asset_problem( array $candidate ): string {
		$count = $candidate['zip_count'] ?? null;
		if ( 1 !== $count ) {
			return 0 === $count ? 'package_asset_missing' : 'package_asset_ambiguous';
		}
		$id     = $candidate['artifact_identity'] ?? null;
		$digest = $candidate['artifact_sha256'] ?? null;
		$has_id = is_string( $id ) && 1 === preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $id ) && sanitize_text_field( $id ) === $id;
		$ok_sha = null === $digest || '' === $digest || ( is_string( $digest ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $digest ) );

		return $has_id && $ok_sha ? '' : 'invalid_release_assets';
	}

	/**
	 * Select the same metadata candidate for both the chooser and branch list.
	 *
	 * @param list<Candidate> $candidates Projected listing.
	 */
	private static function latest_eligible_index( array $candidates, string $channel, string $installed ): ?int {
		if ( ! class_exists( ReleaseVersion::class, false ) || '' === $installed || strlen( $installed ) > 64 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $installed ) || sanitize_text_field( $installed ) !== $installed ) {
			return null;
		}
		$latest = null;
		foreach ( $candidates as $index => $candidate ) {
			if ( 'stable' === $channel && $candidate['prerelease'] ) {
				continue;
			}
			foreach ( array(
				'release_id' => 191,
				'tag'        => 128,
				'version'    => 64,
			) as $key => $limit ) {
				$value = $candidate[ $key ];
				if ( '' === $value || strlen( $value ) > $limit || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) || sanitize_text_field( $value ) !== $value ) {
					return null;
				}
			}
			if ( ! in_array( ReleaseVersion::relationship( $candidate['version'], $installed ), array( 'same', 'newer', 'older' ), true ) ) {
				return null;
			}
			if ( '' === self::switch_asset_problem( $candidate ) && ( null === $latest || 1 === ReleaseVersion::compare( $candidate['version'], $candidates[ $latest ]['version'] ) ) ) {
				$latest = $index;
			}
		}
		return $latest;
	}

	private static function version_relationship( string $version, string $installed_version ): string {
		// The elected runtime supplies the comparator without loading a second copy here.
		return class_exists( ReleaseVersion::class, false ) ? ReleaseVersion::relationship( $version, $installed_version ) : 'invalid';
	}

	private function valid_request( string $type, string $identifier, int $revision, string $channel ): bool {
		return in_array( $type, array( 'plugin', 'theme' ), true )
			&& $this->valid_opaque( $identifier, 255 )
			&& $revision > 0
			&& in_array( $channel, array( 'stable', 'prerelease' ), true );
	}

	private function valid_opaque( string $value, int $maximum ): bool {
		return '' !== $value && strlen( $value ) <= $maximum && 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value );
	}

	/**
	 * @template TData of array<string,mixed>
	 * @param TData $data
	 * @return array{code:string,successful:bool,data:TData}
	 */
	private function outcome( string $code, bool $successful = false, array $data = array() ): array {
		return array(
			'code'       => $code,
			'successful' => $successful,
			'data'       => $data,
		);
	}
}
