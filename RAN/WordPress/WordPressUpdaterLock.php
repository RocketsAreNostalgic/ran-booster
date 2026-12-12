<?php
/**
 * Core ownership wrapper around WordPress's shared `auto_updater.lock` row.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use RAN\Deployment\DeploymentStorageFailure;
use RAN\Logging\BoosterLogger;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock as BranchWordPressUpdaterLock;
use RuntimeException;
use Throwable;

/**
 * Own WordPress's shared package-mutation lock under PU-039's single reclaim rule
 * (token-matched release on confirmation, otherwise hour-old reclaim on valid expired tokens).
 */
class WordPressUpdaterLock extends BranchWordPressUpdaterLock {
	private const OPTION_NAME   = 'auto_updater.lock';
	private const STALE_SECONDS = 3600;
	// The Branch updater's token grammar: non-zero integer timestamp without leading zeros or overflow, optionally with its 27-digit ownership fraction.
	private const TOKEN_PATTERN = '/\A([1-9][0-9]{0,18})(?:\.[0-9]{27})?\z/D';
	// One Booster record names the operation holding the lock: token|operation|start time (#1180, PU-039).
	public const DEFAULT_OPERATION = 'package_operation';
	public const OWNER_OPTION      = 'ran_booster_updater_lock_owner';
	public const OWNER_TOKEN       = '/\A[0-9]+\.[0-9]{27}\z/D';
	private const OWNER_PATTERN    = '/\A([0-9]+\.[0-9]{27})\|([a-z][a-z0-9_]{0,63})\|([0-9]{1,10})\z/D';

	private static ?string $refused_by = null;

	/**
	 * Run one synchronous operation while this exact lock token is held.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	final public function run(
		callable $operation,
		?string $acquire_failure_message = null,
		?string $release_failure_message = null,
		string $owner_operation = self::DEFAULT_OPERATION
	): mixed {
		try {
			$token = $this->acquire( $owner_operation );
		} catch ( Throwable $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal lock failures are not rendered; retain the public named-argument contract.
			throw null === $acquire_failure_message ? $failure : new RuntimeException( $acquire_failure_message, 0, $failure );
		}

		$operation_failure = null;
		try {
			return $operation();
		} catch ( Throwable $failure ) {
			$operation_failure = $failure;
			throw $failure;
		} finally {
			$release_failure = null;
			try {
				$released = $this->release( $token );
			} catch ( Throwable $failure ) {
				$released        = false;
				$release_failure = $failure;
			}
			if ( ! $released ) {
				BoosterLogger::log(
					'updater lock release failed',
					array(
						'step'         => 'updater_lock_release',
						'event'        => null === $release_failure ? 'not_released' : 'release_failed',
						'outcome_code' => null === $operation_failure ? 'operation_returned' : 'operation_failed',
					)
				);
				if ( null !== $release_failure && null === $operation_failure && null === $release_failure_message ) {
					throw $release_failure;
				}
				// A failed operation stays the cause, as in the Branch updater's run(); the release failure is the outcome.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal lock failures are not rendered; retain the public named-argument contract.
				throw new RuntimeException( $release_failure_message ?? 'The WordPress updater lock could not be released.', 0, $operation_failure ?? $release_failure );
			}
		}
	}

	/** @throws DeploymentStorageFailure When option storage cannot be verified. */
	public function current_token(): ?string {
		return $this->guard_storage( fn (): ?string => parent::current_token() );
	}

	/**
	 * Report whether `auto_updater.lock` is occupied without writing or reclaiming it.
	 * Pass `false` to treat valid hour-old rows that `acquire()` would reclaim as non-blocking.
	 *
	 * @throws DeploymentStorageFailure When option storage cannot be verified.
	 */
	public function is_occupied( bool $include_expired = true ): bool {
		$holder = $this->read_lock_value( $this->require_options_table() );
		if ( null === $holder || ( ! $include_expired && $this->is_expired( $holder ) ) ) {
			return false;
		}
		self::$refused_by = $holder;
		return true;
	}

	/**
	 * Acquire only an absent row without reclaiming expired tokens (inherited parent contract; Core mutations use `acquire()`).
	 *
	 * @throws DeploymentStorageFailure When option storage cannot be verified.
	 */
	public function try_acquire_without_reclaim( string $owner_operation = self::DEFAULT_OPERATION ): ?string {
		self::$refused_by = null;
		// The read that finds a row present refuses and names its holder; an insert lost to a racing owner names none.
		$holder = $this->read_lock_value( $this->require_options_table() );
		if ( null === $holder ) {
			$token = $this->guard_storage( fn (): ?string => parent::try_acquire_without_reclaim() );
			$token = null === $token ? null : $this->recorded( $token, $owner_operation );
			if ( null !== $token ) {
				return $token;
			}
		}
		self::$refused_by = $holder;
		return null;
	}

	/**
	 * Acquire `auto_updater.lock`, reclaiming only valid hour-old rows and recording `$owner_operation`.
	 *
	 * @throws DeploymentStorageFailure When option storage cannot be verified.
	 * @throws RuntimeException         When a live or malformed lock prevents acquisition.
	 */
	public function acquire( string $owner_operation = self::DEFAULT_OPERATION ): string {
		self::$refused_by = null;
		// A live or malformed row is refused on this read, which names its holder; free and expired rows take the Branch updater's path.
		$holder = $this->read_lock_value( $this->require_options_table() );
		if ( null !== $holder && ! $this->is_expired( $holder ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal contention failure without database or request input.
			throw $this->contention_failure( $holder );
		}
		$token = $this->guard_storage( fn (): string => parent::acquire() );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal contention failure without database or request input.
		return $this->recorded( $token, $owner_operation ) ?? throw $this->contention_failure();
	}

	/** @throws DeploymentStorageFailure When option storage cannot be verified. */
	public function release( string $token ): bool {
		$released = $this->guard_storage( fn (): bool => parent::release( $token ) );
		if ( $released ) {
			$this->forget_owner( $token );
		}
		return $released;
	}

	/**
	 * The Booster operation holding the lock, only while its record names the exact current lock row. Elapsed
	 * time is never evidence that the operation stopped.
	 *
	 * @return array{token: string, operation: string, started_at: int}|null
	 * @phpstan-impure Reads the lock row and its owner record.
	 */
	public function recorded_owner(): ?array {
		$options_table = $this->require_options_table();
		$stored        = $this->read_lock_value( $options_table );
		$record        = $this->read_lock_value( $options_table, self::OWNER_OPTION );
		if ( null === $stored || null === $record || 1 !== preg_match( self::OWNER_PATTERN, $record, $matches ) || ! hash_equals( $stored, $matches[1] ) ) {
			return null;
		}
		return array(
			'token'      => $matches[1],
			'operation'  => $matches[2],
			'started_at' => (int) $matches[3],
		);
	}

	/** The owner operation a Branch deployment attempt records, so its Activity page can tell its own lock (#1333). */
	public static function attempt_operation( int $attempt_id ): string {
		return 'deployment_attempt_' . $attempt_id;
	}

	/**
	 * The recorded owner, only while it names the exact current lock row and was taken by this deployment attempt.
	 *
	 * @return array{token: string, operation: string, started_at: int}|null
	 * @phpstan-impure Reads the lock row and its owner record.
	 */
	public function recorded_attempt_owner( int $attempt_id ): ?array {
		$owner = $attempt_id > 0 ? $this->recorded_owner() : null;
		return null !== $owner && hash_equals( self::attempt_operation( $attempt_id ), $owner['operation'] ) ? $owner : null;
	}

	/** Release a lock the operator confirmed stopped, only while the Booster record still names this exact token. */
	public function release_recorded_owner( string $token ): bool {
		$owner    = 1 === preg_match( self::OWNER_TOKEN, $token ) ? $this->recorded_owner() : null;
		$released = null !== $owner && hash_equals( $owner['token'], $token ) && $this->release( $token );
		BoosterLogger::log(
			'updater lock owner release',
			array(
				'step'      => 'updater_lock_owner_release',
				'operation' => $owner['operation'] ?? null,
				'event'     => $released ? 'released' : 'not_released',
			)
		);
		return $released;
	}

	protected function now(): int {
		return time();
	}

	private function owner_value( string $token, string $operation ): string {
		return sprintf( '%s|%s|%d', $token, self::operation_code( $operation ), $this->now() );
	}

	/** The operation code a record and its log carry; anything else becomes the generic code. */
	private static function operation_code( string $operation ): string {
		return 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $operation ) ? $operation : self::DEFAULT_OPERATION;
	}

	/**
	 * Record the Booster operation that took this lock. Null when the lock row no longer holds this token: the request
	 * does not own the lock and must not proceed. A failed write keeps the lock and falls back to the hour-old reclaim.
	 */
	private function recorded( string $token, string $operation ): ?string {
		global $wpdb;
		$owner = $this->owner_value( $token, $operation );
		try {
			$options_table = $this->require_options_table();
			// The locking read holds the lock row until the record is written, so a replacing owner cannot slip between them under READ COMMITTED.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uncached owner record beside the uncached auto_updater.lock row.
			$written = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT %s, %s, %s FROM %i AS held WHERE held.option_name = %s AND CAST(held.option_value AS BINARY) = CAST(%s AS BINARY) FOR UPDATE ON DUPLICATE KEY UPDATE option_value = %s, autoload = %s', $options_table, self::OWNER_OPTION, $owner, 'off', $options_table, self::OPTION_NAME, $token, $owner, 'off' ) );
		} catch ( Throwable ) {
			$written = false;
		}
		if ( is_int( $written ) && $written > 0 ) {
			return $token;
		}
		// Zero rows without a database error: the lock row no longer holds this token.
		$lost = 0 === $written && ! ( is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) && '' !== trim( (string) $wpdb->last_error ) );
		BoosterLogger::log(
			'updater lock owner not recorded',
			array(
				'step'      => 'updater_lock_owner',
				'operation' => self::operation_code( $operation ),
				'event'     => $lost ? 'ownership_lost' : 'write_failed',
			)
		);
		return $lost ? null : $token;
	}

	/** Remove the released token's record; a record left behind names no lock row, so it is never shown. */
	private function forget_owner( string $token ): void {
		global $wpdb;
		try {
			$options_table = $this->require_options_table();
			$record        = $this->read_lock_value( $options_table, self::OWNER_OPTION );
			if ( null !== $record && str_starts_with( $record, $token . '|' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Byte-exact removal of the uncached owner record.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)', $options_table, self::OWNER_OPTION, $record ) );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/** Parse a lock token's integer timestamp without float coercion or overflow, matching the Branch updater. */
	private static function token_timestamp( mixed $token ): ?int {
		if ( ! is_string( $token ) || 1 !== preg_match( self::TOKEN_PATTERN, $token, $matches ) ) {
			return null;
		}
		$timestamp = filter_var( $matches[1], FILTER_VALIDATE_INT );
		return is_int( $timestamp ) ? $timestamp : null;
	}

	/**
	 * The Branch updater's own expiry test, so both agree on which rows are live: compare the parsed
	 * integer-second timestamp against the cutoff without float coercion.
	 */
	private static function live_token( int $timestamp, int $now ): bool {
		return $timestamp > $now - self::STALE_SECONDS;
	}

	/** The holder is the token read by the observation that refused this request, or null when that observation named none. */
	protected function contention_failure( ?string $holder = null ): RuntimeException {
		self::$refused_by = $holder;
		return new RuntimeException( 'The WordPress updater is already running.' );
	}

	/** The lock token that refused a Booster action in this request since the last call, or null; the screen names only that owner. */
	public static function take_refusal(): ?string {
		$holder           = self::$refused_by;
		self::$refused_by = null;
		return $holder;
	}

	private function is_expired( ?string $holder ): bool {
		$timestamp = self::token_timestamp( $holder );
		return null !== $timestamp && ! self::live_token( $timestamp, $this->now() );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function guard_storage( callable $operation ): mixed {
		try {
			return $operation();
		} catch ( BranchDeploymentLockStorageFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe message with internal exception cause preserved for diagnostics; never rendered.
			throw DeploymentStorageFailure::unavailable( $failure );
		}
	}

	private function require_options_table(): string {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! is_string( $wpdb->options ) || '' === $wpdb->options ) {
			throw DeploymentStorageFailure::unavailable();
		}
		if ( ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'get_row' ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		return $wpdb->options;
	}

	private function read_lock_value( string $options_table, string $option_name = self::OPTION_NAME ): ?string {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative uncached row read distinguishes absent rows from empty malformed values.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $options_table, $option_name ), 'ARRAY_A' );
		} catch ( Throwable $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe message with internal exception cause preserved for diagnostics; never rendered.
			throw DeploymentStorageFailure::unavailable( $failure );
		}
		if ( property_exists( $wpdb, 'last_error' ) && '' !== trim( (string) $wpdb->last_error ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		if ( null === $row ) {
			return null;
		}
		if ( is_array( $row ) && array_key_exists( 'option_value', $row ) ) {
			return is_string( $row['option_value'] ) ? $row['option_value'] : '';
		}
		throw DeploymentStorageFailure::unavailable();
	}
}
