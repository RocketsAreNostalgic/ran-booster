<?php

declare(strict_types=1);

namespace RAN\Admin;

use DateTimeImmutable;
use DateTimeZone;
use RAN\AdoptionIdentity;
use RAN\Activity\ActivityStore;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityProgress;
use RAN\Activity\RecordedActivityOperation;
use RAN\Activity\ProgressOnly;
use RAN\Deployment\DeploymentOutcome;
use RAN\Package;
use RAN\RepositoryProvider\ProviderFailure;
use RuntimeException;

/**
 * Bounded, non-secret evidence that an administrator explicitly checked a
 * package branch. It is a historical observation, never deployment authority.
 *
 * @phpstan-type StoredBranchCheckOutcome 'verified'|'subdirectory_unavailable'|'subdirectory_unverified'|'unable_to_check'|'provider_unavailable'|'branch_unavailable'|'branch_redirected'|'credential_rejected'|'credential_expired'|'credential_unavailable'|'access_denied'|'not_found_or_no_access'|'repository_changed'|'rate_limited'|'provider_unreachable'
 * @phpstan-type BranchCheckOutcome StoredBranchCheckOutcome|'subdirectory_deferred'
 */
class RepositoryBranchCheckEvidenceStore {

	public const OPTION_NAME = 'ran_booster_repository_branch_check_evidence';

	private const MAX_RECORDS = 200;

	/** Every result a check can end with; a stored record keeps the last one, passing or not. */
	public const OUTCOMES = array(
		'verified',
		'subdirectory_unavailable',
		'subdirectory_unverified',
		'unable_to_check',
		'provider_unavailable',
		'branch_unavailable',
		'branch_redirected',
		'credential_rejected',
		'credential_expired',
		'credential_unavailable',
		'access_denied',
		'not_found_or_no_access',
		'repository_changed',
		'rate_limited',
		'provider_unreachable',
	);

	/**
	 * Deployment outcome codes that reflect repository/provider reachability for branch-check evidence.
	 *
	 * @var list<string>
	 */
	public const DEPLOYMENT_EVIDENCE_CODES = array(
		DeploymentOutcome::CODE_DEPLOYED,
		DeploymentOutcome::CODE_NO_CHANGE,
		DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED,
		DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE,
		DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED,
		DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING,
		DeploymentOutcome::CODE_PROVIDER_REFERENCE_UNAVAILABLE,
		DeploymentOutcome::CODE_PROVIDER_REDIRECTED,
		DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED,
		DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
		DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE,
		DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID,
		DeploymentOutcome::CODE_PROVIDER_FAILED,
	);

	private ?ActivityStore $activity = null;
	/** @var array<string,array{id:?int,profile:string,target:string,nonce:string}> */
	private array $pending                    = array();
	private ?string $last_recorded_checked_at = null;

	public function __construct( ?ActivityStore $activity = null ) {
		$this->activity = $activity;
	}

	private function activity_store(): ActivityStore {
		return $this->activity ??= new ActivityStore();
	}

	/** Clear the verification fence before optional reporting or remote work. */
	public function begin_check( string $type, Package $package, ?string $profile_id ): ActivityProgress {
		$this->last_recorded_checked_at = null;
		$key                            = $this->key( $type, $package );
		$nonce                          = bin2hex( random_bytes( 16 ) );
		$target                         = $this->target_fingerprint( $package );
		$profile                        = $this->profile_fingerprint( $package, $profile_id );
		$this->mutate(
			static function ( array $all ) use ( $key, $nonce ): array {
				unset( $all['records'][ $key ] );
				$all['records'][ $key ] = array( 'nonce' => $nonce );
				if ( count( $all['records'] ) > self::MAX_RECORDS ) {
					array_shift( $all['records'] );
				}
				return $all;
			}
		);
		$this->pending[ $key ] = array(
			'id'      => $this->activity_store()->begin(
				(string) $package->get_provider_code(),
				new ActivityRequest( 'branch.check', $package->get_repository()->reference, $type, (string) $package->get_identifier() ),
				$this->activity_context( $type, $package, 'branch.check' )
			),
			'profile' => $profile,
			'target'  => $target,
			'nonce'   => $nonce,
		);
		return new ProgressOnly( new RecordedActivityOperation( $this->activity_store(), $this->pending[ $key ]['id'] ) );
	}

	/**
	 * Freeze the same source and credential-generation binding used by checks.
	 *
	 * @return array{subject_type: string, subject_identity: string, adoption_token: ?string, context: string, purpose: string, provenance: string, actor: int}
	 */
	public function activity_context( string $type, Package $package, string $purpose ): array {
		return array(
			'subject_type'     => $type,
			'subject_identity' => (string) $package->get_identifier(),
			'adoption_token'   => AdoptionIdentity::of( $package ),
			'context'          => hash( 'sha256', $this->target_fingerprint( $package, true ) . ':' . $this->all()['generation'] ),
			'purpose'          => $purpose,
			'provenance'       => 'core',
			'actor'            => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
		);
	}

	/**
	 * Map a typed provider failure to the closed branch-check outcome vocabulary.
	 *
	 * @return StoredBranchCheckOutcome
	 */
	public static function outcome_from_failure( ?ProviderFailure $failure ): string {
		if ( null === $failure ) {
			return 'unable_to_check';
		}

		return match ( $failure->reason ) {
			'ref_not_found', 'repository_no_default_branch' => 'branch_unavailable',
			'redirect_blocked' => 'branch_redirected',
			'credential_rejected', 'credential_format_invalid' => 'credential_rejected',
			'credential_expired' => 'credential_expired',
			'credential_missing', 'credential_store_unavailable' => 'credential_unavailable',
			'permission_denied' => 'access_denied',
			'repository_not_found_or_no_access', 'repository_not_found', 'owner_not_found' => 'not_found_or_no_access',
			'repository_identity_changed' => 'repository_changed',
			'rate_limited', 'rate_limited_secondary' => 'rate_limited',
			'http_timeout', 'dns_failed', 'tls_failed', 'blocked_by_site', 'transport_other', 'http_5xx', 'response_invalid', 'response_too_large' => 'provider_unreachable',
			default => 'unable_to_check',
		};
	}

	/**
	 * Map a terminal branch-update deployment attempt outcome code that reflects repository/provider
	 * reachability into the shared branch-check outcome vocabulary, or null for local/policy outcomes.
	 *
	 * Callers must exclude non-update, selected-commit, and expected-identifier attempts (the local
	 * updater-capability emitters of `provider_unavailable`) before calling this helper.
	 *
	 * @param bool $branch_ref_requested True when `requested_ref` was the tracking branch itself rather than a commit SHA.
	 * @return StoredBranchCheckOutcome|null
	 */
	public static function outcome_from_deployment_code( string $code, bool $branch_ref_requested = true ): ?string {
		return match ( $code ) {
			DeploymentOutcome::CODE_DEPLOYED, DeploymentOutcome::CODE_NO_CHANGE => 'verified',
			DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED => 'credential_rejected',
			DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE => 'credential_unavailable',
			DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED => 'access_denied',
			DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING => 'not_found_or_no_access',
			DeploymentOutcome::CODE_PROVIDER_REFERENCE_UNAVAILABLE => $branch_ref_requested ? 'branch_unavailable' : null,
			DeploymentOutcome::CODE_PROVIDER_REDIRECTED => 'branch_redirected',
			DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED => 'repository_changed',
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED => 'rate_limited',
			DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE => 'provider_unreachable',
			DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, DeploymentOutcome::CODE_PROVIDER_FAILED => 'unable_to_check',
			default => null,
		};
	}

	/** Parse a UTC ISO-8601 timestamp (`Y-m-d\TH:i:s\Z`) to Unix seconds, or null if invalid. */
	public static function utc_timestamp( ?string $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value ) ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new DateTimeZone( 'UTC' ) );

		return $parsed instanceof DateTimeImmutable && $parsed->format( 'Y-m-d\TH:i:s\Z' ) === $value
			? $parsed->getTimestamp()
			: null;
	}

	/**
	 * Resolve a site-local `Y-m-d H:i:s` timestamp into its `[earliest, latest]` UTC Unix-second bounds.
	 *
	 * During a DST fall-back overlap, the same wall-clock string maps to two distinct UTC instants; returning
	 * both bounds lets callers compare conservatively against UTC evidence timestamps.
	 *
	 * @return array{earliest: int, latest: int}|null
	 */
	public static function local_timestamp_utc_bounds( string $value, DateTimeZone $timezone ): ?array {
		if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value ) ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, $timezone );
		$as_utc = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		if ( ! $parsed instanceof DateTimeImmutable || ! $as_utc instanceof DateTimeImmutable || $parsed->format( 'Y-m-d H:i:s' ) !== $value ) {
			return null;
		}

		$base_utc    = $parsed->getTimestamp();
		$offsets     = array( $parsed->getOffset() );
		$transitions = $timezone->getTransitions( $base_utc - 86400, $base_utc + 86400 );
		if ( is_array( $transitions ) ) {
			foreach ( $transitions as $transition ) {
				if ( is_int( $transition['offset'] ?? null ) ) {
					$offsets[] = $transition['offset'];
				}
			}
		}

		$wall_as_utc = $as_utc->getTimestamp();
		$matches     = array();
		foreach ( array_unique( $offsets ) as $offset ) {
			$candidate = $wall_as_utc - $offset;
			$roundtrip = ( new DateTimeImmutable( '@' . $candidate ) )->setTimezone( $timezone );
			if ( $roundtrip->format( 'Y-m-d H:i:s' ) === $value ) {
				$matches[] = $candidate;
			}
		}
		if ( array() === $matches ) {
			return null;
		}

		return array(
			'earliest' => min( $matches ),
			'latest'   => max( $matches ),
		);
	}

	/** Current credential-access generation used to invalidate stale observational evidence. */
	public function current_generation(): int {
		return $this->all()['generation'];
	}

	/** Exact UTC `checked_at` written by the most recent `record()` call when its nonce won, or null otherwise. */
	public function last_recorded_checked_at(): ?string {
		return $this->last_recorded_checked_at;
	}

	/**
	 * Whether a replayed cached branch check has been superseded by a newer stored branch check
	 * or a newer matching terminal update attempt.
	 *
	 * @param array<mixed, mixed>|null $evidence
	 */
	public static function is_replayed_check_superseded(
		?string $replayed_outcome,
		?string $replayed_at,
		?array $evidence,
		bool $provider_unavailable = false
	): bool {
		if ( null === $replayed_outcome || null === $evidence ) {
			return false;
		}
		$replayed_normalized = 'subdirectory_deferred' === $replayed_outcome ? 'verified' : $replayed_outcome;
		$replayed_ts         = self::utc_timestamp( $replayed_at );

		$stored_outcome = is_string( $evidence['outcome'] ?? null ) && in_array( $evidence['outcome'], self::OUTCOMES, true )
			? $evidence['outcome']
			: null;
		$stored_at      = null !== $stored_outcome && is_string( $evidence['checked_at'] ?? null ) && '' !== $evidence['checked_at']
			? $evidence['checked_at']
			: null;
		if ( 'provider_unavailable' === $stored_outcome && ! $provider_unavailable ) {
			$stored_outcome = null;
			$stored_at      = null;
		}
		$stored_ts = self::utc_timestamp( $stored_at );

		if ( null !== $stored_outcome ) {
			if ( null !== $replayed_ts && null !== $stored_ts ) {
				if ( $stored_ts > $replayed_ts || ( $stored_ts === $replayed_ts && $stored_outcome !== $replayed_normalized ) ) {
					return true;
				}
			} elseif ( null === $replayed_ts && $stored_outcome !== $replayed_normalized ) {
				return true;
			}
		}

		$update         = is_array( $evidence['update_attempt'] ?? null ) ? $evidence['update_attempt'] : null;
		$update_outcome = is_string( $update['outcome'] ?? null ) && in_array( $update['outcome'], self::OUTCOMES, true )
			? $update['outcome']
			: null;
		$update_ts      = null !== $update_outcome
			? self::utc_timestamp( is_string( $update['earliest_at'] ?? null ) ? $update['earliest_at'] : ( is_string( $update['at'] ?? null ) ? $update['at'] : null ) )
			: null;

		if ( null !== $update_ts ) {
			if ( null !== $replayed_ts ) {
				return $update_ts > $replayed_ts;
			}
			return null === $stored_ts || $update_ts > $stored_ts;
		}

		return false;
	}

	/**
	 * @return array{outcome: StoredBranchCheckOutcome, checked_at: string}|null
	 */
	public function find( string $type, Package $package, ?string $profile_id ): ?array {
		$record = $this->all()['records'][ $this->key( $type, $package ) ] ?? null;
		if ( ! is_array( $record ) || ! in_array( $record['outcome'] ?? null, self::OUTCOMES, true )
			|| ! is_string( $record['nonce'] ?? null ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $record['nonce'] )
			|| ! is_string( $record['checked_at'] ?? null ) || ! is_string( $record['target'] ?? null ) || ! is_string( $record['profile'] ?? null )
			|| ! hash_equals( $this->target_fingerprint( $package ), $record['target'] )
			|| ! hash_equals( $this->profile_fingerprint( $package, $profile_id ), $record['profile'] ) ) {
			return null;
		}
		return array(
			'outcome'    => $record['outcome'],
			'checked_at' => $record['checked_at'],
		);
	}

	/** Publish the still-current check's result, whether or not it passed. */
	public function record( string $type, Package $package, ?string $profile_id, string $outcome, ?string $profile_fingerprint = null ): void {
		$this->last_recorded_checked_at = null;
		$key                            = $this->key( $type, $package );
		if ( ! isset( $this->pending[ $key ] ) ) {
			throw new RuntimeException( 'The repository branch check was not started.' );
		}
		$pending = $this->pending[ $key ];
		if ( 'subdirectory_deferred' === $outcome ) {
			$outcome = 'verified'; // The branch is verified; the folder is checked when the archive is prepared.
		}
		unset( $profile_id ); // The pre-work capture remains authoritative.
		unset( $this->pending[ $key ] );
		$recorded_at = null;
		$this->mutate(
			static function ( array $all ) use ( $key, $pending, $outcome, $profile_fingerprint, &$recorded_at ): array {
				$current = $all['records'][ $key ] ?? null;
				if ( ! is_array( $current ) || ( $current['nonce'] ?? null ) !== $pending['nonce'] ) {
					return $all;
				}
				unset( $all['records'][ $key ] );
				if ( in_array( $outcome, self::OUTCOMES, true ) ) {
					$recorded_at            = gmdate( 'Y-m-d\\TH:i:s\\Z' );
					$all['records'][ $key ] = array(
						'nonce'      => $pending['nonce'],
						'outcome'    => $outcome,
						'checked_at' => $recorded_at,
						'target'     => $pending['target'],
						'profile'    => $profile_fingerprint ?? $pending['profile'],
					);
				}
				return $all;
			}
		);
		$this->last_recorded_checked_at = $recorded_at;
		$status                         = match ( $outcome ) {
			'verified' => 'succeeded',
			'subdirectory_unavailable', 'branch_unavailable', 'branch_redirected', 'credential_rejected', 'credential_expired', 'access_denied', 'not_found_or_no_access', 'repository_changed' => 'rejected',
			default => 'failed',
		};
		$effect = in_array( $outcome, array( 'verified', 'subdirectory_unavailable' ), true ) ? 'established' : 'none';
		$reason = match ( $outcome ) {
			'branch_unavailable' => 'ref_not_found',
			'branch_redirected' => 'redirect_blocked',
			'credential_unavailable' => 'credential_store_unavailable',
			'access_denied' => 'permission_denied',
			'not_found_or_no_access' => 'repository_not_found_or_no_access',
			'repository_changed' => 'repository_identity_changed',
			default => $outcome,
		};
		$this->activity_store()->complete( $pending['id'], $status, $reason, effect: $effect );
	}

	/** Clear evidence when this managed package lifecycle ends. */
	public function clear( string $type, Package $package ): void {
		$this->clear_identity( $type, (string) $package->get_identifier(), AdoptionIdentity::of( $package ) ?? throw new RuntimeException( 'The adoption identity is unavailable.' ) );
	}

	/** Remove only the departed adoption's evidence; credential generations are unchanged. */
	public function clear_identity( string $type, string $identifier, string $token ): void {
		AdoptionIdentity::parse( $token );
		$this->mutate(
			static function ( array $all ) use ( $type, $identifier, $token ): array {
				unset( $all['records'][ hash( 'sha256', $type . "\\0" . $identifier . "\\0" . $token ) ] );
				return $all;
			}
		);
	}

	/** Capture the exact credential-generation state used by an explicit remote check. */
	public function profile_fingerprint_for( Package $package, ?string $profile_id ): string {
		return $this->profile_fingerprint( $package, $profile_id );
	}

	/** Invalidate earlier checks after a credential profile is replaced or deleted. */
	public function bump_profile_generation( string $provider, string $profile_id ): void {
		$this->require_provider( $provider );
		$this->require_profile_id( $profile_id );
		$this->bump_generation();
	}

	/** Invalidate public checks when the provider default changes. */
	public function bump_provider_generation( string $provider ): void {
		$this->require_provider( $provider );
		$this->bump_generation();
	}

	private function bump_generation(): void {
		$this->mutate(
			static function ( array $all ): array {
				if ( $all['generation'] >= PHP_INT_MAX ) {
					$all['records']    = array();
					$all['generation'] = 1;

					return $all;
				}
				++$all['generation'];

				return $all;
			}
		);
	}

	/** @return array<array-key, mixed> */
	protected function read_option(): array {
		// Other requests may have mutated this option since this request first read it.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION_NAME, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$value = get_option( self::OPTION_NAME, array() );
		return is_array( $value ) ? $value : array(
			'records'    => array(),
			'generation' => 0,
		);
	}

	/** @param array<string, mixed> $records */
	protected function write_option( array $records ): bool {
		return update_option( self::OPTION_NAME, $records, false );
	}

	/** @return array{records: array<array-key, mixed>, generation: int} */
	private function all(): array {
		$value = $this->read_option();
		return array(
			'records'    => is_array( $value['records'] ?? null ) ? $value['records'] : array(),
			'generation' => is_int( $value['generation'] ?? null ) && $value['generation'] >= 0 ? $value['generation'] : 0,
		);
	}

	/** @param array<string, mixed> $all */
	private function persist( array $all ): void {
		if ( ! $this->write_option( $all )
			&& $all !== $this->all()
		) {
			throw new RuntimeException( 'Booster could not save repository branch check evidence.' );
		}
	}

	/** @param callable(array<string, mixed>): array<string, mixed> $mutation */
	private function mutate( callable $mutation ): void {
		if ( ! $this->acquire_mutation_lock() ) {
			throw new RuntimeException( 'Booster could not coordinate repository branch check evidence.' );
		}

		try {
			$this->persist( $mutation( $this->all() ) );
		} finally {
			if ( ! $this->release_mutation_lock() ) {
				throw new RuntimeException( 'Booster could not release the repository branch check evidence lock.' );
			}
		}
	}

	protected function acquire_mutation_lock(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local advisory lock serializes one option mutation.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', self::mutation_lock_name() ) );

		return '' === trim( (string) ( $wpdb->last_error ?? '' ) ) && '1' === (string) $result;
	}

	protected function release_mutation_lock(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local advisory lock has no persistent cacheable state.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::mutation_lock_name() ) );

		return '' === trim( (string) ( $wpdb->last_error ?? '' ) ) && '1' === (string) $result;
	}

	private static function mutation_lock_name(): string {
		global $wpdb;
		$options = is_object( $wpdb ) && isset( $wpdb->options ) ? (string) $wpdb->options : 'tests';

		return 'ran_booster_branch_evidence_' . substr( hash( 'sha256', $options ), 0, 32 );
	}

	private function key( string $type, Package $package ): string {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! is_string( $package->get_identifier() ) ) {
			throw new RuntimeException( 'Booster cannot save repository branch check evidence for this package.' );
		}
		return hash( 'sha256', $type . "\\0" . $package->get_identifier() . "\\0" . ( AdoptionIdentity::of( $package ) ?? throw new RuntimeException( 'The adoption identity is unavailable.' ) ) );
	}

	/**
	 * What a check observed: the repository, provider, source, branch, subfolder and credential.
	 * A stored result leaves the source revision out: every save raises it, and a save that
	 * changes none of these leaves what was checked as it was. Activity contexts keep it, so
	 * an observation recorded for one revision is not read at the next.
	 */
	private function target_fingerprint( Package $package, bool $with_source_revision = false ): string {
		$reference = $package->get_repository()->reference;
		return hash(
			'sha256',
			implode(
				"\\0",
				array(
					AdoptionIdentity::of( $package ) ?? throw new RuntimeException( 'The adoption identity is unavailable.' ),
					(string) $package->get_source()->value,
					$with_source_revision ? (string) $package->get_source_revision() : '',
					(string) $package->get_provider_code(),

					(string) $reference->provider_repository_id,
					(string) $reference->locator,
					(string) $package->get_branch(),
					$reference->private ? '1' : '0',

					(string) $reference->credential_id,
					(string) $package->get_subdirectory(),
				)
			)
		);
	}

	private function profile_fingerprint( Package $package, ?string $profile_id ): string {
		return $this->credential_context( (string) $package->get_provider_code(), $profile_id );
	}

	/** Non-secret profile identity and current access generation for observational capture. */
	public function credential_context( string $provider, ?string $profile_id ): string {
		$anonymous = null === $profile_id || '' === $profile_id;
		$profile   = $anonymous ? 'anonymous:' : 'profile:' . $profile_id;
		$all       = $this->all();
		return hash(
			'sha256',
			implode(
				"\\0",
				array(
					$provider,
					$profile,
					(string) $all['generation'],
				)
			)
		);
	}

	private function require_provider( string $provider ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9-]{0,31}$/D', $provider ) ) {
			throw new RuntimeException( 'Booster cannot update repository branch check evidence for this provider.' );
		}
	}

	private function require_profile_id( string $profile_id ): void {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $profile_id ) ) {
			throw new RuntimeException( 'Booster cannot update repository branch check evidence for this profile.' );
		}
	}
}
