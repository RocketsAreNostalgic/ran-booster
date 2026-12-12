<?php
/**
 * Untrusted prospective release input normalization and exact facade projection.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseFacade;
use RAN\Admin\PackageConnectionEligibility;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\Admin\MetadataRules;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use Throwable;

/** @internal Owns untrusted prospective values, result projection and exact facade calls. */
final class ProspectiveReleaseOperations {
	/** @var \Closure(string, array<string, mixed>, string): \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult */
	private readonly \Closure $read_candidates;

	/** @param callable(string, array<string, mixed>, string): \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult $read_candidates */

	public function __construct( private readonly ProspectiveReleaseFacade $prospective, callable $read_candidates ) {

		$this->read_candidates = \Closure::fromCallable( $read_candidates );
	}


	public function nonce_action( string $operation, string $type, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL, ?string $expected_identifier = null, bool $connect = false ): string {
		if ( $connect && $this->prospective instanceof NativeProspectiveReleaseFacade ) {
			return $this->prospective->nonce_action( $operation, $type, $expected_identifier, $initial_policy, true );
		}
		return $this->prospective->nonce_action( $operation, $type, $expected_identifier, $initial_policy );
	}

	/** @return list<string> */

	public function supported_provider_codes( string $type ): array {
		return $this->prospective->supported_provider_codes( $type );
	}

	/**
	 * Return the supported prospective provider codes that also expose one-shot acquisition.
	 *
	 * @return list<string>
	 */
	public function one_shot_provider_codes( string $type ): array {
		return $this->prospective instanceof NativeProspectiveReleaseFacade
			? $this->prospective->one_shot_provider_codes( $type )
			: array();
	}

	/**
	 * @param array<string, mixed> $repository
	 * @return array{type:string,identifier:string,code:string,successful:bool,data:array<mixed>}
	 */

	public function list_candidates( string $type, array $repository, string $channel ): array {
		$outcome    = static fn ( string $code, bool $successful, array $data = array() ): array => array(
			'type'       => in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'plugin',
			'identifier' => '',
			'code'       => $code,
			'successful' => $successful,
			'data'       => $data,
		);
		$repository = $this->normalize_prospective_repository( $repository );
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || null === $repository || ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return $outcome( 'invalid_request', false );
		}
		try {
			$result = ( $this->read_candidates )( $type, $repository, $channel );
		} catch ( Throwable ) {
			return $outcome( 'unable_to_check', false );
		}
		$data  = $this->normalize_candidate_list_data( $result->data() );
		$codes = array( 'runtime_unsupported', 'unsupported_provider', 'no_releases', 'unable_to_check' );
		if ( ! $result->successful() && in_array( $result->code(), $codes, true ) ) {
			if ( 'no_releases' === $result->code() && isset( $data['candidates'] ) && array() === $data['candidates'] && ( $data['channel'] ?? $channel ) === $channel ) {
				return $outcome( 'no_releases', false, $data );
			}
			$facts = 'unable_to_check' === $result->code()
				? $this->normalize_unable_to_check_data( $result->data() )
				: array();

			return $outcome( $result->code(), false, $facts );
		}
		if ( $result->successful() && 'release_candidates_available' === $result->code() && isset( $data['candidates'] ) && count( $data['candidates'] ) > 0 && count( $data['candidates'] ) <= 8 && ( ! isset( $data['channel'] ) || hash_equals( $channel, (string) $data['channel'] ) ) ) {
			foreach ( $data['candidates'] as $index => $candidate ) {
				$proof = $this->listing_proof(
					$type,
					$repository,
					$channel,
					$candidate['release_id'],
					$candidate['tag'],
					$candidate['artifact_identity'] ?? '',
					$candidate['artifact_sha256'] ?? ''
				);
				if ( '' === $proof ) {
					return $outcome( 'operation_failed', false );
				}
				$data['candidates'][ $index ]['listing_proof'] = $proof;
			}

			return $outcome( 'release_candidates_available', true, $data );
		}
		return $outcome( 'operation_failed', false );
	}

	/**
	 * @param array<string, mixed> $untrusted_repository
	 * @return array{type:string,identifier:string,code:string,successful:bool,data:array<string,mixed>}
	 */
	public function execute(
		string $operation,
		string $type,
		array $untrusted_repository,
		string $release_id,
		string $tag,
		string $fingerprint,
		string $channel,
		string $nonce,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		?string $connect_identifier = null,
		bool $confirm_older = false,
		bool $confirm_replace = false,
		string $expected_artifact_identity = '',
		string $expected_artifact_sha256 = '',
		string $listing_proof = ''
	): array {
		$outcome = static fn ( string $code, bool $successful, array $data = array() ): array => array(
			'type'       => in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'plugin',
			'identifier' => is_string( $data['identifier'] ?? null ) ? $data['identifier'] : '',
			'code'       => $code,
			'successful' => $successful,
			'data'       => $data,
		);

		if ( ! in_array( $operation, array( 'inspect', 'install', 'install_one_shot' ), true ) ) {
			return $outcome( 'invalid_request', false );
		}

		$repository = $this->normalize_prospective_repository( $untrusted_repository );
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| null === $repository
			|| ! in_array( $channel, array( 'stable', 'prerelease' ), true )

			|| ! $this->valid_release_id( $release_id )
			|| ! $this->valid_release_tag( $tag )
			|| ( 'install' === $operation && ! $this->valid_fingerprint( $fingerprint ) )
			|| ( 'install_one_shot' === $operation && null !== $connect_identifier )
			|| ( 'install_one_shot' !== $operation && ( '' !== $expected_artifact_identity || '' !== $expected_artifact_sha256 || '' !== $listing_proof ) )
			|| ( '' !== $expected_artifact_identity && ! $this->valid_artifact_identity( $expected_artifact_identity ) )
			|| ( '' !== $expected_artifact_sha256 && ! $this->valid_artifact_sha256( $expected_artifact_sha256 ) )
			|| ( null !== $connect_identifier && ! PackageConnectionEligibility::is_supported_identifier( $type, $connect_identifier ) ) ) {
			return $outcome( 'invalid_request', false );
		}

		if ( 'install_one_shot' === $operation ) {
			if ( ! $this->prospective instanceof NativeProspectiveReleaseFacade
				|| ! in_array( $repository['provider'], $this->prospective->one_shot_provider_codes( $type ), true ) ) {
				return $outcome( 'unsupported_provider', false );
			}
			$expected_proof = $this->listing_proof(
				$type,
				$repository,
				$channel,
				$release_id,
				$tag,
				$expected_artifact_identity,
				$expected_artifact_sha256
			);
			if ( '' === $listing_proof
				|| strlen( $listing_proof ) > 128
				|| '' === $expected_proof
				|| ! hash_equals( $expected_proof, $listing_proof ) ) {
				return $outcome( 'invalid_request', false );
			}
			$result = $this->prospective->install_one_shot(
				$type,
				$repository,
				$release_id,
				$tag,
				$channel,
				$nonce,
				null,
				$initial_policy,
				'' === $expected_artifact_identity ? null : $expected_artifact_identity,
				'' === $expected_artifact_sha256 ? null : $expected_artifact_sha256
			);
		} elseif ( null !== $connect_identifier ) {
			if ( ! $this->prospective instanceof NativeProspectiveReleaseFacade ) {
				return $outcome( 'unsupported_provider', false );
			}
			$result = match ( $operation ) {
				'inspect' => $this->prospective->inspect( $type, $repository, $release_id, $tag, $channel, $nonce, $connect_identifier, $initial_policy ),
				'install' => $this->prospective->install( $type, $repository, $release_id, $tag, $fingerprint, $channel, $nonce, $connect_identifier, $initial_policy, true, $confirm_older, $confirm_replace ),
			};
		} else {
			$result = match ( $operation ) {
				'inspect' => $this->prospective->inspect( $type, $repository, $release_id, $tag, $channel, $nonce ),
				'install' => $this->prospective->install( $type, $repository, $release_id, $tag, $fingerprint, $channel, $nonce, null, $initial_policy ),
			};
		}
		$code       = $result->code();
		$data       = $this->normalize_prospective_data( $result->data() );
		$successful = $result->successful();
		if ( ! $this->valid_prospective_result( $operation, $code, $successful, $data, null !== $connect_identifier )
			|| ( isset( $data['channel'] ) && ! hash_equals( $channel, (string) $data['channel'] ) )
			|| ( 'inspect' === $operation
				&& $successful

				&& ( ( $data['release_id'] ?? null ) !== $release_id
					|| ! hash_equals( $tag, (string) ( $data['tag'] ?? '' ) ) ) ) ) {
			return $outcome( 'operation_failed', false );
		}
		$rejection_reason = $result->data()['rejection_reason'] ?? null;
		if ( ! $successful && 'release_invalid' === $code && is_string( $rejection_reason ) ) {
			$allowed_reasons = match ( $operation ) {
				'inspect'          => NativeProspectiveReleaseFacade::INSPECTION_REJECTION_REASONS,
				'install_one_shot' => NativeProspectiveReleaseFacade::ONE_SHOT_REJECTION_REASONS,
				default            => array(),
			};
			if ( in_array( $rejection_reason, $allowed_reasons, true ) ) {
				$data['rejection_reason'] = $rejection_reason;
			}
		}
		if ( ! $successful && 'unable_to_check' === $code ) {
			$data += $this->normalize_unable_to_check_data( $result->data() );
		}

		if ( 'inspect' === $operation && $successful ) {
			if ( null !== $connect_identifier ) {
				$data['working_copy'] = true === ( $result->data()['working_copy'] ?? false );
				$data['is_older']     = true === ( $result->data()['is_older'] ?? false );
			}
			$data['install_nonce'] = wp_create_nonce( $this->nonce_action( 'install', $type, $initial_policy, $connect_identifier, null !== $connect_identifier ) );
		}

		return $outcome( $code, $successful, $data );
	}

	/**
	 * Stateless HMAC binding a listed candidate's identity and artifact evidence to the current user (#1434).
	 *
	 * @param array<string, string> $repository
	 */
	private function listing_proof(
		string $type,
		array $repository,
		string $channel,
		string $release_id,
		string $tag,
		string $artifact_identity,
		string $artifact_sha256
	): string {
		$payload = wp_json_encode(
			array(
				'v1',
				get_current_user_id(),
				$type,
				$repository['provider'] ?? '',
				strtolower( trim( wp_unslash( $repository['repository'] ?? '' ) ) ),
				trim( wp_unslash( $repository['provider_repository_id'] ?? '' ) ),
				$channel,
				$release_id,
				$tag,
				$artifact_identity,
				$artifact_sha256,
			)
		);
		if ( ! is_string( $payload ) ) {
			return '';
		}

		return wp_hash( 'ran_booster_prospective_listing_proof|' . $payload, 'nonce' );
	}

	/**
	 * @param array<mixed> $data
	 * @return array{candidates?:list<array{release_id:string,tag:string,version:string,prerelease:bool,published_at:string,expected_asset_names:list<string>,artifact_identity?:string,artifact_sha256?:string,publication_immutable?:?bool,provenance_verified?:?bool}>,channel?:string,search_exhausted?:?bool,diagnostics?:array{scanned_count:int,dropped_count:int,drops:list<array{reason:string,tag:?string}>,truncated:bool}|null}
	 */
	private function normalize_candidate_list_data( array $data ): array {
		$raw_candidates = is_array( $data['candidates'] ?? null ) ? $data['candidates'] : null;
		if ( null === $raw_candidates || count( $raw_candidates ) > 8 ) {
			return array();
		}
		$candidates = array();
		foreach ( $raw_candidates as $raw_candidate ) {
			if ( ! is_array( $raw_candidate ) ) {
				return array();
			}
			$release_id            = $raw_candidate['release_id'] ?? null;
			$tag                   = $raw_candidate['tag'] ?? null;
			$version               = $raw_candidate['version'] ?? null;
			$preview               = $raw_candidate['prerelease'] ?? null;
			$published             = $raw_candidate['published_at'] ?? null;
			$assets                = $raw_candidate['expected_asset_names'] ?? null;
			$has_artifact_identity = array_key_exists( 'artifact_identity', $raw_candidate );
			$has_artifact_sha256   = array_key_exists( 'artifact_sha256', $raw_candidate );
			$has_immutable         = array_key_exists( 'publication_immutable', $raw_candidate );
			$has_provenance        = array_key_exists( 'provenance_verified', $raw_candidate );
			$artifact_identity     = $has_artifact_identity ? $raw_candidate['artifact_identity'] : '';
			$artifact_sha256       = $has_artifact_sha256 ? $raw_candidate['artifact_sha256'] : '';
			$publication_immutable = $has_immutable ? $raw_candidate['publication_immutable'] : null;
			$provenance_verified   = $has_provenance ? $raw_candidate['provenance_verified'] : null;
			if ( ! $this->valid_release_id( $release_id )
				|| ! $this->valid_release_tag( $tag )
				|| ! $this->valid_version( $version )
				|| ! is_bool( $preview )
				|| ! is_string( $published )
				|| strlen( $published ) > 40
				|| 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:.+-]{5,30}Z?\z/D', $published )
				|| ! is_array( $assets )
				|| count( $assets ) > 8
				|| ! is_string( $artifact_identity )
				|| ( '' !== $artifact_identity && ! $this->valid_artifact_identity( $artifact_identity ) )
				|| ! is_string( $artifact_sha256 )
				|| ( '' !== $artifact_sha256 && ! $this->valid_artifact_sha256( $artifact_sha256 ) )
				|| ( null !== $publication_immutable && ! is_bool( $publication_immutable ) )
				|| ( null !== $provenance_verified && ! is_bool( $provenance_verified ) ) ) {
				return array();
			}
			$asset_names = array();
			foreach ( $assets as $asset_name ) {
				if ( ! is_string( $asset_name )
					|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $asset_name ) ) {
					return array();
				}
				$asset_names[] = $asset_name;
			}
			$normalized = array(
				'release_id'           => $release_id,
				'tag'                  => $tag,
				'version'              => $version,
				'prerelease'           => $preview,
				'published_at'         => $published,
				'expected_asset_names' => $asset_names,
			);
			if ( $has_artifact_identity ) {
				$normalized['artifact_identity'] = $artifact_identity;
			}
			if ( $has_artifact_sha256 ) {
				$normalized['artifact_sha256'] = $artifact_sha256;
			}
			if ( $has_immutable ) {
				$normalized['publication_immutable'] = $publication_immutable;
			}
			if ( $has_provenance ) {
				$normalized['provenance_verified'] = $provenance_verified;
			}
			$candidates[] = $normalized;
		}
		$safe = array(
			'candidates'       => $candidates,
			'search_exhausted' => is_bool( $data['search_exhausted'] ?? null ) ? $data['search_exhausted'] : null,
			'diagnostics'      => RepositoryReleaseCandidateList::normalize_diagnostics( $data['diagnostics'] ?? null, projected: true ),
		);
		if ( isset( $data['channel'] )
			&& is_string( $data['channel'] )
			&& in_array( $data['channel'], array( 'stable', 'prerelease' ), true ) ) {
			$safe['channel'] = $data['channel'];
		}

		return $safe;
	}

	/**
	 * @param array<string, mixed> $repository
	 * @return array<string, string>|null
	 */
	private function normalize_prospective_repository( array $repository ): ?array {
		$allowed = array(
			'provider'                            => 32,
			'repository'                          => 201,
			'credential_id'                       => 64,
			'branch'                              => 191,
			'provider_repository_id'              => 191,
			'provider_repository_identity_source' => 16,
		);
		$safe    = array();
		foreach ( $allowed as $key => $maximum_bytes ) {
			if ( ! array_key_exists( $key, $repository ) ) {
				continue;
			}
			$value = $repository[ $key ];
			if ( ! is_string( $value )
				|| strlen( $value ) > $maximum_bytes
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				return null;
			}
			$safe[ $key ] = $value;
		}
		if ( ! isset( $safe['provider'], $safe['repository'] )
			|| 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $safe['provider'] )
			|| '' === $safe['repository']
			|| ( isset( $safe['credential_id'] )
				&& '' !== $safe['credential_id']
				&& 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $safe['credential_id'] ) )
			|| ( isset( $safe['provider_repository_identity_source'] )
				&& ! in_array( $safe['provider_repository_identity_source'], array( 'manual', 'picker' ), true ) ) ) {
			return null;
		}

		return $safe;
	}

	/**
	 * Normalize closed provider-failure and rate-limit metadata carried on an unable_to_check result.
	 *
	 * @param array<mixed> $raw_data
	 * @return array<string, mixed>
	 */
	private function normalize_unable_to_check_data( array $raw_data ): array {
		$facts            = array();
		$provider_failure = $raw_data['provider_failure'] ?? null;
		if ( is_string( $provider_failure ) && in_array( $provider_failure, ProviderFailure::REASONS, true ) ) {
			$facts['provider_failure'] = $provider_failure;
		}
		$provider = $raw_data['rate_limited_provider'] ?? null;
		if ( is_string( $provider ) && 1 === preg_match( '/\A[a-z0-9][a-z0-9_-]{0,31}\z/D', $provider ) ) {
			$facts['rate_limited_provider'] = $provider;
		}
		$rate_limit = $raw_data['rate_limit'] ?? null;
		if ( is_array( $rate_limit ) && ( null === ( $rate_limit['retry_at'] ?? null ) || is_int( $rate_limit['retry_at'] ) ) ) {
			// A label outside the registry's metadata contract is dropped, not the retry time; the
			// browser then names "the Git provider" and writes the sentence as text.
			$label               = $rate_limit['provider'] ?? null;
			$facts['rate_limit'] = array(
				'provider' => is_string( $label ) && strlen( $label ) <= MetadataRules::LABEL_LENGTH && 1 !== preg_match( '/[\x00-\x1F\x7F]/', $label ) ? $label : '',
				'retry_at' => $rate_limit['retry_at'] ?? null,
			);
		}

		return $facts;
	}

	/**
	 * @param array<mixed> $data
	 * @return array<string, mixed>
	 */
	private function normalize_prospective_data( array $data ): array {
		$allowed = array( 'release_id', 'tag', 'version', 'installed_version', 'commit', 'details_url', 'package_root', 'main_file', 'fingerprint', 'identifier', 'channel' );
		$safe    = array();
		foreach ( $allowed as $key ) {
			$value = $data[ $key ] ?? null;
			if ( is_string( $value )
				&& strlen( $value ) <= $this->prospective_value_limit( $key )
				&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				$valid = match ( $key ) {
					'release_id' => $this->valid_release_id( $value ),
					'tag' => $this->valid_release_tag( $value ),
					'version', 'installed_version' => $this->valid_version( $value ),
					'commit' => 1 === preg_match( '/\A[a-f0-9]{40}\z/D', $value ),
					'details_url' => $this->valid_details_url( $value ),
					'package_root' => $this->valid_package_root( $value ),
					'main_file' => $this->valid_main_file( $value ),
					'fingerprint' => $this->valid_fingerprint( $value ),
					'identifier' => $this->valid_identifier( $value ),
					'channel' => in_array( $value, array( 'stable', 'prerelease' ), true ),
				};
				if ( $valid ) {
					$safe[ $key ] = $value;
				}
			}
		}

		return $safe;
	}

	/** @param array<mixed> $data */
	private function valid_prospective_result( string $operation, string $code, bool $successful, array $data, bool $connect = false ): bool {
		$failure_codes = array(
			'forbidden',
			'unsupported_provider',
			'no_releases',
			'release_invalid',
			'release_changed',
			'release_repository_conflict',
			'release_unavailable',
			'package_identity_mismatch',
			'unable_to_check',
			'install_failed',
			'package_already_exists',
			'management_state_uncertain',
			'installed_but_unmanaged',
			'installation_cleanup_failed',
			'invalid_request',
			'wordpress_refused',
			'wordpress_failed',
			'wordpress_restored',
			'wordpress_uncertain',
			'operation_mismatch',
			'source_paused',
			'operation_in_progress',
			'connect_ineligible',
			'connect_not_confirmed',
			'connect_release_older',
			'working_copy_policy_required',
		);
		if ( ! $successful ) {
			if ( ! in_array( $code, $failure_codes, true )
				|| ( isset( $data['identifier'] ) && ! $this->valid_identifier( $data['identifier'] ) ) ) {
				return false;
			}
			if ( 'installed_but_unmanaged' === $code ) {
				return isset( $data['identifier'], $data['version'] )
					&& $this->valid_identifier( $data['identifier'] )
					&& $this->valid_version( $data['version'] );
			}
			if ( 'management_state_uncertain' === $code ) {
				return isset( $data['identifier'] ) && $this->valid_identifier( $data['identifier'] );
			}

			return true;
		}
		if ( 'inspect' === $operation ) {
			return 'release_ready' === $code
				&& isset(
					$data['release_id'],
					$data['tag'],
					$data['version'],
					$data['commit'],
					$data['details_url'],
					$data['package_root'],
					$data['main_file'],
					$data['fingerprint']
				)
				&& $this->valid_release_id( $data['release_id'] )
				&& $this->valid_release_tag( $data['tag'] )
				&& $this->valid_version( $data['version'] )
				&& is_string( $data['commit'] )
				&& 1 === preg_match( '/\A[a-f0-9]{40}\z/D', $data['commit'] )
				&& $this->valid_details_url( $data['details_url'] )
				&& $this->valid_package_root( $data['package_root'] )
				&& $this->valid_main_file( $data['main_file'] )
				&& $this->valid_fingerprint( $data['fingerprint'] );
		}

		if ( ! in_array( $operation, array( 'install', 'install_one_shot' ), true ) ) {
			return false;
		}
		if ( $connect ) {
			if ( 'install_one_shot' === $operation ) {
				return false;
			}
			if ( 'connected_unchanged' === $code ) {
				return isset( $data['identifier'] )
					&& $this->valid_identifier( $data['identifier'] )
					&& ( ! isset( $data['version'] ) || $this->valid_version( $data['version'] ) );
			}

			return 'connected' === $code
				&& isset( $data['identifier'], $data['version'] )
				&& $this->valid_identifier( $data['identifier'] )
				&& $this->valid_version( $data['version'] );
		}

		return 'installed' === $code
			&& isset( $data['identifier'], $data['version'] )
			&& $this->valid_identifier( $data['identifier'] )
			&& $this->valid_version( $data['version'] );
	}

	private function prospective_value_limit( string $key ): int {
		return match ( $key ) {
			'details_url' => 500,
			'identifier' => 255,
			'tag' => 100,
			'version', 'installed_version' => 64,
			'commit' => 40,
			'fingerprint' => 67,
			'channel' => 10,
			default => 191,
		};
	}

	private function valid_release_tag( mixed $tag ): bool {
		return is_string( $tag ) && 1 === preg_match( '/\A[^\x00-\x1F\x7F]{1,100}\z/D', $tag );
	}

	private function valid_release_id( mixed $release_id ): bool {
		return is_string( $release_id )
			&& 1 === preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $release_id );
	}

	private function valid_fingerprint( mixed $fingerprint ): bool {
		return is_string( $fingerprint ) && 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $fingerprint );
	}

	private function valid_artifact_identity( mixed $artifact_identity ): bool {
		return is_string( $artifact_identity )
			&& 1 === preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $artifact_identity );
	}

	private function valid_artifact_sha256( mixed $artifact_sha256 ): bool {
		return is_string( $artifact_sha256 ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $artifact_sha256 );
	}

	private function valid_version( mixed $version ): bool {
		return is_string( $version ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $version );
	}

	private function valid_package_root( mixed $package_root ): bool {
		return is_string( $package_root ) && PackageDirectory::is_valid_name( $package_root );
	}

	private function valid_main_file( mixed $main_file ): bool {
		return is_string( $main_file ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\.(?:php|css)\z/D', $main_file );
	}

	private function valid_identifier( mixed $identifier ): bool {
		return is_string( $identifier )
			&& '' !== $identifier
			&& strlen( $identifier ) <= 255
			&& 1 !== preg_match( '/[\x00-\x1F\x7F\\\\]/', $identifier )
			&& 1 !== preg_match( '#(?:\A|/)\.\.?(?:/|\z)#', $identifier );
	}

	private function valid_details_url( mixed $url ): bool {
		if ( ! is_string( $url )
			|| 1 === preg_match( '/[\x00-\x20\x7F]/', $url )
			|| false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );

		return is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& is_string( $parts['host'] ?? null )
			&& '' !== $parts['host']
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['port'] )
			&& ! isset( $parts['query'] )
			&& ! isset( $parts['fragment'] )
			&& is_string( $parts['path'] ?? null )
			&& str_starts_with( $parts['path'], '/' );
	}
}
