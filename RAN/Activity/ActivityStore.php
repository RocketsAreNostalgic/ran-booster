<?php
/**
 * Durable activity journal storage and closed-fact validation for Booster operations.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Activity;

use Closure;
use InvalidArgumentException;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AdoptionIdentity;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentOutcome;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\Storage\Database;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\UpdaterSupport\V1\FailureText;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use Throwable;

/**
 * Durable reporting; deployment writes join the journal's database transaction.
 *
 * @phpstan-type Capture array{subject_type:string,subject_identity:string,adoption_token:?string,context:string,purpose:?string,provenance:string,actor?:int}
 * @phpstan-type Record array<string, int|string|null>
 */
final class ActivityStore {
	public const VERSION_OPTION = 'ran_booster_activity_schema';
	public const SCHEMA_VERSION = '2';
	public const TABLE_SUFFIX   = 'ran_booster_activity';
	/** Seconds before a repeated background skip of the same kind is recorded again. */
	public const SKIPPED_HEARTBEAT = 86400;
	/** Seconds before an unfinished running deployment reads as needing review (#849). */
	public const STUCK_RUNNING_SECONDS = 1800;
	/** Credentials embedded in a URL, or a credential word followed by a value: refused in any stored text fact. */
	public const SECRET_SHAPE = CredentialShapedRef::SECRET_SHAPE;
	/** A vendor token prefix, a Bitbucket token prefix or a run of 32 or more hex digits: refused in each stored name. */
	public const TOKEN_SHAPE          = '/(?<![a-z0-9])(?:' . BoosterLogger::TOKEN_PREFIXES . ')|AT(?:BB|CTT3|ATT3)|[0-9A-Fa-f]{32,}/';
	public const ADDON_REPORT_PURPOSE = 'addon.report';
	/** Closed first-party add-on failure reason codes (#867). */
	public const ADDON_REPORT_REASONS = array( 'addon.source_tables_missing', 'addon.source_schema_unsupported', 'addon.source_read_failed' );
	private const PURPOSES            = array( 'branch.check', 'release.check', 'workflow.assessment', self::ADDON_REPORT_PURPOSE );
	/** Failed deployment reasons that neither show nor clear a failed update. */
	public const UPDATE_REFUSALS     = array( 'lock_unavailable', 'policy_blocked', 'provider_rate_limited', 'provider_selection_changed', 'source_paused', 'stale_event' );
	private const DEPLOYMENT_STATES  = array( 'queued', 'running', 'succeeded', 'failed', 'needs_attention' );
	private const BASE_COLUMNS       = array( 'id', 'correlation', 'sort_at', 'started_at', 'completed_at', 'provider', 'subject_type', 'subject_identity', 'adoption_token', 'context', 'context_key', 'operation', 'purpose', 'provenance', 'actor', 'status', 'stage', 'reason', 'message', 'remediation', 'facts', 'effect' );
	private const PROJECTION_COLUMNS = array(
		'deployment_attempt_id'  => 'bigint unsigned NULL DEFAULT NULL',
		'deployment_state'       => 'varchar(20) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
		'deployment_resolved_at' => 'datetime NULL DEFAULT NULL',
	);
	private const PROJECTION_TYPES   = array(
		'deployment_attempt_id'  => 'bigint unsigned',
		'deployment_state'       => 'varchar(20)',
		'deployment_resolved_at' => 'datetime',
	);
	private const REQUIRED_INDEXES   = array(
		'PRIMARY'             => array( true, array( 'id' ) ),
		'correlation'         => array( true, array( 'correlation' ) ),
		'history'             => array( false, array( 'sort_at', 'id' ) ),
		'summary'             => array( false, array( 'context_key', 'purpose', 'id' ) ),
		'deployment_state'    => array( false, array( 'deployment_state', 'deployment_resolved_at', 'deployment_attempt_id', 'id' ) ),
		'deployment_decisive' => array( false, array( 'deployment_attempt_id', 'context_key', 'completed_at', 'id' ) ),
	);
	private const PROJECTION_INDEXES = array(
		'deployment_state'    => 'ADD KEY deployment_state (deployment_state,deployment_resolved_at,deployment_attempt_id,id)',
		'deployment_decisive' => 'ADD KEY deployment_decisive (deployment_attempt_id,context_key,completed_at,id)',
	);
	private string $table;
	private ?Database $schema_inspector = null;
	/** @var array<int, array{string, string}> Operation and correlation of each row begun here, so a refused write can be logged without SQL. */
	private array $begun = array();
	/** @var list<array{string, int|string, array<string, string>}> Correlated outcomes, as announce() takes them, waiting for the caller's commit. */
	private array $uncommitted = array();
	/** How deeply announce_after() is nested: outcomes stored meanwhile wait for the outermost work to end. */
	private static int $holding = 0;
	/** @var list<Closure(): void> Stored outcomes whose action has not fired yet. */
	private static array $held = array();
	/** @var array<string, true> WordPress's own update calls holding outcomes, by transient. */
	private static array $deferred = array();

	/** @var array<string, int> The line of the outermost update call's first save, by transient: its preliminary save. */
	private static array $preliminary = array();
	/** @var array<string, array<int, int>> Final save lines of update calls whose holds were already released, by transient and bottom-up stack depth. */
	private static array $saved = array();
	/** Whether the response has ended with a download, so listeners' output is discarded for the rest of the request. */
	private static bool $discarding = false;
	/** Whether Booster's last shutdown callback is running, the only place WordPress's shutdown action delivers. */
	private static bool $finishing = false;

	public function __construct( private ?object $database = null, ?string $table = null ) {
		if ( null === $this->database ) {
			global $wpdb;
			$this->database = $wpdb;
		}
		$this->table = $table ?? ( $this->database instanceof \wpdb ? $this->database->prefix : '' ) . self::TABLE_SUFFIX;
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $this->table ) ) {
			throw new InvalidArgumentException( 'Invalid activity table name.' );
		}
	}

	/** Called only by explicit activation/upgrade, never from a history reader. */
	public function install(): bool {
		$version = get_option( self::VERSION_OPTION );
		if ( false !== $version && '1' !== $version && self::SCHEMA_VERSION !== $version ) {
			return false;
		}
		$schema_connection = $this->schema_connection();
		if ( null === $schema_connection ) {
			return false;
		}
		$table_options = trim( 'ENGINE=InnoDB ' . $schema_connection->get_charset_collate() );
		$sql           = "CREATE TABLE IF NOT EXISTS {$this->table} (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			correlation char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			sort_at datetime NOT NULL, started_at datetime NOT NULL, completed_at datetime NULL,
			provider varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			subject_type varchar(16) NOT NULL, subject_identity varbinary(255) NOT NULL,
			adoption_token varbinary(643) NULL, context varbinary(2048) NOT NULL,
			context_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			operation varchar(96) NOT NULL, purpose varchar(32) NULL,
			provenance varchar(16) NOT NULL, actor bigint unsigned NOT NULL,
			status varchar(16) NOT NULL, stage varchar(96) NOT NULL DEFAULT '',
			reason varchar(96) NOT NULL DEFAULT '', message text NOT NULL, remediation text NOT NULL,
			facts text NOT NULL, effect varchar(16) NOT NULL DEFAULT 'none',
			deployment_attempt_id bigint unsigned NULL DEFAULT NULL,
			deployment_state varchar(20) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
			deployment_resolved_at datetime NULL DEFAULT NULL,
			PRIMARY KEY (id), UNIQUE KEY correlation (correlation),
			KEY history (sort_at,id),
			KEY summary (context_key,purpose,id),
			KEY deployment_state (deployment_state,deployment_resolved_at,deployment_attempt_id,id),
			KEY deployment_decisive (deployment_attempt_id,context_key,completed_at,id)
		) {$table_options}";
		if ( false === $this->query( $sql ) ) {
			return false;
		}
		$actual = $this->inspect_table_storage();
		if ( null === $actual || ! $this->has_base_columns( $actual['columns'] ) ) {
			return false;
		}
		$upgraded = $this->upgrade_schema( $version, $actual );
		if ( null === $upgraded ) {
			return false;
		}
		$verified = $upgraded ? $this->inspect_table_storage() : $actual;
		if ( null === $verified || ! $this->has_required_storage( $verified ) ) {
			return false;
		}
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, false );
		return $this->available();
	}

	public function available(): bool {
		return self::SCHEMA_VERSION === get_option( self::VERSION_OPTION );
	}

	/**
	 * Read bounded support inputs without transferring private text or preparing schema.
	 * Counts and truncation describe this retained window, never lifetime totals.
	 *
	 * @return array{available:bool,records:list<Record>,truncated:bool}
	 * @phpstan-impure
	 */
	public function support_snapshot(): array {
		$unavailable = array(
			'available' => false,
			'records'   => array(),
			'truncated' => false,
		);
		if ( ! $this->available() ) {
			return $unavailable;
		}
		$where = $this->history_scope_where();
		if ( in_array( null, $where, true ) ) {
			return $unavailable;
		}
		$fields  = array(
			'id'               => 20,
			'correlation'      => 32,
			'sort_at'          => 19,
			'started_at'       => 19,
			'completed_at'     => 19,
			'provider'         => 32,
			'subject_type'     => 16,
			'subject_identity' => 255,
			'operation'        => 96,
			'status'           => 16,
			'stage'            => 96,
			'reason'           => 96,
			'effect'           => 16,
		);
		$columns = array();
		foreach ( $fields as $field => $bytes ) {
			$columns[] = "LEFT($field,$bytes) AS $field";
		}
		// Read bounded provenance and facts only to extract a closed branch cause; neither raw field leaves this method.
		$columns[] = 'LEFT(provenance,16) AS provenance';
		$columns[] = 'LEFT(facts,4096) AS facts';
		$records   = $this->rows( 'SELECT ' . implode( ',', $columns ) . " FROM {$this->table} AS activity WHERE " . implode( ' AND ', $where ) . ' ORDER BY activity.sort_at DESC,activity.id DESC LIMIT 101' );
		if ( null === $records ) {
			return $unavailable;
		}
		$projected = array();
		foreach ( array_slice( $records, 0, 100 ) as $record ) {
			$row = array_intersect_key( $record, $fields );
			foreach ( $row as $field => $value ) {
				if ( is_string( $value ) ) {
					$row[ $field ] = substr( $value, 0, $fields[ $field ] );
				}
			}
			$cause = self::branch_cause( $record );
			if ( null !== $cause ) {
				$row['cause'] = $cause['code'];
			}
			$projected[] = $row;
		}
		return array(
			'available' => true,
			'records'   => $projected,
			'truncated' => count( $records ) > 100,
		);
	}

	/**
	 * Extract the closed branch-deployment cause (replaced outcome or updater reason) from one Core Activity record (#854).
	 *
	 * @param array<string, mixed> $record
	 * @return array{kind: 'outcome'|'code', code: string}|null
	 */
	public static function branch_cause( array $record, ?string $outcome = null ): ?array {
		if ( 'core' !== ( $record['provenance'] ?? null )
			|| ! in_array( $record['operation'] ?? null, array( 'install', 'update' ), true )
			|| ! in_array( $record['subject_type'] ?? null, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}
		$facts = is_string( $record['facts'] ?? null ) && strlen( $record['facts'] ) <= 4096 ? json_decode( $record['facts'], true ) : null;
		if ( ! is_array( $facts ) ) {
			return null;
		}
		$status = $record['status'] ?? null;
		$state  = $facts['deployment_state'] ?? null;
		if ( ! ( ( 'failed' === $status && ( null === $state || 'failed' === $state ) )
			|| ( 'incomplete' === $status && 'needs_attention' === $state ) ) ) {
			return null;
		}
		$recorded_outcome = $outcome ?? ( is_string( $facts['deployment_outcome'] ?? null ) ? $facts['deployment_outcome'] : ( is_string( $record['reason'] ?? null ) ? $record['reason'] : null ) );
		$replaced         = $facts['replaced_outcome'] ?? null;
		if ( is_string( $replaced ) && $replaced !== $recorded_outcome && DeploymentOutcome::is_valid_code( $replaced ) ) {
			return array(
				'kind' => 'outcome',
				'code' => $replaced,
			);
		}
		$reason = $facts['branch_reason'] ?? null;
		if ( is_string( $reason ) && null !== FailureReason::tryFrom( $reason ) ) {
			return array(
				'kind' => 'code',
				'code' => $reason,
			);
		}

		return null;
	}

	/**
	 * Read validated closed release rejection reason codes from a stored rejected `release.check` row.
	 *
	 * @param array<string, mixed> $record
	 * @return list<string>
	 */
	public static function release_rejections( array $record ): array {
		if ( 'rejected' !== ( $record['status'] ?? null )
			|| 'release.check' !== ( $record['purpose'] ?? null )
			|| ! in_array( $record['subject_type'] ?? null, array( 'plugin', 'theme' ), true ) ) {
			return array();
		}
		$facts = is_string( $record['facts'] ?? null ) && strlen( $record['facts'] ) <= 4096
			? json_decode( $record['facts'], true )
			: null;
		if ( ! is_array( $facts ) || ! is_string( $facts['rejections'] ?? null ) ) {
			return array();
		}

		return self::parse_release_rejections( $facts['rejections'] ) ?? array();
	}

	/** @return array{valid:bool,maximum_rows:int,maximum_days:int,source:'configured'|'default'} */
	public static function retention_policy( mixed $rows = null, mixed $days = null ): array {
		$preferences = new \RAN\Settings\GeneralPreferenceStore();
		$saved_rows  = $preferences->history_rows();
		$saved_days  = $preferences->history_days();
		$configured  = null !== $rows || null !== $days || null !== $saved_rows || null !== $saved_days || defined( 'RAN_BOOSTER_HISTORY_ROWS' ) || defined( 'RAN_BOOSTER_HISTORY_DAYS' );
		$rows      ??= defined( 'RAN_BOOSTER_HISTORY_ROWS' ) ? constant( 'RAN_BOOSTER_HISTORY_ROWS' ) : ( $saved_rows ?? 2000 );
		$days      ??= defined( 'RAN_BOOSTER_HISTORY_DAYS' ) ? constant( 'RAN_BOOSTER_HISTORY_DAYS' ) : ( $saved_days ?? 30 );
		$valid_rows = is_int( $rows ) && $rows >= 200 && $rows <= 100000;
		$valid_days = is_int( $days ) && $days >= 1 && $days <= 365;
		return array(
			'valid'        => $valid_rows && $valid_days,
			'maximum_rows' => $valid_rows ? $rows : 2000,
			'maximum_days' => $valid_days ? $days : 30,
			'source'       => $configured ? 'configured' : 'default',
		);
	}

	public static function valid_addon_slug( string $slug ): bool {
		return 1 === preg_match( '/\A[a-z][a-z0-9-]{0,63}\z/', $slug ) && FailureText::identifier( $slug ) === $slug;
	}

	/**
	 * Record a closed first-party add-on failure in Activity and the bounded debug log (#867).
	 * Only null or an integer error code in 0..999999 is accepted; any other value fails closed.
	 */
	public function record_addon_failure( string $addon_slug, string $reason, mixed $error_code = null, int $actor = 0 ): bool {
		if ( ! self::valid_addon_slug( $addon_slug ) || ! in_array( $reason, self::ADDON_REPORT_REASONS, true ) || $actor < 0
			|| ( null !== $error_code && ( ! is_int( $error_code ) || $error_code < 0 || $error_code > 999999 ) ) ) {
			return false;
		}
		$facts = array_filter(
			array(
				'addon_slug' => $addon_slug,
				'reason'     => $reason,
				'error_code' => $error_code,
			),
			static fn ( string|int|null $value ): bool => null !== $value
		);
		$log   = array_filter(
			array(
				'operation'      => self::ADDON_REPORT_PURPOSE,
				'source'         => $addon_slug,
				'outcome_code'   => $reason,
				'exception_code' => null === $error_code ? null : (string) $error_code,
			),
			static fn ( ?string $value ): bool => null !== $value
		);
		return self::announce_after(
			function () use ( $addon_slug, $reason, $actor, $facts, $log ): bool {
				$id       = $this->begin(
					'',
					new ActivityRequest( self::ADDON_REPORT_PURPOSE ),
					array(
						'subject_type'     => 'site',
						'subject_identity' => 'site',
						'adoption_token'   => null,
						// Bound per-add-on-and-reason writes to one row per hour via discard_repeated_skip().
						'context'          => hash( 'sha256', $addon_slug . "\0" . $reason . "\0" . gmdate( 'YmdH' ) ),
						'purpose'          => self::ADDON_REPORT_PURPOSE,
						'provenance'       => 'core',
						'actor'            => $actor,
					)
				);
				$recorded = null !== $id && ! $this->discard_repeated_skip( $id, $reason, 'failed' ) && $this->complete( $id, 'failed', $reason, facts: $facts );
				BoosterLogger::log( 'Add-on failure reported.', $log );
				return $recorded;
			}
		);
	}

	/** @param Capture $capture */
	public function begin( string $provider, ActivityRequest $request, array $capture, ?string $correlation = null ): ?int {
		$id = $this->insert( $provider, $request, $capture, $correlation );
		if ( is_int( $id ) ) {
			return $id;
		}
		$this->unrecorded( 'begin', $id, correlation: $correlation, operation: $request->operation );
		return null;
	}

	/**
	 * @param Capture $capture
	 * @return int|'unavailable'|'refused'|'failed' The new row id, or why no row was written.
	 */
	private function insert( string $provider, ActivityRequest $request, array $capture, ?string $correlation ): int|string {
		if ( ! $this->available() ) {
			return 'unavailable';
		}
		$coupled = null !== $correlation;
		try {
			// Only a site row, Booster's own event, names no provider; it may never name one.
			if ( 'site' !== $capture['subject_type'] ) {
				ProviderCode::parse( $provider );
			} elseif ( '' !== $provider ) {
				return 'refused';
			}
			$this->validate_capture( $capture );
			$correlation ??= bin2hex( random_bytes( 16 ) );
			if ( 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $correlation ) ) {
				return 'refused';
			}
		} catch ( InvalidArgumentException | \Random\RandomException ) {
			return 'refused';
		}
		if ( $coupled && ! $this->transactional_storage() ) {
			return 'unavailable';
		}
		$token = $capture['adoption_token'];
		if ( null !== $token && ! AdoptionIdentity::matches( $token, $provider, $request->repository->provider_repository_id ?? '' ) ) {
			return 'refused';
		}
		$now  = gmdate( 'Y-m-d H:i:s' );
		$data = array_merge(
			$capture,
			array(
				'provider'    => $provider,
				'operation'   => $request->operation,
				'correlation' => $correlation,
				'context_key' => $this->context_key( $capture ),
				'actor'       => $capture['actor'] ?? 0,
				'started_at'  => $now,
				'sort_at'     => $now,
				'status'      => 'incomplete',
				'message'     => '',
				'remediation' => '',
				'facts'       => '{}',
			)
		);
		if ( 1 !== $this->connection()?->insert( $this->table, $data ) ) {
			return 'failed';
		}
		$rows = $this->rows( $this->prepare( "SELECT id FROM {$this->table} WHERE correlation = %s", $correlation ) );
		if ( ! isset( $rows[0]['id'] ) ) {
			return 'failed';
		}
		$this->begun[ (int) $rows[0]['id'] ] = array( $request->operation, $correlation );
		return (int) $rows[0]['id'];
	}

	/** A missing id is a no-op: begin() has already logged why it wrote no row. */
	public function progress( ?int $id, string $code, string $message = '' ): bool {
		if ( null === $id ) {
			return false;
		}
		try {
			$this->validate_text( $code, $message );
		} catch ( InvalidArgumentException | \ValueError ) {
			return $this->unrecorded( 'progress', 'refused', $id );
		}
		$result = $this->query(
			$this->prepare(
				"UPDATE {$this->table} SET stage = %s, message = %s WHERE id = %d AND status = 'incomplete'",
				$code,
				$message,
				$id
			)
		);
		// No changed row is not logged: an unchanged repeat of the same stage also changes none.
		return false === $result ? $this->unrecorded( 'progress', 'failed', $id ) : 1 === $result;
	}

	/**
	 * Records an unconfirmed outcome while keeping the row incomplete, announcing it once as needs_attention.
	 * A missing id is a no-op: begin() has already logged why it wrote no row.
	 *
	 * @param array<string, scalar|null> $facts Core-normalized observation fields, never arbitrary provider payloads.
	 */
	public function needs_attention( ?int $id, string $code, string $message = '', array $facts = array() ): bool {
		if ( null === $id ) {
			return false;
		}
		try {
			$this->validate_text( $code, $message );
			$encoded = $this->encode_facts( $facts );
		} catch ( InvalidArgumentException | \ValueError ) {
			return $this->unrecorded( 'progress', 'refused', $id );
		}
		$now      = gmdate( 'Y-m-d H:i:s' );
		$finished = $this->query( $this->prepare( "UPDATE {$this->table} SET stage = %s, message = %s, facts = %s, completed_at = %s WHERE id = %d AND status = 'incomplete' AND completed_at IS NULL", $code, $message, $encoded, $now, $id ) );
		$result   = 0 === $finished
			? $this->query( $this->prepare( "UPDATE {$this->table} SET stage = %s, message = %s, facts = %s WHERE id = %d AND status = 'incomplete'", $code, $message, $encoded, $id ) )
			: $finished;
		if ( 1 === $finished ) {
			$this->announce(
				array(
					array(
						'id = %d',
						$id,
						array(
							'status'       => 'incomplete',
							'stage'        => $code,
							'facts'        => $encoded,
							'completed_at' => $now,
						),
					),
				)
			);
		}
		return false === $result ? $this->unrecorded( 'progress', 'failed', $id ) : 1 === $result;
	}

	/** @param array<string, scalar|null> $facts */
	public function progress_by_correlation( string $correlation, string $code, string $message = '', array $facts = array() ): bool {
		try {
			$this->validate_text( $code, $message );
			$encoded = $this->encode_facts( $facts );
		} catch ( InvalidArgumentException | \ValueError ) {
			return $this->unrecorded( 'progress', 'refused', correlation: $correlation );
		}
		if ( 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $correlation ) ) {
			return $this->unrecorded( 'progress', 'refused' );
		}
		if ( ! $this->transactional_storage() ) {
			return $this->unrecorded( 'progress', 'unavailable', correlation: $correlation );
		}
		if ( 'deployment.operator_reviewed' === $code ) {
			$preserved = $this->preserved_terminal_facts( $correlation );
			if ( null === $preserved ) {
				return $this->unrecorded( 'progress', 'failed', correlation: $correlation );
			}
			if ( array() !== $preserved ) {
				$facts  += $preserved;
				$encoded = $this->encode_facts( $facts );
			}
		}
		// A deployment needing attention has finished; record that once, on the clock complete() uses. Only the
		// write that sets the time changed a row without one, so a repeat, even within that second, is told apart.
		// A queued deployment transitioning to running stamps sort_at once so stuck-run age excludes queue wait.
		[ $projection_sql, $projection_args ] = $this->projection_assignments( $facts );
		$now                                  = gmdate( 'Y-m-d H:i:s' );
		$is_running                           = 'running' === ( $facts['deployment_state'] ?? null );
		$set                                  = $is_running
			? "UPDATE {$this->table} SET stage = %s, message = %s, facts = %s, sort_at = CASE WHEN deployment_state = 'queued' THEN %s ELSE sort_at END"
			: "UPDATE {$this->table} SET stage = %s, message = %s, facts = %s";
		$base_args                            = $is_running
			? array( $code, $message, $encoded, $now )
			: array( $code, $message, $encoded );
		$where                                = "WHERE correlation = %s AND status = 'incomplete'";
		$finished                             = 'needs_attention' === ( $facts['deployment_state'] ?? null )
			? $this->query( $this->prepare( "$set, completed_at = %s, $projection_sql $where AND completed_at IS NULL", ...array_merge( $base_args, array( $now ), $projection_args, array( $correlation ) ) ) )
			: 0;
		$result                               = 0 === $finished
			? $this->query( $this->prepare( "$set, $projection_sql $where", ...array_merge( $base_args, $projection_args, array( $correlation ) ) ) )
			: $finished;
		// This stage is the stored outcome of a deployment, whose row stays incomplete; only its first write announces.
		if ( 1 === $finished && 'deployment.needs_attention' === $code ) {
			$this->uncommitted[] = array(
				'correlation = %s',
				$correlation,
				array(
					'status'       => 'incomplete',
					'stage'        => $code,
					'facts'        => $encoded,
					'completed_at' => $now,
				),
			);
		}
		return false === $result ? $this->unrecorded( 'progress', 'failed', correlation: $correlation ) : 1 === $result;
	}

	/**
	 * Read validated closed terminal cause/retry facts from the current incomplete row so operator review preserves them (#854).
	 *
	 * @return array<string, int|string>|null Null on database read failure.
	 */
	private function preserved_terminal_facts( string $correlation ): ?array {
		$rows = $this->rows(
			$this->prepare(
				"SELECT LEFT(facts,4096) AS facts FROM {$this->table} WHERE correlation = %s AND status = 'incomplete' LIMIT 1",
				$correlation
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$raw      = $rows[0]['facts'] ?? null;
		$existing = is_string( $raw ) && strlen( $raw ) <= 4096 ? json_decode( $raw, true ) : null;
		if ( ! is_array( $existing ) ) {
			return array();
		}
		$preserved = array();
		if ( is_string( $existing['branch_reason'] ?? null ) && null !== FailureReason::tryFrom( $existing['branch_reason'] ) ) {
			$preserved['branch_reason'] = $existing['branch_reason'];
		}
		$branch_detail = BoosterLogger::screened_branch_detail( $existing['branch_detail'] ?? null );
		if ( null !== $branch_detail ) {
			$preserved['branch_detail'] = $branch_detail;
		}
		if ( is_string( $existing['replaced_outcome'] ?? null ) && DeploymentOutcome::is_valid_code( $existing['replaced_outcome'] ) ) {
			$preserved['replaced_outcome'] = $existing['replaced_outcome'];
		}
		if ( is_int( $existing['retry_at'] ?? null ) && $existing['retry_at'] > 0 && $existing['retry_at'] <= 253402300799 ) {
			$preserved['retry_at'] = $existing['retry_at'];
		}

		return $preserved;
	}

	/** @param array<string, scalar|null> $facts Core-normalized observation fields, never arbitrary provider payloads. */
	public function complete( ?int $id, string $status, string $reason, string $message = '', string $remediation = '', array $facts = array(), string $effect = 'none' ): bool {
		return $this->complete_record( $id, null, $status, $reason, $message, $remediation, $facts, $effect );
	}

	/** @param array<string, scalar|null> $facts */
	public function complete_by_correlation( string $correlation, string $status, string $reason, string $message = '', string $remediation = '', array $facts = array(), string $effect = 'none' ): bool {
		if ( 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $correlation ) ) {
			return $this->unrecorded( 'complete', 'refused' );
		}
		if ( ! $this->transactional_storage() ) {
			return $this->unrecorded( 'complete', 'unavailable', correlation: $correlation );
		}
		return $this->complete_record( null, $correlation, $status, $reason, $message, $remediation, $facts, $effect );
	}

	/**
	 * Read-only pre-insert debounce check: returns true when the newest row for this
	 * capture context already recorded the same outcome inside the heartbeat window,
	 * or when history is unreadable (failing closed to avoid unnecessary SQL writes).
	 *
	 * @param Capture $capture
	 */
	public function has_recent_outcome( array $capture, string $reason, string $status = 'skipped' ): bool {
		if ( ! $this->available() ) {
			return false;
		}
		$rows = $this->rows(
			$this->prepare(
				"SELECT status,reason,started_at FROM {$this->table} WHERE context_key = %s ORDER BY id DESC LIMIT 1",
				$this->context_key( $capture )
			)
		);

		return null === $rows || self::is_recent_matching_outcome( $rows[0] ?? null, $reason, $status );
	}

	/**
	 * Drops this still-unfinished row when the context's newest earlier row is the same outcome (a skip unless
	 * $status says otherwise) inside the heartbeat window.
	 * An unreadable history counts as a repeat, so the row is dropped when the delete still works (best effort).
	 */
	public function discard_repeated_skip( int $id, string $reason, string $status = 'skipped' ): bool {
		$rows = $this->rows( $this->prepare( "SELECT status,reason,started_at FROM {$this->table} WHERE context_key = (SELECT context_key FROM {$this->table} AS own WHERE own.id = %d) AND id < %d ORDER BY id DESC LIMIT 1", $id, $id ) );
		if ( null !== $rows && ! self::is_recent_matching_outcome( $rows[0] ?? null, $reason, $status ) ) {
			return false;
		}
		return 1 === $this->query( $this->prepare( "DELETE FROM {$this->table} WHERE id = %d AND status = 'incomplete'", $id ) );
	}

	/** @param Record|null $row */
	private static function is_recent_matching_outcome( ?array $row, string $reason, string $status ): bool {
		return null !== $row
			&& $status === $row['status']
			&& $reason === $row['reason']
			&& strtotime( (string) $row['started_at'] . ' UTC' ) > time() - self::SKIPPED_HEARTBEAT;
	}

	/** @param array<string, scalar|null> $facts */
	private function complete_record( ?int $id, ?string $correlation, string $status, string $reason, string $message, string $remediation, array $facts, string $effect ): bool {
		// A missing id is a no-op: begin() has already logged why it wrote no row.
		if ( null === $id && null === $correlation ) {
			return false;
		}
		if ( ! in_array( $status, array( 'succeeded', 'failed', 'rejected', 'skipped' ), true )
			|| ! in_array( $effect, array( 'none', 'established', 'invalidated' ), true )
			|| ! $this->valid_step_code( $reason ) ) {
			return $this->unrecorded( 'complete', 'refused', $id, $correlation );
		}
		try {
			$encoded = $this->encode_facts( $facts );
		} catch ( InvalidArgumentException | \ValueError ) {
			return $this->unrecorded( 'complete', 'refused', $id, $correlation );
		}
		$text_omitted = false;
		if ( '' !== $message && FailureText::display( $message, 512 ) !== $message ) {
			$message      = '';
			$text_omitted = true;
		}
		if ( '' !== $remediation && FailureText::display( $remediation, 512 ) !== $remediation ) {
			$remediation  = '';
			$text_omitted = true;
		}
		if ( $text_omitted ) {
			$this->unrecorded( 'complete', 'text_omitted', $id, $correlation, null, 'Activity completion text was omitted.' );
		}
		[ $projection_sql, $projection_args ] = $this->projection_assignments( $facts );
		$where                                = null !== $id ? 'id = %d' : 'correlation = %s';
		$value                                = $id ?? $correlation;
		$completed                            = gmdate( 'Y-m-d H:i:s' );
		$result                               = $this->query(
			$this->prepare(
				"UPDATE {$this->table} SET status = %s, reason = %s, message = %s, remediation = %s, facts = %s, effect = %s, completed_at = %s, $projection_sql WHERE $where AND status = 'incomplete'",
				...array_merge(
					array(
						$status,
						$reason,
						$message,
						$remediation,
						$encoded,
						$effect,
						$completed,
					),
					$projection_args,
					array( $value )
				)
			)
		);
		if ( 1 === $result ) {
			$written = array(
				'status'       => $status,
				'reason'       => $reason,
				'facts'        => $encoded,
				'completed_at' => $completed,
			);
			// A correlation-addressed write is inside its caller's transaction; settle_transaction() announces it.
			if ( null === $id ) {
				$this->uncommitted[] = array( 'correlation = %s', (string) $correlation, $written );
			} else {
				$this->announce( array( array( 'id = %d', $id, $written ) ) );
			}
			return true;
		}
		if ( 0 !== $result ) {
			return $this->unrecorded( 'complete', 'failed', $id, $correlation );
		}
		$rows     = $this->rows( $this->prepare( "SELECT status,reason,message,remediation,facts,effect FROM {$this->table} WHERE $where", $value ) );
		$expected = array(
			'status'      => $status,
			'reason'      => $reason,
			'message'     => $message,
			'remediation' => $remediation,
			'facts'       => $encoded,
			'effect'      => $effect,
		);
		if ( isset( $rows[0] ) && $expected === $rows[0] ) {
			return true;
		}
		// The row is gone, unreadable or already finished with another outcome.
		return $this->unrecorded( 'complete', 'refused', $id, $correlation );
	}

	/**
	 * The owner of the transaction around correlation-addressed writes calls this when it ends: the outcomes they
	 * stored are announced after a verified commit and dropped otherwise.
	 */
	public function settle_transaction( bool $committed ): void {
		$stored            = $this->uncommitted;
		$this->uncommitted = array();
		// A rollback only discards: it must not run other outcomes' listeners before its ROLLBACK.
		if ( $committed ) {
			$this->announce( $stored );
		}
	}

	/**
	 * Runs Booster's work and holds the action for every outcome stored meanwhile until the outermost such work has
	 * returned, so a listener's exception cannot skip that work's own completion steps. Work that throws leaves its
	 * outcomes queued for the next announcement, so no listener replaces that exception.
	 *
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	public static function announce_after( Closure $work ): mixed {
		++self::$holding;
		try {
			$result = $work();
		} finally {
			--self::$holding;
		}
		self::release();
		return $result;
	}

	/**
	 * Fires the held outcomes in order; work that ends the request inside announce_after() calls this first. Each
	 * outcome leaves the queue before its listeners run, so a listener's exception never repeats one. During
	 * WordPress's shutdown action they wait for Booster's last callback, so a listener cannot skip Booster's own
	 * shutdown work, and after a download anything listeners print is discarded.
	 */
	public static function announce_held(): void {
		if ( ! self::$finishing && function_exists( 'doing_action' ) && doing_action( 'shutdown' ) ) {
			return;
		}
		$level     = ob_get_level();
		$buffering = self::$discarding && ob_start( static fn (): string => '' );
		try {
			while ( array() !== self::$held ) {
				$next = array_shift( self::$held );
				$next();
			}
		} finally {
			// Closes the buffers listeners left above the discarding one, stopping at one PHP will not remove or that has
			// its own output handler, so cleanup never loops or runs listener code that could replace their exception.
			while ( $buffering && ob_get_level() > $level ) {
				$status = ob_get_status();
				if ( ob_get_level() > $level + 1 && ( 0 === ( $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) || 'default output handler' !== $status['name'] ) ) {
					break;
				}
				ob_end_clean();
			}
		}
	}

	/** Booster's last shutdown callback: fires what is still held, after Booster's own shutdown work. */
	public static function announce_at_shutdown(): void {
		self::$finishing = true;
		self::announce_held();
	}

	/** The response has ended with a download: whatever listeners print for the rest of the request is discarded. */
	public static function discard_output(): void {
		self::$discarding = true;
	}

	/**
	 * Holds outcomes stored while WordPress's own update call runs, wp_update_plugins() or wp_update_themes(), until
	 * that call has saved its transient, so a listener's exception cannot skip its remaining packages or that save.
	 */
	public static function defer_update_checks(): void {
		foreach ( array( 'update_plugins', 'update_themes' ) as $transient ) {
			if ( array() !== self::update_calls( $transient )[0] ) {
				self::$deferred[ $transient ] = true;
			}
		}
	}

	/**
	 * Records the update call's preliminary save as WordPress starts it, whether or not it is then written.
	 * WordPress's update call saves directly twice, preliminary then final from a later line, so a direct save from
	 * a line no later than the recorded one starts a new call.
	 */
	public static function update_checks_saving( string $transient ): void {
		$save = self::direct_save( $transient );
		if ( null !== $save && $save[0] <= ( self::$preliminary[ $transient ] ?? PHP_INT_MAX ) ) {
			self::$preliminary[ $transient ] = $save[0];
		}
	}

	/**
	 * Ends the hold when this save is the update call's own final save: not its preliminary save, a save nested inside
	 * another save, or one a nested call or another hook makes.
	 */
	public static function update_checks_saved( string $transient ): void {
		$save = self::direct_save( $transient );
		if ( null !== $save && $save[0] > ( self::$preliminary[ $transient ] ?? PHP_INT_MAX ) ) {
			unset( self::$preliminary[ $transient ], self::$deferred[ $transient ] );
			self::$saved[ $transient ][ $save[1] ] = $save[0];
		}
		self::release();
	}

	/**
	 * The line and stack depth of the outermost active update call's own set_site_transient() call when this is it,
	 * and no save is nested.
	 *
	 * @return ?array{int, int}
	 */
	private static function direct_save( string $transient ): ?array {
		[ $calls, $saves ] = self::update_calls( $transient );
		return 1 === $saves && 1 === count( $calls ) && 'set_site_transient' === $calls[0][0] ? array( $calls[0][1], $calls[0][2] ) : null;
	}

	/**
	 * Read from the real call stack, because WordPress leaves a hook an exception unwound on its current-filter
	 * list: each active global wp_update_{transient}() call above any already-saved outer call, innermost first, with
	 * the global function it is calling, the line it calls it from and its bottom-up stack depth, and how many global
	 * set_site_transient() calls are live inside the outermost active one.
	 *
	 * @return array{list<array{string, int, int}>, int}
	 */
	private static function update_calls( string $transient ): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Reads which WordPress update call is still running; nothing is printed or stored.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS );
		$total  = count( $frames );
		foreach ( self::$saved[ $transient ] ?? array() as $depth => $saved_line ) {
			$idx    = $total - $depth;
			$frame  = $frames[ $idx ] ?? array();
			$callee = $idx > 0 ? ( $frames[ $idx - 1 ] ?? array() ) : array();
			if ( isset( $frame['class'] ) || isset( $callee['class'] ) || ( $frame['function'] ?? '' ) !== 'wp_' . $transient || 'set_site_transient' !== ( $callee['function'] ?? '' ) || ( $callee['line'] ?? 0 ) !== $saved_line ) {
				unset( self::$saved[ $transient ][ $depth ] );
			}
		}
		if ( array() === ( self::$saved[ $transient ] ?? null ) ) {
			unset( self::$saved[ $transient ] );
		}
		$calls  = array();
		$saves  = 0;
		$inside = 0;
		foreach ( $frames as $index => $frame ) {
			if ( isset( $frame['class'] ) ) {
				continue;
			}
			$inside += 'set_site_transient' === $frame['function'] ? 1 : 0;
			if ( 'wp_' . $transient === $frame['function'] ) {
				$depth = $total - $index;
				if ( isset( self::$saved[ $transient ][ $depth ] ) ) {
					break;
				}
				$callee  = $frames[ $index - 1 ] ?? array();
				$calls[] = array( isset( $callee['class'] ) ? '' : $callee['function'] ?? '', $callee['line'] ?? 0, $depth );
				$saves   = $inside;
			}
		}
		return array( $calls, $saves );
	}

	/** Fires the held outcomes once no Booster work holds them and every update call holding them has ended. */
	private static function release(): void {
		foreach ( array_keys( self::$deferred + self::$saved ) as $transient ) {
			if ( array() === self::update_calls( $transient )[0] ) {
				unset( self::$deferred[ $transient ] );
			}
		}
		if ( 0 === self::$holding && array() === self::$deferred ) {
			self::announce_held();
		}
	}

	/**
	 * Queues every outcome before any listener runs, then fires them unless announce_after() holds them.
	 *
	 * @param list<array{string, int|string, array<string, string>}> $outcomes Each row's filter, its value and the columns the write stored.
	 */
	private function announce( array $outcomes ): void {
		foreach ( $outcomes as list( $where, $value, $written ) ) {
			self::$held[] = fn () => $this->fire( $where, $value, $written );
		}
		self::release();
	}

	/**
	 * Fires the public action only when the stored row still holds what was written: a COMMIT acknowledged by a
	 * reconnected session leaves the earlier row. A listener's exception propagates, as with any action.
	 *
	 * @param array<string, string> $written
	 */
	private function fire( string $where, int|string $value, array $written ): void {
		if ( ! has_action( 'ran_booster_activity_recorded' ) && ! has_action( 'all' ) ) {
			return;
		}
		try {
			$row = $this->rows( $this->prepare( "SELECT correlation,operation,provider,subject_type,subject_identity,status,stage,reason,actor,started_at,completed_at,facts,provenance FROM {$this->table} WHERE $where", $value ) )[0] ?? null;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'An Activity action was not fired.',
				$failure,
				array_filter(
					array(
						'step'           => 'activity.recorded',
						'event'          => 'unconfirmed',
						'correlation_id' => is_string( $value ) ? $value : ( $this->begun[ $value ][1] ?? null ),
					)
				)
			);
			return;
		}
		if ( null === $row || array() !== array_diff_assoc( $written, $row ) ) {
			BoosterLogger::log(
				'An Activity action was not fired.',
				array_filter(
					array(
						'step'           => 'activity.recorded',
						'event'          => 'unconfirmed',
						'correlation_id' => is_string( $value ) ? $value : ( $this->begun[ $value ][1] ?? null ),
					)
				)
			);
			return;
		}
		// Deployments and unconfirmed non-deployment outcomes are announced while their row stays incomplete.
		$attention = 'incomplete' === $row['status'];
		$reason    = $row['reason'];
		if ( $attention ) {
			$facts   = json_decode( (string) $row['facts'], true );
			$outcome = is_array( $facts ) && is_string( $facts['deployment_outcome'] ?? null ) ? $facts['deployment_outcome'] : '';
			$reason  = match ( true ) {
				'' !== $outcome => $outcome,
				'deployment.needs_attention' === $row['stage'] => '',
				default => $row['stage'],
			};
		}
		$operation = match ( (string) $row['operation'] ) {
			'install' => 'package.install',
			'update'  => 'package.update',
			default   => (string) $row['operation'],
		};
		/**
		 * Fires once when an Activity record's outcome is stored. See docs/deployment-activity-reporting.md.
		 *
		 * @param array{correlation:string,operation:string,provider:string,subject_type:string,subject_identity:string,status:string,reason:string,actor:int,started_at:string,completed_at:string} $record
		 */
		do_action(
			'ran_booster_activity_recorded',
			array(
				'correlation'      => (string) $row['correlation'],
				'operation'        => FailureText::identifier( $operation ) ?? '',
				'provider'         => (string) $row['provider'],
				'subject_type'     => (string) $row['subject_type'],
				'subject_identity' => $this->public_identity( (string) $row['subject_type'], (string) $row['subject_identity'], (string) $row['provenance'] ),
				'status'           => $attention ? 'needs_attention' : (string) $row['status'],
				'reason'           => FailureText::identifier( is_string( $reason ) ? $reason : '' ) ?? '',
				'actor'            => (int) $row['actor'],
				'started_at'       => (string) $row['started_at'],
				'completed_at'     => (string) $row['completed_at'],
			)
		);
	}

	/** The stored identity when it has its subject type's shape, otherwise empty. A shape check, not secret detection. */
	private function public_identity( string $type, string $identity, string $provenance ): string {
		$shape = match ( $type ) {
			'plugin' => '[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*\.php)?',
			'theme' => '[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)?',
			// A provider-reported repository identity is whatever text the provider passed.
			'repository' => 'provider' === $provenance || 1 === preg_match( '#://|(?:\A|/)\.\.?(?:/|\z)|(?:\A|[/:])(?:(?i:gh[pousr]_|github_pat_)|AT(?:BB|CTT|ATT))#', $identity ) ? null : '[A-Za-z0-9._{}:~-]+(?:/[A-Za-z0-9._{}:~-]+)*',
			'provider' => '[a-z0-9_-]{1,32}',
			'site' => 'site',
			default => null,
		};
		return null !== $shape && 1 === preg_match( '#\A' . $shape . '\z#', $identity ) ? $identity : '';
	}

	/**
	 * Logs one line, codes only, for a write that was refused or failed, and returns the write's false. It reads
	 * nothing: a row begun by another request or instance is logged without its operation and correlation.
	 *
	 * @param 'begin'|'progress'|'complete'    $step
	 * @param 'unavailable'|'refused'|'failed'|'text_omitted' $event
	 */
	private function unrecorded( string $step, string $event, ?int $id = null, ?string $correlation = null, ?string $operation = null, string $message = 'An Activity write was not recorded.' ): false {
		$begun = null !== $id ? ( $this->begun[ $id ] ?? null ) : null;
		BoosterLogger::log(
			$message,
			array_filter(
				array(
					'step'           => 'activity.' . $step,
					'event'          => $event,
					'operation'      => $operation ?? $begun[0] ?? null,
					'correlation_id' => $correlation ?? $begun[1] ?? null,
				)
			)
		);
		return false;
	}

	/**
	 * Bounded history source, including protected unresolved deployment reports.
	 * @param array<string,string> $filters
	 * @param array{time:string,source:string,id:int}|null $before
	 * @return array{available:bool,records:list<Record>}
	 */
	public function activity_history( array $filters = array(), ?array $before = null, int $limit = 26 ): array {
		$unavailable = array(
			'available' => false,
			'records'   => array(),
		);
		if ( ! $this->available() || $limit < 1 || $limit > 101 ) {
			return $unavailable;
		}
		$where = $this->history_scope_where();
		foreach ( $filters as $key => $value ) {
			if ( 'non_package' === $key ) {
				if ( '1' !== $value ) {
					return $unavailable;
				}
				$where[] = "NOT (CAST(subject_type AS BINARY) IN (CAST('plugin' AS BINARY),CAST('theme' AS BINARY)) AND CAST(subject_identity AS BINARY) <> CAST('' AS BINARY))";
				continue;
			}
			if ( 'correlation' === $key && 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $value ) ) {
				return $unavailable;
			}
			$outcome_filter = 'outcome' === $key;
			$key            = $outcome_filter ? 'status' : $key;
			if ( ! in_array( $key, array( 'subject_type', 'subject_identity', 'provider', 'operation', 'status', 'adoption_token', 'context', 'purpose', 'correlation' ), true ) || strlen( $value ) > 2048 ) {
				return $unavailable;
			}
			if ( $outcome_filter ) {
				$where[] = in_array( $value, self::DEPLOYMENT_STATES, true )
					? $this->prepare( '(CAST(status AS BINARY) = CAST(%s AS BINARY) OR deployment_state = %s)', $value, $value )
					: $this->prepare( 'CAST(status AS BINARY) = CAST(%s AS BINARY)', $value );
				continue;
			}
			$where[] = $this->prepare( "CAST($key AS BINARY) = CAST(%s AS BINARY)", $value );
		}
		if ( null !== $before ) {
			if ( ! in_array( $before['source'], array( 'activity', 'deployment' ), true ) || $before['id'] < 1
				|| 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $before['time'] ) ) {
				return $unavailable;
			}
			$where[] = 'deployment' === $before['source']
				? $this->prepare( 'sort_at <= %s', $before['time'] )
				: $this->prepare( '(sort_at < %s OR (sort_at = %s AND id < %d))', $before['time'], $before['time'], $before['id'] );
		}
		if ( in_array( null, $where, true ) ) {
			return $unavailable;
		}
		$records = $this->rows( "SELECT * FROM {$this->table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY sort_at DESC,id DESC LIMIT ' . $limit );
		return array(
			'available' => null !== $records,
			'records'   => $records ?? array(),
		);
	}

	/**
	 * Choices remain available for retained historical records, including protected deployments.
	 * @return array{available:bool,providers:list<array{provider:string,has_non_package:bool}>,packages:list<array{provider:string,subject_type:string,subject_identity:string}>}
	 */
	public function activity_filter_choices(): array {
		$unavailable = array(
			'available' => false,
			'providers' => array(),
			'packages'  => array(),
		);
		if ( ! $this->available() ) {
			return $unavailable;
		}
		$where = $this->history_scope_where();
		if ( in_array( null, $where, true ) ) {
			return $unavailable;
		}
		$scope     = implode( ' AND ', $where );
		$providers = $this->rows( "SELECT CAST(provider AS BINARY) AS provider, MAX(CASE WHEN CAST(subject_type AS BINARY) IN (CAST('plugin' AS BINARY),CAST('theme' AS BINARY)) AND CAST(subject_identity AS BINARY) <> CAST('' AS BINARY) THEN 0 ELSE 1 END) AS has_non_package FROM {$this->table} WHERE $scope GROUP BY CAST(provider AS BINARY) ORDER BY CAST(provider AS BINARY)" );
		$packages  = $this->rows( "SELECT DISTINCT CAST(provider AS BINARY) AS provider, CAST(subject_type AS BINARY) AS subject_type, CAST(subject_identity AS BINARY) AS subject_identity FROM {$this->table} WHERE $scope AND CAST(subject_type AS BINARY) IN (CAST('plugin' AS BINARY),CAST('theme' AS BINARY)) AND CAST(subject_identity AS BINARY) <> CAST('' AS BINARY) ORDER BY CAST(provider AS BINARY),CAST(subject_type AS BINARY),CAST(subject_identity AS BINARY)" );
		if ( null === $providers || null === $packages ) {
			return $unavailable;
		}
		$provider_choices = array();
		foreach ( $providers as $provider ) {
			// Site rows group under provider '' and keep "Non-package events" offered; the presenter lists no provider for them.
			if ( is_string( $provider['provider'] ?? null ) ) {
				$provider_choices[] = array(
					'provider'        => $provider['provider'],
					'has_non_package' => 1 === (int) ( $provider['has_non_package'] ?? 0 ),
				);
			}
		}
		$package_choices = array();
		foreach ( $packages as $package ) {
			if ( is_string( $package['provider'] ?? null ) && is_string( $package['subject_type'] ?? null ) && is_string( $package['subject_identity'] ?? null ) && '' !== $package['provider'] && '' !== $package['subject_identity'] ) {
				$package_choices[] = array(
					'provider'         => $package['provider'],
					'subject_type'     => $package['subject_type'],
					'subject_identity' => $package['subject_identity'],
				);
			}
		}
		return array(
			'available' => true,
			'providers' => $provider_choices,
			'packages'  => $package_choices,
		);
	}

	/** @return array{available:bool,latest:?Record,observation:?Record} */
	public function summary( string $subject_type, string $subject_identity, string $adoption_token, string $context, string $purpose ): array {
		$unavailable = array(
			'available'   => false,
			'latest'      => null,
			'observation' => null,
		);
		if ( ! $this->available() || self::ADDON_REPORT_PURPOSE === $purpose || ! in_array( $purpose, self::PURPOSES, true ) ) {
			return $unavailable;
		}
		try {
			AdoptionIdentity::parse( $adoption_token );
		} catch ( InvalidArgumentException ) {
			return $unavailable;
		}
		$where = $this->prepare(
			'context_key = %s AND CAST(subject_type AS BINARY) = CAST(%s AS BINARY) AND subject_identity = %s AND adoption_token = %s AND context = %s AND CAST(purpose AS BINARY) = CAST(%s AS BINARY)',
			hash( 'sha256', $subject_type . "\0" . $subject_identity . "\0" . $adoption_token . "\0" . $context ),
			$subject_type,
			$subject_identity,
			$adoption_token,
			$context,
			$purpose
		);
		if ( null === $where ) {
			return $unavailable;
		}
		// A skipped row leads only when the context has nothing else, so a skip never hides a result.
		$latest   = $this->rows( "SELECT * FROM {$this->table} WHERE $where ORDER BY status = 'skipped', id DESC LIMIT 1" );
		$observed = $this->rows( "SELECT * FROM {$this->table} WHERE $where AND effect <> 'none' ORDER BY id DESC LIMIT 1" );
		if ( null === $latest || null === $observed ) {
			return $unavailable;
		}
		return array(
			'available'   => true,
			'latest'      => $latest[0] ?? null,
			'observation' => $observed[0] ?? null,
		);
	}

	/**
	 * Passive display only: the newest row (or newest established row) for this adoption, whatever settings revision recorded it.
	 *
	 * @return array{available:bool,record:?Record}
	 */
	public function latest_for_adoption( string $subject_type, string $subject_identity, string $adoption_token, string $purpose, bool $established_only = false ): array {
		$unavailable = array(
			'available' => false,
			'record'    => null,
		);
		if ( ! $this->available() || self::ADDON_REPORT_PURPOSE === $purpose || ! in_array( $purpose, self::PURPOSES, true ) ) {
			return $unavailable;
		}
		$where = $this->prepare( 'CAST(subject_type AS BINARY) = CAST(%s AS BINARY) AND subject_identity = %s AND adoption_token = %s AND CAST(purpose AS BINARY) = CAST(%s AS BINARY)', $subject_type, $subject_identity, $adoption_token, $purpose );
		$where = null !== $where && $established_only ? $where . " AND effect <> 'none'" : $where;
		$rows  = null === $where ? null : $this->rows( "SELECT * FROM {$this->table} WHERE $where ORDER BY id DESC LIMIT 1" );

		return null === $rows
			? $unavailable
			: array(
				'available' => true,
				'record'    => $rows[0] ?? null,
			);
	}

	/**
	 * Batch read exact-context check summaries in two bounded queries per chunk of 50 targets.
	 *
	 * @param list<array{subject_type:string,subject_identity:string,adoption_token:string,context:string,purpose:string}> $targets
	 * @return array{available:bool,summaries:list<array{available:bool,latest:?Record,observation:?Record}>}
	 */
	public function summaries( array $targets ): array {
		if ( array() === $targets ) {
			return array(
				'available' => true,
				'summaries' => array(),
			);
		}
		if ( 1 === count( $targets ) ) {
			$only = $this->summary(
				$targets[0]['subject_type'],
				$targets[0]['subject_identity'],
				$targets[0]['adoption_token'],
				$targets[0]['context'],
				$targets[0]['purpose']
			);

			return array(
				'available' => $only['available'],
				'summaries' => array( $only ),
			);
		}
		$unavailable_entry = array(
			'available'   => false,
			'latest'      => null,
			'observation' => null,
		);
		$unavailable       = array(
			'available' => false,
			'summaries' => array_fill( 0, count( $targets ), $unavailable_entry ),
		);
		if ( ! $this->available() ) {
			return $unavailable;
		}
		$keys      = array();
		$summaries = array();
		foreach ( $targets as $index => $target ) {
			if ( self::ADDON_REPORT_PURPOSE === $target['purpose'] || ! in_array( $target['purpose'], self::PURPOSES, true ) ) {
				return $unavailable;
			}
			try {
				AdoptionIdentity::parse( $target['adoption_token'] );
			} catch ( InvalidArgumentException ) {
				return $unavailable;
			}
			$keys[ $index ]      = hash( 'sha256', $target['subject_type'] . "\0" . $target['subject_identity'] . "\0" . $target['adoption_token'] . "\0" . $target['context'] );
			$summaries[ $index ] = array(
				'available'   => true,
				'latest'      => null,
				'observation' => null,
			);
		}

		$all_available = true;
		foreach ( array_chunk( array_keys( $targets ), 50 ) as $chunk ) {
			$chunk_keys     = array();
			$chunk_purposes = array();
			foreach ( $chunk as $index ) {
				$chunk_keys[ $keys[ $index ] ]                   = true;
				$chunk_purposes[ $targets[ $index ]['purpose'] ] = true;
			}
			$unique_keys     = array_keys( $chunk_keys );
			$unique_purposes = array_keys( $chunk_purposes );
			$key_holders     = implode( ',', array_fill( 0, count( $unique_keys ), '%s' ) );
			$purpose_holders = implode( ',', array_fill( 0, count( $unique_purposes ), 'CAST(%s AS BINARY)' ) );
			$where           = $this->prepare(
				"context_key IN ($key_holders) AND CAST(purpose AS BINARY) IN ($purpose_holders)",
				...$unique_keys,
				...$unique_purposes
			);
			$latest          = null === $where ? null : $this->rows( "SELECT * FROM {$this->table} WHERE id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY context_key, purpose ORDER BY status = 'skipped', id DESC) AS rn FROM {$this->table} WHERE $where) AS ranked WHERE rn = 1)" );
			$observed        = null === $where || null === $latest ? null : $this->rows( "SELECT * FROM {$this->table} WHERE id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY context_key, purpose ORDER BY id DESC) AS rn FROM {$this->table} WHERE $where AND effect <> 'none') AS ranked WHERE rn = 1)" );
			if ( null === $latest || null === $observed ) {
				$all_available = false;
				foreach ( $chunk as $index ) {
					$summaries[ $index ] = $unavailable_entry;
				}
				continue;
			}
			foreach ( array(
				'latest'      => $latest,
				'observation' => $observed,
			) as $field => $rows ) {
				foreach ( $rows as $row ) {
					foreach ( $chunk as $index ) {
						$target = $targets[ $index ];
						if ( null === $summaries[ $index ][ $field ]
							&& ( $row['context_key'] ?? null ) === $keys[ $index ]
							&& ( $row['subject_type'] ?? null ) === $target['subject_type']
							&& ( $row['subject_identity'] ?? null ) === $target['subject_identity']
							&& ( $row['adoption_token'] ?? null ) === $target['adoption_token']
							&& ( $row['context'] ?? null ) === $target['context']
							&& ( $row['purpose'] ?? null ) === $target['purpose'] ) {
							$summaries[ $index ][ $field ] = $row;
						}
					}
				}
			}
		}

		return array(
			'available' => $all_available,
			'summaries' => array_values( $summaries ),
		);
	}

	/**
	 * Batch passive display read across settings revisions in one bounded query per chunk of 50 targets.
	 *
	 * @param list<array{subject_type:string,subject_identity:string,adoption_token:string,purpose:string}> $targets
	 * @return array{available:bool,results:list<array{available:bool,record:?Record}>}
	 */
	public function latest_for_adoptions( array $targets, bool $established_only = false ): array {
		if ( array() === $targets ) {
			return array(
				'available' => true,
				'results'   => array(),
			);
		}
		if ( 1 === count( $targets ) ) {
			$only = $this->latest_for_adoption(
				$targets[0]['subject_type'],
				$targets[0]['subject_identity'],
				$targets[0]['adoption_token'],
				$targets[0]['purpose'],
				$established_only
			);

			return array(
				'available' => $only['available'],
				'results'   => array( $only ),
			);
		}
		$unavailable_entry = array(
			'available' => false,
			'record'    => null,
		);
		$unavailable       = array(
			'available' => false,
			'results'   => array_fill( 0, count( $targets ), $unavailable_entry ),
		);
		if ( ! $this->available() ) {
			return $unavailable;
		}
		foreach ( $targets as $target ) {
			if ( self::ADDON_REPORT_PURPOSE === $target['purpose'] || ! in_array( $target['purpose'], self::PURPOSES, true ) ) {
				return $unavailable;
			}
		}
		$results       = array_fill(
			0,
			count( $targets ),
			array(
				'available' => true,
				'record'    => null,
			)
		);
		$all_available = true;
		foreach ( array_chunk( array_keys( $targets ), 50 ) as $chunk ) {
			$clauses = array();
			foreach ( $chunk as $index ) {
				$target    = $targets[ $index ];
				$clauses[] = $this->prepare(
					'(CAST(subject_type AS BINARY) = CAST(%s AS BINARY) AND subject_identity = %s AND adoption_token = %s AND CAST(purpose AS BINARY) = CAST(%s AS BINARY))',
					$target['subject_type'],
					$target['subject_identity'],
					$target['adoption_token'],
					$target['purpose']
				);
			}
			$rows = in_array( null, $clauses, true )
				? null
				: $this->rows( "SELECT * FROM {$this->table} WHERE id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY subject_type, subject_identity, adoption_token, purpose ORDER BY id DESC) AS rn FROM {$this->table} WHERE (" . implode( ' OR ', $clauses ) . ')' . ( $established_only ? " AND effect <> 'none'" : '' ) . ') AS ranked WHERE rn = 1)' );
			if ( null === $rows ) {
				$all_available = false;
				foreach ( $chunk as $index ) {
					$results[ $index ] = $unavailable_entry;
				}
				continue;
			}
			foreach ( $rows as $row ) {
				foreach ( $chunk as $index ) {
					$target = $targets[ $index ];
					if ( null === $results[ $index ]['record']
						&& ( $row['subject_type'] ?? null ) === $target['subject_type']
						&& ( $row['subject_identity'] ?? null ) === $target['subject_identity']
						&& ( $row['adoption_token'] ?? null ) === $target['adoption_token']
						&& ( $row['purpose'] ?? null ) === $target['purpose'] ) {
						$results[ $index ]['record'] = $row;
					}
				}
			}
		}

		return array(
			'available' => $all_available,
			'results'   => array_values( $results ),
		);
	}

	/**
	 * The one reading of each managed package's update state for its current adoption: an unresolved
	 * deployment or a running deployment older than STUCK_RUNNING_SECONDS needs review; otherwise the
	 * newest decisive branch deployment, native release update, or successful in-place source switch
	 * by completion time decides needs_review, failed, or clear. Unavailable storage is never an all-clear.
	 *
	 * @param list<array{subject_type:string,subject_identity:string,adoption_token:string}> $packages
	 * @return array{available:bool,outcomes:list<array{state:'needs_review'|'failed'|'clear',record:?Record}>}
	 */
	public function decisive_update_outcomes( array $packages ): array {
		$unavailable = array(
			'available' => false,
			'outcomes'  => array(),
		);
		$keys        = array();
		$outcomes    = array();
		foreach ( $packages as $package ) {
			$capture = $package + array(
				'context'    => '',
				'purpose'    => null,
				'provenance' => 'core',
			);
			try {
				$this->validate_capture( $capture );
			} catch ( InvalidArgumentException ) {
				return $unavailable;
			}
			$keys[]     = $this->context_key( $capture );
			$outcomes[] = array(
				'state'  => 'clear',
				'record' => null,
			);
		}
		$stuck = $this->prepare( 'sort_at <= %s', gmdate( 'Y-m-d H:i:s', time() - self::STUCK_RUNNING_SECONDS ) );
		$scope = array() === $keys ? '0 = 1' : $this->prepare( 'context_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', ...$keys );
		$rows  = ! $this->available() || null === $scope || null === $stuck
			? null
			: $this->rows( "SELECT * FROM {$this->table} WHERE id IN (" . $this->decisive_ids_sql( $scope ) . ") OR ($scope AND purpose IS NULL AND deployment_attempt_id IS NOT NULL AND deployment_state = 'needs_attention' AND deployment_resolved_at IS NULL) OR ($scope AND purpose IS NULL AND deployment_attempt_id IS NOT NULL AND deployment_state = 'running' AND deployment_resolved_at IS NULL AND completed_at IS NULL AND $stuck) ORDER BY id DESC" );
		if ( null === $rows ) {
			return $unavailable;
		}
		foreach ( $rows as $row ) {
			foreach ( $packages as $index => $package ) {
				if ( 'needs_review' === $outcomes[ $index ]['state'] || $keys[ $index ] !== $row['context_key'] || $package['subject_type'] !== $row['subject_type'] || $package['subject_identity'] !== $row['subject_identity'] || $package['adoption_token'] !== $row['adoption_token'] ) {
					continue;
				}
				$facts              = json_decode( (string) $row['facts'], true );
				$review             = 'incomplete' === $row['status'] && null === ( is_array( $facts ) ? $facts['deployment_resolved_at'] ?? null : null );
				$outcomes[ $index ] = array(
					'state'  => $review ? 'needs_review' : ( 'succeeded' === $row['status'] ? 'clear' : 'failed' ),
					'record' => $row,
				);
			}
		}
		return array(
			'available' => true,
			'outcomes'  => $outcomes,
		);
	}

	/**
	 * Passive release-update outcome reader scoped by current adoption.
	 *
	 * An active decisive failed or needs_review outcome outranks any later refusal so package
	 * screens match Overview; otherwise returns the latest post-adoption refusal after any clearing
	 * success, or null when clear.
	 *
	 * @return array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?Record}
	 */
	public function latest_release_update_outcome( string $subject_type, string $subject_identity, string $adoption_token ): array {
		$unavailable = array(
			'available' => false,
			'state'     => null,
			'record'    => null,
		);
		if ( ! in_array( $subject_type, array( 'plugin', 'theme' ), true ) ) {
			return $unavailable;
		}
		$decisive = $this->decisive_update_outcomes(
			array(
				array(
					'subject_type'     => $subject_type,
					'subject_identity' => $subject_identity,
					'adoption_token'   => $adoption_token,
				),
			)
		);
		$outcome  = $decisive['outcomes'][0] ?? null;
		if ( ! $decisive['available'] || null === $outcome ) {
			return $unavailable;
		}
		if ( 'clear' !== $outcome['state'] ) {
			return array(
				'available' => true,
				'state'     => $outcome['state'],
				'record'    => $outcome['record'],
			);
		}
		$cleared = $outcome['record'];
		$cutoff  = is_array( $cleared ) && is_string( $cleared['completed_at'] ?? null ) && is_numeric( $cleared['id'] ?? null )
			? $this->prepare( ' AND (completed_at > %s OR (completed_at = %s AND id > %d))', $cleared['completed_at'], $cleared['completed_at'], (int) $cleared['id'] )
			: '';
		$where   = null === $cutoff ? null : $this->prepare( "context_key = %s AND subject_type = %s AND subject_identity = %s AND adoption_token = %s AND purpose IS NULL AND deployment_attempt_id IS NULL AND provenance = 'core' AND operation = 'package.update' AND status = 'rejected' AND completed_at IS NOT NULL", hash( 'sha256', $subject_type . "\0" . $subject_identity . "\0" . $adoption_token . "\0" ), $subject_type, $subject_identity, $adoption_token );
		$rows    = null === $where ? null : $this->rows( "SELECT * FROM {$this->table} WHERE {$where}{$cutoff} ORDER BY completed_at DESC, id DESC LIMIT 1" );
		if ( null === $rows ) {
			return $unavailable;
		}
		$row = $rows[0] ?? null;
		$row = null !== $row && $row['subject_type'] === $subject_type && $row['subject_identity'] === $subject_identity && $row['adoption_token'] === $adoption_token ? $row : null;

		return array(
			'available' => true,
			'state'     => null !== $row ? 'refused' : null,
			'record'    => $row,
		);
	}

	/**
	 * Existing composition supplies current active contexts; absence is not an empty authoritative inventory.
	 * @param list<Capture> $current_contexts
	 */
	public function prune( array $current_contexts ): int|false {
		if ( ! $this->available() ) {
			return false;
		}
		$active     = array();
		$deployment = array();
		foreach ( $current_contexts as $capture ) {
			try {
				$this->validate_capture( $capture );
			} catch ( InvalidArgumentException ) {
				return false;
			}
			if ( null !== $capture['adoption_token'] && null === $capture['purpose'] && '' === $capture['context'] ) {
				$deployment[] = $this->context_key( $capture );
			}
			if ( null === $capture['adoption_token'] || null === $capture['purpose'] ) {
				continue;
			}
			$active[] = $this->prepare( '(context_key = %s AND CAST(subject_type AS BINARY) = CAST(%s AS BINARY) AND subject_identity = %s AND adoption_token = %s AND context = %s AND CAST(purpose AS BINARY) = CAST(%s AS BINARY))', $this->context_key( $capture ), $capture['subject_type'], $capture['subject_identity'], $capture['adoption_token'], $capture['context'], $capture['purpose'] );
		}
		if ( in_array( null, $active, true ) ) {
			return false;
		}
		$active_sql = empty( $active ) ? '0 = 1' : implode( ' OR ', $active );
		$decisive   = array() === $deployment ? '0 = 1' : $this->prepare( 'context_key IN (' . implode( ',', array_fill( 0, count( $deployment ), '%s' ) ) . ')', ...$deployment );
		if ( null === $decisive ) {
			return false;
		}
		// UNION materializes the same-table protection query on supported MySQL/MariaDB. The last two branches keep what summary() shows: the newest established row and the newest row that is not a skip.
		$protection        = "SELECT retained_id FROM (SELECT MAX(id) retained_id FROM {$this->table} WHERE $active_sql GROUP BY context_key,purpose,subject_type,subject_identity,adoption_token,context UNION SELECT MAX(id) retained_id FROM {$this->table} WHERE ($active_sql) AND effect <> 'none' GROUP BY context_key,purpose,subject_type,subject_identity,adoption_token,context UNION SELECT MAX(id) retained_id FROM {$this->table} WHERE ($active_sql) AND status <> 'skipped' GROUP BY context_key,purpose,subject_type,subject_identity,adoption_token,context UNION " . $this->decisive_ids_sql( $decisive ) . ') AS protected_activity';
		$retention         = self::retention_policy();
		$maximum_rows      = $retention['maximum_rows'];
		$deployment_safety = $this->deployment_safety_sql();
		$rows              = $this->rows( $this->prepare( "SELECT id,status FROM {$this->table} WHERE id NOT IN ($protection) AND NOT ($deployment_safety) AND (started_at < %s OR id NOT IN (SELECT id FROM (SELECT id FROM {$this->table} ORDER BY id DESC LIMIT $maximum_rows) AS retained)) ORDER BY id LIMIT 100", gmdate( 'Y-m-d H:i:s', time() - $retention['maximum_days'] * 86400 ) ) );
		if ( null === $rows ) {
			return false;
		}
		if ( array() === $rows ) {
			return 0;
		}
		$candidates = array();
		foreach ( $rows as $row ) {
			$candidates[] = $this->prepare( '(id = %d AND status = %s)', (int) $row['id'], $row['status'] );
		}
		if ( in_array( null, $candidates, true ) ) {
			return false;
		}
		// Recheck each snapshot status and current protection in one bounded deletion.
		$selected = implode( ' OR ', $candidates );
		$result   = $this->query( "DELETE FROM {$this->table} WHERE ($selected) AND id NOT IN ($protection) AND NOT ($deployment_safety)" );
		return is_int( $result ) && $result >= 0 ? $result : false;
	}

	private function deployment_safety_sql(): string {
		return "(deployment_attempt_id IS NOT NULL AND (deployment_state IN ('queued','running') OR (deployment_state = 'needs_attention' AND deployment_resolved_at IS NULL)))";
	}

	/**
	 * Per adoption, the update outcome that decides a failed or unconfirmed update: the newest by completion time
	 * (ties by id) of a qualifying branch deployment, native release update (excluding refusals), or successful
	 * in-place Branch/Releases source switch. Rows without a completion time never decide.
	 */
	private function decisive_ids_sql( string $scope ): string {
		$refusals   = "'" . implode( "','", self::UPDATE_REFUSALS ) . "'";
		$deployment = "deployment_attempt_id IS NOT NULL AND ((status = 'failed' AND reason NOT IN ($refusals)) OR (status = 'succeeded' AND reason = 'deployed') OR (status = 'incomplete' AND deployment_state = 'needs_attention' AND deployment_resolved_at IS NOT NULL))";
		$release    = "deployment_attempt_id IS NULL AND provenance = 'core' AND ((operation = 'package.update' AND ((status = 'failed' AND reason NOT IN ($refusals)) OR (status = 'succeeded' AND reason = 'release_updated') OR (status = 'incomplete' AND stage = 'release_update.unconfirmed'))) OR (operation = 'package.switch' AND status = 'succeeded' AND reason = 'release_enabled') OR (operation = 'package.switch_to_branch' AND status = 'succeeded' AND reason = 'branch_restored'))";
		return "SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY context_key ORDER BY completed_at DESC, id DESC) AS newest FROM {$this->table} WHERE ($scope) AND purpose IS NULL AND completed_at IS NOT NULL AND (($deployment) OR ($release))) AS decisive WHERE newest = 1";
	}

	/** @return list<string|null> */
	private function history_scope_where(): array {
		$retention    = self::retention_policy();
		$maximum_rows = $retention['maximum_rows'];
		// Keep a package's deciding failure visible, so a link to its filtered history still finds it.
		$deployment_safety = $this->deployment_safety_sql() . " OR (status <> 'succeeded' AND id IN (" . $this->decisive_ids_sql( '1 = 1' ) . '))';
		return array(
			$this->prepare(
				"((started_at >= %s AND id IN (SELECT id FROM (SELECT id FROM {$this->table} ORDER BY id DESC LIMIT $maximum_rows) AS recent_activity)) OR $deployment_safety)",
				gmdate( 'Y-m-d H:i:s', time() - $retention['maximum_days'] * 86400 )
			),
		);
	}

	/**
	 * @param array<string, scalar|null> $facts
	 * @return array{string, list<int|string>}
	 */
	private function projection_assignments( array $facts ): array {
		$clauses = array();
		$args    = array();
		if ( isset( $facts['deployment_attempt_id'] ) && is_int( $facts['deployment_attempt_id'] ) && $facts['deployment_attempt_id'] > 0 ) {
			$clauses[] = 'deployment_attempt_id = %d';
			$args[]    = $facts['deployment_attempt_id'];
		} else {
			$clauses[] = 'deployment_attempt_id = NULL';
		}
		if ( isset( $facts['deployment_state'] ) && is_string( $facts['deployment_state'] ) && in_array( $facts['deployment_state'], self::DEPLOYMENT_STATES, true ) ) {
			$clauses[] = 'deployment_state = %s';
			$args[]    = $facts['deployment_state'];
		} else {
			$clauses[] = 'deployment_state = NULL';
		}
		if ( isset( $facts['deployment_resolved_at'] ) && is_string( $facts['deployment_resolved_at'] ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $facts['deployment_resolved_at'] ) ) {
			$clauses[] = 'deployment_resolved_at = %s';
			$args[]    = $facts['deployment_resolved_at'];
		} else {
			$clauses[] = 'deployment_resolved_at = NULL';
		}
		return array( implode( ', ', $clauses ), $args );
	}

	/**
	 * Upgrade an existing v1 Activity table in place by adding projection columns, backfilling from facts, and adding indexes.
	 *
	 * @param array{
	 *     columns: array<string, array{type: string, nullable: bool, default: ?string, extra: string}>,
	 *     indexes: array<string, array{0: bool, 1: list<string>}>
	 * } $actual
	 * @return ?bool True when DDL ran, false when already current, null on failure.
	 */
	private function upgrade_schema( mixed $version, array $actual ): ?bool {
		$column_alters = array();
		foreach ( self::PROJECTION_COLUMNS as $column => $definition ) {
			if ( ! isset( $actual['columns'][ $column ] ) ) {
				$column_alters[] = "ADD COLUMN {$column} {$definition}";
			}
		}
		if ( array() !== $column_alters && false === $this->query( "ALTER TABLE {$this->table} " . implode( ', ', $column_alters ) ) ) {
			return null;
		}
		if ( self::SCHEMA_VERSION !== $version && ! $this->backfill_projections() ) {
			return null;
		}
		$index_alters = array();
		foreach ( self::PROJECTION_INDEXES as $name => $clause ) {
			if ( ! isset( $actual['indexes'][ $name ] ) ) {
				$index_alters[] = $clause;
			}
		}
		if ( array() !== $index_alters && false === $this->query( "ALTER TABLE {$this->table} " . implode( ', ', $index_alters ) ) ) {
			return null;
		}
		return array() !== $column_alters || array() !== $index_alters;
	}

	private function backfill_projections(): bool {
		$sql = "UPDATE {$this->table}
			SET deployment_attempt_id = CASE
					WHEN JSON_UNQUOTE(JSON_EXTRACT(facts, '$.deployment_attempt_id')) REGEXP '^[1-9][0-9]*$'
					THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(facts, '$.deployment_attempt_id')) AS UNSIGNED)
					ELSE deployment_attempt_id
				END,
				deployment_state = CASE CAST(JSON_UNQUOTE(JSON_EXTRACT(facts, '$.deployment_state')) AS BINARY)
					WHEN CAST('queued' AS BINARY) THEN 'queued'
					WHEN CAST('running' AS BINARY) THEN 'running'
					WHEN CAST('succeeded' AS BINARY) THEN 'succeeded'
					WHEN CAST('failed' AS BINARY) THEN 'failed'
					WHEN CAST('needs_attention' AS BINARY) THEN 'needs_attention'
					ELSE deployment_state
				END,
				deployment_resolved_at = CASE
					WHEN JSON_UNQUOTE(JSON_EXTRACT(facts, '$.deployment_resolved_at')) REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
					THEN STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(facts, '$.deployment_resolved_at')), '%Y-%m-%d %H:%i:%s')
					ELSE deployment_resolved_at
				END
			WHERE JSON_VALID(facts)
				AND (
					(deployment_attempt_id IS NULL AND JSON_EXTRACT(facts, '$.deployment_attempt_id') IS NOT NULL)
					OR (deployment_state IS NULL AND JSON_EXTRACT(facts, '$.deployment_state') IS NOT NULL)
					OR (deployment_resolved_at IS NULL AND JSON_EXTRACT(facts, '$.deployment_resolved_at') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(facts, '$.deployment_resolved_at')) <> 'null')
				)";
		return false !== $this->query( $sql );
	}

	/** Coupled callers hold a transaction: the first read pins engine and indexes until it ends. */
	private function transactional_storage(): bool {
		if ( null === $this->rows( "SELECT id FROM {$this->table} WHERE id = 0" ) ) {
			return false;
		}
		$inspected = $this->inspect_table_storage();
		return null !== $inspected && $this->has_required_storage( $inspected );
	}

	/**
	 * Reuse Database's InnoDB, lower_case_table_names, column and index inspector without affecting Core readiness.
	 *
	 * @return array{
	 *     columns: array<string, array{type: string, nullable: bool, default: ?string, extra: string}>,
	 *     indexes: array<string, array{0: bool, 1: list<string>}>
	 * }|null
	 */
	private function inspect_table_storage(): ?array {
		$schema_connection = $this->schema_connection();
		if ( null === $schema_connection ) {
			return null;
		}
		try {
			$this->schema_inspector ??= new Database( $schema_connection );
			return $this->schema_inspector->inspect_table_storage( $this->table );
		} catch ( DatabaseLifecycleFailure ) {
			return null;
		}
	}

	/** @param array<string, array{type: string, nullable: bool, default: ?string, extra: string}> $columns */
	private function has_base_columns( array $columns ): bool {
		foreach ( self::BASE_COLUMNS as $column ) {
			if ( ! isset( $columns[ $column ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array{
	 *     columns: array<string, array{type: string, nullable: bool, default: ?string, extra: string}>,
	 *     indexes: array<string, array{0: bool, 1: list<string>}>
	 * } $inspected
	 */
	private function has_required_storage( array $inspected ): bool {
		if ( ! $this->has_base_columns( $inspected['columns'] ) ) {
			return false;
		}
		foreach ( self::PROJECTION_TYPES as $column => $type ) {
			$actual = $inspected['columns'][ $column ] ?? null;
			if ( null === $actual || $type !== $actual['type'] || ! $actual['nullable'] ) {
				return false;
			}
		}
		foreach ( self::REQUIRED_INDEXES as $name => $expected ) {
			if ( ( $inspected['indexes'][ $name ] ?? null ) !== $expected ) {
				return false;
			}
		}
		return true;
	}

	/** @param Capture $capture */
	private function validate_capture( array $capture ): void {
		if ( ! in_array( $capture['subject_type'], array( 'plugin', 'theme', 'repository', 'provider', 'site' ), true )
			|| '' === $capture['subject_identity'] || strlen( $capture['subject_identity'] ) > 255
			|| preg_match( '/[\x00-\x1F\x7F]/', $capture['subject_identity'] )
			|| strlen( $capture['context'] ) > 2048
			|| ! in_array( $capture['provenance'], array( 'core', 'provider' ), true )
			|| ( null !== $capture['purpose'] && ! in_array( $capture['purpose'], self::PURPOSES, true ) )
			|| ( self::ADDON_REPORT_PURPOSE === $capture['purpose'] && ( 'site' !== $capture['subject_type'] || null !== $capture['adoption_token'] ) )
			|| ( null !== $capture['purpose'] && self::ADDON_REPORT_PURPOSE !== $capture['purpose'] && null === $capture['adoption_token'] )
			|| ( $capture['actor'] ?? 0 ) < 0 ) {
			throw new InvalidArgumentException( 'Invalid activity context.' );
		}
		if ( null !== $capture['adoption_token'] ) {
			AdoptionIdentity::parse( $capture['adoption_token'] );
		}
	}

	/** Step and reason codes must survive the shared FailureText identifier boundary; operation codes keep the ActivityRequest grammar. */
	private function valid_step_code( string $code ): bool {
		return FailureText::identifier( $code ) === $code && ! CredentialShapedRef::matches( $code );
	}

	private function validate_text( string $code, string $message ): void {
		if ( ! $this->valid_step_code( $code ) ) {
			throw new InvalidArgumentException( 'Invalid activity code.' );
		}
		// Reuse the established provider text boundary, including its secret/header/path exclusions.
		new ProviderDiagnosticResult( 'pass', $code, '' === $message ? 'Activity recorded.' : $message, 'No action required.' );
	}

	/** @param array<string,scalar|null> $facts */
	private function encode_facts( array $facts ): string {
		if ( array_key_exists( 'source_code', $facts ) ) {
			$source_code = \RAN\RepositoryProvider\ProviderFailure::normalize_source_code( $facts['source_code'] );
			if ( null === $source_code ) {
				unset( $facts['source_code'] );
			} else {
				$facts['source_code'] = $source_code;
			}
		}
		foreach ( $facts as $key => $value ) {
			$expiry = 'expires_at' === $key && is_string( $value ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone( 'UTC' ) ) : false;
			$valid  = match ( $key ) {
				'source_code' => true,
				'expiry_state' => in_array( $value, array( 'not_reported', 'unknown', 'known' ), true ),
				'expires_at' => null === $value || ( is_string( $value ) && $expiry instanceof \DateTimeImmutable && $expiry->format( 'Y-m-d\TH:i:s\Z' ) === $value ),
				'webhook_state' => in_array( $value, array( 'succeeded', 'partial', 'ambiguous', 'failed' ), true ),
				'webhook_delivery' => in_array( $value, array( 'configured_pending_delivery', 'verified', 'unverified', 'unknown', 'absent' ), true ),
				'webhook_persistence' => in_array( $value, array( 'partial', 'unconfirmed', 'confirmed', 'not_confirmed' ), true ),
				'diagnostic_passed', 'diagnostic_warning', 'diagnostic_failed', 'diagnostic_not_configured' => is_int( $value ) && $value >= 0 && $value <= 8,
				'plugin_count', 'theme_count', 'credential_count' => is_int( $value ) && $value >= 0 && $value <= 999999,
				'exported_plugins', 'exported_themes', 'exported_credentials' => is_string( $value ) && 1 === preg_match( '//u', $value ) && ! preg_match( '/[\x00-\x1E\x7F]/', $value ) && ! in_array( '', explode( "\x1F", $value ), true ) && strlen( (string) wp_json_encode( $value ) ) <= 1300 && array() === preg_grep( self::SECRET_SHAPE, explode( "\x1F", $value ) ) && array() === preg_grep( self::TOKEN_SHAPE, explode( "\x1F", $value ) ),
				'partial_reason' => in_array( $value, array( null, 'local_incomplete', 'deadline_exhausted', 'remote_calls_exhausted', 'provider_unavailable', 'provider_results_invalid', 'result_limit_exhausted' ), true ),
				'deployment_attempt_id' => is_int( $value ) && $value > 0,
				'deployment_source' => in_array( $value, array( 'manual', 'webhook' ), true ),
				'deployment_package_slug' => is_string( $value ) && '' !== $value && strlen( $value ) <= 191 && 1 === preg_match( '//u', $value ) && ! preg_match( '/[\x00-\x1F\x7F]/', $value ) && ! CredentialShapedRef::matches( $value ),
				'deployment_state' => in_array( $value, self::DEPLOYMENT_STATES, true ),
				'deployment_requested_ref' => null === $value || ( is_string( $value ) && strlen( $value ) <= 255 && 1 === preg_match( '//u', $value ) && ! preg_match( '/[\x00-\x1F\x7F]/', $value ) && ! CredentialShapedRef::matches( $value ) ),
				'deployment_resolved_ref' => null === $value || ( is_string( $value ) && strlen( $value ) <= 191 && 1 === preg_match( '//u', $value ) && ! preg_match( '/[\x00-\x1F\x7F]/', $value ) && ! CredentialShapedRef::matches( $value ) ),
				'deployment_mutation_started_at', 'deployment_finished_at' => null === $value || ( is_string( $value ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value ) ),
				'deployment_resolved_at' => null === $value || ( is_string( $value ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value ) ),
				'deployment_resolved_by' => null === $value || ( is_int( $value ) && $value > 0 ),
				'deployment_settled_by' => 'runner_throw' === $value,
				'branch_refusal' => 'target_is_working_copy' === $value,
				'branch_detail' => is_string( $value ) && null !== BoosterLogger::screened_branch_detail( $value ),
				'branch_reason' => is_string( $value ) && null !== FailureReason::tryFrom( $value ),
				'replaced_outcome' => is_string( $value ) && DeploymentOutcome::is_valid_code( $value ),
				'retry_at' => is_int( $value ) && $value > 0 && $value <= 253402300799,
				'deployment_outcome' => null === $value || ( is_string( $value ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $value ) ),
				'addon_slug' => is_string( $value ) && self::valid_addon_slug( $value ),
				'reason' => is_string( $value ) && in_array( $value, self::ADDON_REPORT_REASONS, true ),
				'error_code' => is_int( $value ) && $value >= 0 && $value <= 999999,
				'rejections' => is_string( $value ) && null !== self::parse_release_rejections( $value ),
				default => null,
			};
			if ( null !== $valid ) {
				if ( ! $valid ) {
					throw new InvalidArgumentException( 'Invalid activity facts.' );
				}
				continue;
			}
			if ( ! in_array( $key, array( 'installed_version', 'candidate_version', 'offered_version', 'relationship', 'candidate_validation_code', 'assessment', 'revision', 'observation_kind', 'failure_stage', 'diagnostic_code', 'diagnostic_available', 'correlation_reference', 'webhook_local_code' ), true )
				|| ( null !== $value && ! ( 'diagnostic_available' === $key && is_bool( $value ) ) && ( ! is_string( $value ) || strlen( $value ) > 96 || preg_match( '/[^A-Za-z0-9_.+\/-]/', $value ) || CredentialShapedRef::matches( $value ) ) )
				// A provider diagnostic code must also pass the shared identifier screen.
				|| ( 'diagnostic_code' === $key && is_string( $value ) && FailureText::identifier( $value ) !== $value ) ) {
				throw new InvalidArgumentException( 'Invalid activity facts.' );
			}
		}
		if ( isset( $facts['expiry_state'] ) && ( ! array_key_exists( 'expires_at', $facts ) || ( 'known' === $facts['expiry_state'] ) !== is_string( $facts['expires_at'] ) ) ) {
			throw new InvalidArgumentException( 'Invalid expiry observation.' );
		}
		ksort( $facts );
		$encoded = wp_json_encode( $facts );
		if ( false === $encoded ) {
			throw new InvalidArgumentException( 'Invalid activity facts.' );
		}
		return $encoded;
	}

	/**
	 * Validate a comma-separated list of unique closed release rejection reason codes.
	 *
	 * @return list<string>|null
	 */
	private static function parse_release_rejections( string $encoded ): ?array {
		if ( '' === $encoded || strlen( $encoded ) > 1024 ) {
			return null;
		}
		$parts = explode( ',', $encoded );
		if ( count( $parts ) > ReleaseTrackingPreflight::MAX_REJECTION_REASONS ) {
			return null;
		}
		$allowed = ReleaseTrackingPreflight::reason_codes();
		$seen    = array();
		$reasons = array();
		foreach ( $parts as $part ) {
			if ( '' === $part || isset( $seen[ $part ] ) || ! in_array( $part, $allowed, true ) ) {
				return null;
			}
			$seen[ $part ] = true;
			$reasons[]     = $part;
		}

		return $reasons;
	}

	/** @param Capture $capture */
	private function context_key( array $capture ): string {
		return hash( 'sha256', $capture['subject_type'] . "\0" . $capture['subject_identity'] . "\0" . ( $capture['adoption_token'] ?? '' ) . "\0" . $capture['context'] );
	}

	private function connection(): ?\wpdb {
		return $this->database instanceof \wpdb ? $this->database : null;
	}

	private function schema_connection(): ?\wpdb {
		return $this->connection();
	}

	private function query( ?string $query ): mixed {
		return null === $query ? false : ( $this->connection()?->query( $query ) ?? false );
	}

	private function prepare( string $query, mixed ...$arguments ): ?string {
		// @phpstan-ignore argument.type (ActivityStore builds SQL templates solely from closed internal clauses, validated table names, and literal placeholders.)
		$result = $this->connection()?->prepare( $query, ...$arguments );
		if ( ! is_string( $result ) ) {
			return null;
		}
		return $result;
	}

	/** @return list<Record>|null */
	private function rows( ?string $query ): ?array {
		if ( null === $query ) {
			return null;
		}
		if ( $this->database instanceof \wpdb ) {
			$this->database->last_error = '';
		}
		$rows = $this->connection()?->get_results( $query );
		if ( ! is_array( $rows ) || ( $this->database instanceof \wpdb && '' !== $this->database->last_error ) ) {
			return null;
		}
		$result = array();
		foreach ( $rows as $row ) {
			if ( is_object( $row ) ) {
				$row = get_object_vars( $row );
			}
			if ( ! is_array( $row ) ) {
				return null;
			}
			$record = array();
			foreach ( $row as $key => $value ) {
				if ( ! is_string( $key ) || ( ! is_string( $value ) && ! is_int( $value ) && null !== $value ) ) {
					return null;
				}
				$record[ $key ] = $value;
			}
			$result[] = $record;
		}
		return $result;
	}
}
