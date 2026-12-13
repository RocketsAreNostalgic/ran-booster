<?php
/**
 * Release tracking admin operations and closed check-result code projection.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Logging\BoosterLogger;
use RAN\PackageSource;

/**
 * @internal Owns ordinary release status reads and exact typed release mutations.
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
 */
final class ReleaseTrackingOperations {
	/** Refresh failures that mean a check ran and should have stored its row. */
	private const CHECKED_CODES = array( 'refresh_newer_while_off', 'refresh_current_while_off', 'refresh_rejected', 'refresh_rate_limited', 'refresh_check_failed' );

	/** Facade batch limit; larger lists are chunked so normal reads stay batched without exceeding the facade bound. */
	private const MAX_STATUS_BATCH = 100;

	/** @var array<string, ReleaseTrackingStatus|null> */
	private array $statuses = array();

	/** @var (\Closure(string,string,int,string,string,string,string,?array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}):ReleaseTrackingResult)|null */
	private readonly ?\Closure $confirmed_enable;

	/** @var (\Closure(string,string):(array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null))|null */
	private readonly ?\Closure $stored_check;

	/** @var (\Closure(string,string,int,string,?array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}):ReleaseTrackingResult)|null */
	private readonly ?\Closure $confirmed_return;

	/** @var (\Closure(string,string,int,string,string):array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string})|null */
	private readonly ?\Closure $return_preview;

	/** @var (\Closure(string,string,int,string,string):array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string})|null */
	private readonly ?\Closure $return_branch_lookup;

	/** @var (\Closure(string,string):bool)|null */
	private readonly ?\Closure $return_provider_check;

	/** @var (\Closure(string,string):bool)|null */
	private readonly ?\Closure $unresolved_attempt_check;

	/** @var (\Closure(string,string):?StoredSwitchCheckRecord)|null */
	private readonly ?\Closure $switch_check_reader;

	/** @var (\Closure(string,string,array<string,mixed>,?int,?array{target:string,profile:string}):void)|null */
	private readonly ?\Closure $switch_check_writer;

	/** @var (\Closure(string,string,int,string,string):array<string,mixed>)|null */
	private readonly ?\Closure $switch_readiness_checker;

	/**
	 * @param (callable(string,string,int,string,string,string,string,?array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}):ReleaseTrackingResult)|null $confirmed_enable
	 * @param (callable(string,string):(array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null))|null $last_check The stored release check reader.
	 * @param (callable(string,string,int,string,?array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}):ReleaseTrackingResult)|null $confirmed_return
	 * @param (callable(string,string,int,string,string):array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string})|null $return_preview
	 * @param (callable(string,string):bool)|null $return_provider_available
	 * @param (callable(string,string):bool)|null $has_unresolved_attempt
	 * @param (callable(string,string,int,string,string):array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string})|null $return_branch_lookup
	 * @param (callable(string,string):?StoredSwitchCheckRecord)|null $switch_check_reader
	 * @param (callable(string,string,array<string,mixed>,?int,?array{target:string,profile:string}):void)|null $switch_check_writer
	 * @param (callable(string,string,int,string,string):array<string,mixed>)|null $switch_readiness_checker
	 */
	public function __construct(
		private readonly ReleaseTrackingFacade $releases,
		?callable $confirmed_enable = null,
		?callable $last_check = null,
		?callable $confirmed_return = null,
		?callable $return_preview = null,
		?callable $return_provider_available = null,
		?callable $has_unresolved_attempt = null,
		?callable $return_branch_lookup = null,
		?callable $switch_check_reader = null,
		?callable $switch_check_writer = null,
		?callable $switch_readiness_checker = null
	) {
		$this->confirmed_enable         = null === $confirmed_enable ? null : \Closure::fromCallable( $confirmed_enable );
		$this->stored_check             = null === $last_check ? null : \Closure::fromCallable( $last_check );
		$this->confirmed_return         = null !== $confirmed_return
			? \Closure::fromCallable( $confirmed_return )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->return_to_branch( ... ) : null );
		$this->return_preview           = null !== $return_preview
			? \Closure::fromCallable( $return_preview )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->preview_return_to_branch( ... ) : null );
		$this->return_branch_lookup     = null !== $return_branch_lookup
			? \Closure::fromCallable( $return_branch_lookup )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->lookup_return_branch( ... ) : null );
		$this->return_provider_check    = null !== $return_provider_available
			? \Closure::fromCallable( $return_provider_available )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->return_provider_available( ... ) : null );
		$this->unresolved_attempt_check = null !== $has_unresolved_attempt
			? \Closure::fromCallable( $has_unresolved_attempt )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->has_unresolved_attempt( ... ) : null );
		$this->switch_check_reader      = null !== $switch_check_reader
			? \Closure::fromCallable( $switch_check_reader )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->read_switch_readiness_check( ... ) : null );
		$this->switch_check_writer      = null !== $switch_check_writer
			? \Closure::fromCallable( $switch_check_writer )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->save_switch_readiness_check( ... ) : null );
		$this->switch_readiness_checker = null !== $switch_readiness_checker
			? \Closure::fromCallable( $switch_readiness_checker )
			: ( $releases instanceof NativeReleaseTrackingFacade ? $releases->check_switch_readiness( ... ) : null );
	}

	/**
	 * Read the kept Switch to releases check record without provider requests (#1476).
	 *
	 * @return StoredSwitchCheckRecord|null
	 */
	public function read_switch_check( string $type, string $identifier ): ?array {
		if ( null === $this->switch_check_reader ) {
			return null;
		}
		try {
			return ( $this->switch_check_reader )( $type, $identifier );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Persist a validated Switch to releases readiness check record (#1476).
	 *
	 * @param array<string, mixed>                        $record
	 * @param array{target: string, profile: string}|null $expected_context
	 */
	public function save_switch_check(
		string $type,
		string $identifier,
		array $record,
		?int $expected_source_revision = null,
		?array $expected_context = null
	): void {
		if ( null === $this->switch_check_writer ) {
			return;
		}
		( $this->switch_check_writer )( $type, $identifier, $record, $expected_source_revision, $expected_context );
	}

	/**
	 * Run a live read-only Switch to releases readiness check across all 8 gates (#1476).
	 *
	 * @return array<string, mixed>|null
	 */
	public function check_switch_readiness( string $type, string $identifier, int $revision, string $channel, string $nonce ): ?array {
		if ( null === $this->switch_readiness_checker ) {
			return null;
		}

		return ( $this->switch_readiness_checker )( $type, $identifier, $revision, $channel, $nonce );
	}

	/** Report whether the target currently owns an unresolved branch deployment attempt; null if unreadable. */
	public function has_unresolved_attempt( string $type, string $identifier ): ?bool {
		if ( null === $this->unresolved_attempt_check ) {
			return false;
		}
		try {
			return ( $this->unresolved_attempt_check )( $type, $identifier );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Report whether the package's provider supports Branch archive return. */
	public function return_provider_available( string $type, string $identifier ): bool {
		if ( null === $this->return_provider_check ) {
			return true;
		}
		try {
			return ( $this->return_provider_check )( $type, $identifier );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   branch?: string,
	 *   commit?: string,
	 *   branch_version?: string,
	 *   installed_version?: string,
	 *   relationship?: 'newer'|'same'|'older',
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }|null
	 */
	public function preview_return_to_branch( string $type, string $identifier, int $revision, string $target_branch, string $nonce ): ?array {
		if ( null === $this->return_preview ) {
			return null;
		}

		return ( $this->return_preview )( $type, $identifier, $revision, $target_branch, $nonce );
	}

	/**
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   branch?: string,
	 *   commit?: string,
	 *   short_commit?: string,
	 *   is_default?: bool,
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }|null
	 */
	public function lookup_return_branch( string $type, string $identifier, int $revision, string $target_branch, string $nonce ): ?array {
		if ( null === $this->return_branch_lookup ) {
			return null;
		}

		return ( $this->return_branch_lookup )( $type, $identifier, $revision, $target_branch, $nonce );
	}

	/**
	 * The newest stored release check: the one record both the Check releases notice and the Release status row read.
	 *
	 * @return array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null False when it cannot be read; null when none is stored.
	 */
	public function last_check( string $type, string $identifier ): array|false|null {
		if ( null === $this->stored_check ) {
			return false;
		}
		try {
			return ( $this->stored_check )( $type, $identifier );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * The closed result code a stored check stands for, shared by the notice and the Release status row.
	 *
	 * @param array{status:string,reason:string} $check
	 */
	public static function check_code( array $check, bool $updates_off = false ): string {
		return match ( $check['status'] ) {
			'succeeded' => match ( true ) {
				'newer_release_observed' === $check['reason'], $updates_off && 'update_available' === $check['reason'] => 'refresh_newer_while_off',
				'update_available' === $check['reason'] => 'release_update_available',
				in_array( $check['reason'], array( 'no_newer_candidate', 'candidate_not_newer', 'no_candidates' ), true ) => $updates_off ? 'refresh_current_while_off' : 'release_current',
				default => 'refresh_unchecked',
			},
			'rejected' => 'refresh_rejected',
			'failed' => 'rate_limited' === $check['reason'] ? 'refresh_rate_limited' : 'refresh_check_failed',
			'skipped' => match ( $check['reason'] ) {
				'policy_disabled' => 'refresh_skipped_disabled',
				'policy_forced_off' => 'refresh_skipped_forced_off',
				default => 'refresh_unchecked',
			},
			default => 'refresh_unchecked',
		};
	}


	public function nonce_action( string $operation, string $type, string $identifier, int $revision, string $channel = '' ): string {
		return $this->releases->nonce_action( $operation, $type, $identifier, $revision, $channel );
	}

	public function status( string $type, string $identifier, int $revision ): ?ReleaseTrackingStatus {
		$key = $type . ':' . $identifier . ':' . $revision;
		if ( array_key_exists( $key, $this->statuses ) ) {
			return $this->statuses[ $key ];
		}
		$status                 = $this->releases->status( $type, $identifier );
		$this->statuses[ $key ] = $this->matches( $status, $type, $identifier, $revision ) ? $status : null;

		return $this->statuses[ $key ];
	}


	public function fresh_status( string $type, string $identifier ): ?ReleaseTrackingStatus {
		$status = $this->releases->status( $type, $identifier );

		return $this->matches_identity( $status, $type, $identifier ) ? $status : null;
	}

	/**
	 * @param list<string>       $identifiers
	 * @param array<string, int> $revisions
	 * @return array<string, ReleaseTrackingStatus|null>
	 */
	public function statuses( string $type, array $identifiers, array $revisions, ?string $expected_source = null ): array {
		$unique = array_values( array_unique( $identifiers ) );
		$out    = array();
		foreach ( array_chunk( $unique, self::MAX_STATUS_BATCH ) as $chunk ) {
			try {
				$read = $this->releases->statuses( $type, $chunk );
				foreach ( $chunk as $identifier ) {
					$revision           = is_int( $revisions[ $identifier ] ?? null ) ? $revisions[ $identifier ] : 0;
					$status             = $read[ $identifier ] ?? null;
					$out[ $identifier ] = $status instanceof ReleaseTrackingStatus && $this->matches( $status, $type, $identifier, $revision, $expected_source )
						? $status : null;
					$this->statuses[ $type . ':' . $identifier . ':' . $revision ] = $out[ $identifier ];
				}
			} catch ( \Throwable ) {
				foreach ( $chunk as $identifier ) {
					$revision = is_int( $revisions[ $identifier ] ?? null ) ? $revisions[ $identifier ] : 0;
					$matched  = null;
					try {
						$status = $this->releases->status( $type, $identifier );
						if ( $this->matches( $status, $type, $identifier, $revision, $expected_source ) ) {
							$matched = $status;
						}
					} catch ( \Throwable ) {
						$matched = null;
					}
					$out[ $identifier ] = $matched;
					$this->statuses[ $type . ':' . $identifier . ':' . $revision ] = $matched;
				}
			}
		}

		return $out;
	}

	/** The repository gate shared by package controls and the cached offer projection. */
	public static function repository_blocker( ?ReleaseTrackingStatus $status ): string {
		$failure_code = $status?->failure_code();
		if ( in_array( $failure_code, array( 'release_repository_conflict', 'repository_release_owner_exists' ), true ) ) {
			return 'release_repository_conflict';
		}

		return 'repository_source_unavailable' === $failure_code
			|| ( 'release_unavailable' === $failure_code && 'branch' === $status?->source() )
			? 'repository_source_unavailable'
			: '';
	}

	/**
	 * @param array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}|null $confirmed_release
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null $confirmed_return
	 * @return array{type:string,identifier:string,code:string,successful:bool,reason?:string,check_reason?:string,detail?:string}
	 */
	public function execute( string $operation, string $type, string $identifier, int $revision, string $channel, string $nonce, string $confirmed_older_release_identity = '', string $confirmed_older_release_tag = '', ?array $confirmed_release = null, ?array $confirmed_return = null, bool $after_save = false ): array {
		$before = 'refresh' === $operation ? $this->last_check( $type, $identifier ) : false;
		$result = match ( $operation ) {
			'enable' => null === $this->confirmed_enable ? ReleaseTrackingResult::failed( 'service_unavailable', '' ) : ( $this->confirmed_enable )( $type, $identifier, $revision, $channel, $nonce, $confirmed_older_release_identity, $confirmed_older_release_tag, $confirmed_release ),
			'change_channel' => $this->releases->change_channel( $type, $identifier, $revision, $channel, $nonce ),
			'refresh' => $after_save && $this->releases instanceof NativeReleaseTrackingFacade
				? $this->releases->refresh_after_save( $type, $identifier, $revision, $nonce )
				: $this->releases->refresh( $type, $identifier, $revision, $nonce ),
			'return_to_branch' => null !== $this->confirmed_return
				? ( $this->confirmed_return )( $type, $identifier, $revision, $nonce, $confirmed_return )
				: $this->releases->return_to_branch( $type, $identifier, $revision, $nonce ),
			default => throw new \UnhandledMatchError( 'Unsupported release tracking operation.' ),
		};
		unset( $this->statuses[ $type . ':' . $identifier . ':' . $revision ] );
		$code       = $result->code();
		$successful = $result->successful();
		if ( 'refresh' === $operation ) {
			// Only a check stored by this request vouches for the notice, so it says what the status row will read.
			$after = $this->last_check( $type, $identifier );
			// An unreadable earlier read cannot prove the row is new, so it vouches for nothing.
			$stored = is_array( $after ) && 'incomplete' !== $after['status'] && ( null === $before || ( is_array( $before ) && $after['id'] > $before['id'] ) )
				? self::check_code( $after, 'refresh_current_while_off' === $code || 'refresh_newer_while_off' === $code )
				: '';
			if ( $successful ) {
				$status = $this->releases->status( $type, $identifier );
				if ( ! $this->matches_identity( $status, $type, $identifier ) ) {
					return $this->outcome( $type, $identifier, 'refresh_failed', false );
				}
				if ( '' !== $status->failure_code() ) {
					return $this->outcome( $type, $identifier, $status->failure_code(), false );
				}
				// A stored failure wins over the updater's success report.
				$code       = '' === $stored ? 'refresh_unchecked' : $stored;
				$successful = in_array( $code, array( 'release_current', 'release_update_available' ), true );
				if ( ! $successful ) {
					BoosterLogger::log( 'release check not stored', array( 'event' => 'release_check_unrecorded' ) );
				}
			} elseif ( $code !== $stored && in_array( $code, self::CHECKED_CODES, true ) ) {
				// The check ran but its stored row is missing or says otherwise; the notice keeps the observed result.
				BoosterLogger::log( 'release check not stored', array( 'event' => 'release_check_unrecorded' ) );
			}
		}

		$outcome = $this->outcome( $type, $identifier, $code, $successful );

		$outcome += '' === $result->reason() ? array() : array( 'reason' => $result->reason() );
		$outcome += '' === $result->check_reason() ? array() : array( 'check_reason' => $result->check_reason() );

		return $outcome + ( '' === $result->detail() ? array() : array( 'detail' => $result->detail() ) );
	}

	/**
	 * Settle the signed result against the current source.
	 *
	 * @return array{0: string, 1: bool} Code and success for display.
	 */
	public static function settled(
		string $code,
		bool $successful,
		?ReleaseTrackingStatus $status,
		string $attempt_revision = ''
	): array {
		if ( ! in_array( $code, array( 'release_enabled', 'switch_uncertain', 'switch_failed', 'switch_refused' ), true ) ) {
			return array( $code, $successful );
		}

		$revision = ctype_digit( $attempt_revision ) ? (int) $attempt_revision : 0;
		$branch   = PackageSource::BRANCH->value === $status?->source();
		$releases = PackageSource::RELEASE_ASSET->value === $status?->source();
		$refused  = ! $successful && 'switch_refused' === $code;
		if ( $revision > 0 && null !== $status
			&& $status->source_revision() > $revision + ( $refused || $branch ? 0 : 1 ) ) {
			return array( 'switch_superseded', false );
		}

		if ( $revision > 0 && null !== $status ) {
			if ( 'release_enabled' === $code && $successful && $releases && $revision + 1 === $status->source_revision() ) {
				return array( 'release_enabled', true );
			}
			if ( $refused && $branch && $revision === $status->source_revision() ) {
				return array( 'switch_failed_unchanged', false );
			}
		}

		return array( 'switch_not_confirmed', false );
	}

	private function matches( ReleaseTrackingStatus $status, string $type, string $identifier, int $revision, ?string $expected_source = null ): bool {
		return $revision === $status->source_revision()
			&& ( null === $expected_source || hash_equals( $expected_source, $status->source() ) )
			&& $this->matches_identity( $status, $type, $identifier );
	}

	private function matches_identity( ReleaseTrackingStatus $status, string $type, string $identifier ): bool {
		return hash_equals( $type, $status->type() ) && hash_equals( $identifier, $status->identifier() );
	}

	/** @return array{type:string,identifier:string,code:string,successful:bool} */
	private function outcome( string $type, string $identifier, string $code, bool $successful ): array {
		return array(
			'type'       => $type,
			'identifier' => $identifier,
			'code'       => $code,
			'successful' => $successful,
		);
	}
}
