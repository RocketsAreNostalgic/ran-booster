<?php

declare(strict_types=1);

namespace RAN\Troubleshooting;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\Secrets\PosixLockedFile;
use RAN\Secrets\SecretsFile;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageModel;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Webhook\WebhookStateStore;
use Throwable;

/**
 * Runs local, same-request troubleshooting checks.
 */
class LocalTroubleshootingService {

	private const MINIMUM_PHP_VERSION       = '8.3';
	private const MINIMUM_WORDPRESS_VERSION = '7.0';
	private const MARKER_CONTENT            = "RAN Booster troubleshooting marker.\n";
	/** Plain-ASCII `[summary, remediation]` pairs safe for `FailureText::display()` covering reachable `WebhookRejected` intake codes. */
	private const REJECTION_DIAGNOSTICS        = array(
		'signature_missing'               => array( 'missing webhook signature header', 'Confirm a webhook secret is configured at the Git provider and check whether a proxy, CDN, or firewall is stripping the signature header.' ),
		'signature_malformed'             => array( 'malformed webhook signature header', 'Confirm the Git provider webhook uses the expected signature format and that no proxy alters or duplicates the signature header.' ),
		'signature_mismatch'              => array( 'webhook signature did not match any saved signing secret', 'Verify that the webhook secret configured at the Git provider matches a saved Booster signing secret for this provider.' ),
		'scope_mismatch'                  => array( 'matching signing secret is not scoped to the target repository', 'Assign a repository-scoped or matching owner-scoped signing secret for the managed repository on the provider tab.' ),
		'profiles_missing'                => array( 'no webhook signing secrets saved for this provider', 'Add a webhook signing secret on the provider tab and configure the matching secret on the Git provider webhook.' ),
		'profile_invalid'                 => array( 'saved webhook signing secret profile is invalid', 'Review and re-save the webhook signing secret on the provider tab.' ),
		'profiles_over_limit'             => array( 'saved webhook signing secrets exceed the provider limit', 'Remove unused webhook signing secrets on the provider tab until the count is within the allowed limit.' ),
		'secret_invalid'                  => array( 'saved webhook signing secret is invalid for the verification scheme', 'Replace the webhook signing secret with a valid secret meeting the provider verification requirements.' ),
		'secret_store_unavailable'        => array( 'credentials sidecar was unavailable during webhook verification', 'Review Secure credential storage in Booster Settings to restore readable sidecar access.' ),
		'timestamp_expired'               => array( 'webhook delivery timestamp fell outside the allowed window', 'Verify server clock synchronization and retry delivery from the Git provider.' ),
		'delivery_replayed'               => array( 'duplicate webhook delivery ID was rejected by replay protection', 'Trigger a fresh webhook delivery rather than replaying an already-processed delivery ID.' ),
		'verification_scheme_unsupported' => array( 'provider webhook verification scheme is unsupported', 'Update the Git provider integration plugin to a version compatible with this Booster release.' ),
		'request_too_large'               => array( 'incoming webhook payload exceeded the size limit', 'Reduce webhook payload size or inspect the delivery payload in the Git provider webhook history.' ),
		'payload_invalid'                 => array( 'incoming webhook payload could not be parsed', 'Confirm the Git provider webhook content type is set to JSON and inspect recent deliveries.' ),
		'event_fanout_exceeded'           => array( 'incoming webhook exceeded the maximum events per delivery', 'Avoid oversized multi-event webhook payloads and inspect recent deliveries in the Git provider.' ),
	);
	private const DEFAULT_REJECTION_DIAGNOSTIC = array( 'incoming webhook delivery was rejected', 'Review the provider Push-to-Deploy card and enable temporary logging in Troubleshooting if needed.' );

	private ?WebhookStateStore $webhook_state = null;

	public function __construct(
		private readonly SecretsFile $secrets,
		private readonly ?DeploymentAttemptRepository $deployment_attempts = null,
		private readonly ?WordPressWorkerWakeup $worker_wakeup = null,
		private readonly ?Database $database = null,
		?WebhookStateStore $webhook_state = null
	) {
		$this->webhook_state = $webhook_state;
	}

	/**
	 * @return array{results: list<ProviderDiagnosticResult>, partial: bool}
	 */
	public function diagnose(): array {
		$runtime = $this->runtime_result();
		if ( $this->is_multisite() ) {
			return array(
				'results' => array( $runtime ),
				'partial' => true,
			);
		}
		if ( null !== $this->database && ! $this->database->is_supported() ) {
			return array(
				'results' => array(
					$runtime,
					new ProviderDiagnosticResult(
						ProviderDiagnosticResult::FAILED,
						'local.database.unsupported',
						'The database does not meet Booster storage requirements.',
						DatabaseCompatibilityFailure::REQUIREMENT
					),
				),
				'partial' => true,
			);
		}
		if ( null !== $this->database && ! $this->database->is_ready() ) {
			return array(
				'results' => array(
					$runtime,
					new ProviderDiagnosticResult(
						ProviderDiagnosticResult::FAILED,
						'local.database.schema_unavailable',
						'Booster database storage is not ready.',
						DatabaseLifecycleFailure::REQUIREMENT
					),
				),
				'partial' => true,
			);
		}

		$snapshot  = $this->deployment_snapshot();
		$retention = $this->retention_configuration();

		return array(
			'results' => array(
				$runtime,
				$this->filesystem_result(),
				$this->destination_result(),
				$this->deployment_attempts_result( $snapshot, $retention ),
				$this->deployment_worker_result( $snapshot ),
			),
			'partial' => false,
		);
	}

	/**
	 * Read-only database status and ordered remediation steps for Troubleshooting → Installation.
	 *
	 * Never runs schema upgrades, reads WordPress options directly, or mutates storage.
	 *
	 * @return array{state:'ready'|'unsupported'|'schema_unavailable',schema_version:string,expected_schema_version:string,message:string,steps:list<string>}|null
	 */
	public function database_installation_status( ?string $recorded_schema_version = null ): ?array {
		if ( null === $this->database ) {
			return null;
		}

		$expected_schema = Database::$booster_db_version;
		$schema_version  = null !== $recorded_schema_version && '' !== trim( $recorded_schema_version )
			? trim( $recorded_schema_version )
			: __( 'Unavailable', 'ran-booster' );

		try {
			$supported = $this->database->is_supported();
		} catch ( Throwable ) {
			$supported = false;
		}
		if ( ! $supported ) {
			return array(
				'state'                   => 'unsupported',
				'schema_version'          => $schema_version,
				'expected_schema_version' => $expected_schema,
				'message'                 => __( 'Database operations are paused because this database does not meet Booster’s storage requirements. Existing data was left unchanged.', 'ran-booster' ),
				'steps'                   => array(
					__( 'Move or restore this site to MySQL 8.0 or newer or MariaDB 10.11 or newer with InnoDB available.', 'ran-booster' ),
					__( 'Confirm no SQLite, PostgreSQL or unverified database-translation drop-in is active.', 'ran-booster' ),
					__( 'Open Diagnostics in Troubleshooting and run a check to confirm Database storage passes.', 'ran-booster' ),
				),
			);
		}

		try {
			$ready = $this->database->is_ready();
		} catch ( Throwable ) {
			$ready = false;
		}
		if ( ! $ready ) {
			return array(
				'state'                   => 'schema_unavailable',
				'schema_version'          => $schema_version,
				'expected_schema_version' => $expected_schema,
				'message'                 => __( 'Database operations are paused because Booster’s tables or schema version are not ready. Existing data was left unchanged.', 'ran-booster' ),
				'steps'                   => array(
					__( 'Confirm the WordPress database user can create and read Booster’s tables and that InnoDB is enabled.', 'ran-booster' ),
					__( 'Deactivate and reactivate Booster (or reload after repairing database access) so Booster can verify its tables.', 'ran-booster' ),
					__( 'Open Diagnostics in Troubleshooting and run a check to confirm Database storage passes.', 'ran-booster' ),
				),
			);
		}

		return array(
			'state'                   => 'ready',
			'schema_version'          => $schema_version,
			'expected_schema_version' => $expected_schema,
			'message'                 => __( 'Booster database storage is ready.', 'ran-booster' ),
			'steps'                   => array(),
		);
	}

	/**
	 * Read-only managed package inventory check for Troubleshooting → Installation.
	 *
	 * Uses bounded read-only snapshots and pure value-object validation without schema preparation or writes.
	 *
	 * @return array{state:'ready'|'incomplete'|'unavailable',plugins:?int,themes:?int,message:string,steps:list<string>}|null
	 */
	public function package_inventory_status(): ?array {
		if ( null === $this->database ) {
			return null;
		}

		try {
			$database_ready = $this->database->is_supported() && $this->database->is_ready();
		} catch ( Throwable ) {
			$database_ready = false;
		}
		if ( ! $database_ready ) {
			return array(
				'state'   => 'unavailable',
				'plugins' => null,
				'themes'  => null,
				'message' => __( 'Managed Plugins & Themes status is unavailable while Booster database operations are paused.', 'ran-booster' ),
				'steps'   => array(
					__( 'Resolve the paused database condition above so Booster can read its package tables.', 'ran-booster' ),
					__( 'Open Diagnostics in Troubleshooting and run a check to confirm Database storage passes.', 'ran-booster' ),
					__( 'Open Managed plugins and Managed themes to confirm every managed package loads.', 'ran-booster' ),
				),
			);
		}

		$empty     = array(
			'available' => false,
			'records'   => array(),
			'truncated' => false,
		);
		$snapshots = array(
			'plugins' => $empty,
			'themes'  => $empty,
		);
		if ( isset( $GLOBALS['wpdb'] )
			&& is_object( $GLOBALS['wpdb'] )
			&& method_exists( $GLOBALS['wpdb'], 'prepare' )
			&& method_exists( $GLOBALS['wpdb'], 'get_results' )
			&& function_exists( 'ran_booster_table_name' )
		) {
			foreach ( array(
				'plugins' => new PluginRepository( $this->database ),
				'themes'  => new ThemeRepository( $this->database ),
			) as $key => $repository ) {
				try {
					$snapshots[ $key ] = $repository->support_snapshot( 100 );
				} catch ( Throwable ) {
					$snapshots[ $key ] = $empty;
				}
			}
		}

		$plugins = $snapshots['plugins'];
		$themes  = $snapshots['themes'];

		if ( ! $plugins['available'] || ! $themes['available'] ) {
			return array(
				'state'   => 'unavailable',
				'plugins' => $plugins['available'] && ! $plugins['truncated'] ? count( $plugins['records'] ) : null,
				'themes'  => $themes['available'] && ! $themes['truncated'] ? count( $themes['records'] ) : null,
				'message' => __( 'Booster could not read all managed plugin and theme records from its database table.', 'ran-booster' ),
				'steps'   => array(
					__( 'Open Managed plugins and Managed themes to identify which package list reports unreadable records.', 'ran-booster' ),
					__( 'Open Diagnostics in Troubleshooting and run a check to verify Database storage and Deployment history.', 'ran-booster' ),
					__( 'Verify Booster’s package table permissions and schema, then reload Troubleshooting.', 'ran-booster' ),
				),
			);
		}

		$invalid_count = 0;
		foreach ( array_merge( $plugins['records'], $themes['records'] ) as $record ) {
			if ( ! $this->is_valid_inventory_record( $record ) ) {
				++$invalid_count;
			}
		}

		if ( $invalid_count > 0 ) {
			return array(
				'state'   => 'incomplete',
				'plugins' => $plugins['truncated'] ? null : count( $plugins['records'] ),
				'themes'  => $themes['truncated'] ? null : count( $themes['records'] ),
				'message' => sprintf(
					/* translators: %d: number of saved managed package rows with invalid settings. */
					_n(
						'Managed Plugins & Themes check is incomplete: %d saved package record has invalid settings.',
						'Managed Plugins & Themes check is incomplete: %d saved package records have invalid settings.',
						$invalid_count,
						'ran-booster'
					),
					$invalid_count
				),
				'steps'   => array(
					__( 'Open Managed plugins and Managed themes to see which package list fails to load or reports invalid saved settings.', 'ran-booster' ),
					__( 'Repair or remove the invalid package record in Booster’s package table, or re-adopt the package after verifying its provider and repository.', 'ran-booster' ),
					__( 'Reload Troubleshooting to confirm Managed Plugins & Themes reports Available.', 'ran-booster' ),
				),
			);
		}

		if ( $plugins['truncated'] || $themes['truncated'] ) {
			return array(
				'state'   => 'incomplete',
				'plugins' => $plugins['truncated'] ? null : count( $plugins['records'] ),
				'themes'  => $themes['truncated'] ? null : count( $themes['records'] ),
				'message' => __( 'Managed Plugins & Themes check is incomplete in this read-only check because more than 100 package records exist in a table.', 'ran-booster' ),
				'steps'   => array(
					__( 'Open Managed plugins and Managed themes to inspect the full package lists.', 'ran-booster' ),
					__( 'Open Diagnostics in Troubleshooting and run a check to confirm Database storage passes.', 'ran-booster' ),
					__( 'Check Overview to confirm every managed plugin and theme hydrates cleanly.', 'ran-booster' ),
				),
			);
		}

		$plugin_count = count( $plugins['records'] );
		$theme_count  = count( $themes['records'] );

		return array(
			'state'   => 'ready',
			'plugins' => $plugin_count,
			'themes'  => $theme_count,
			'message' => sprintf(
				/* translators: 1: recorded managed plugin count label, 2: recorded managed theme count label. */
				__( 'Package records are readable (%1$s, %2$s).', 'ran-booster' ),
				sprintf(
					/* translators: %d: number of recorded managed plugins. */
					_n( '%d managed plugin', '%d managed plugins', $plugin_count, 'ran-booster' ),
					$plugin_count
				),
				sprintf(
					/* translators: %d: number of recorded managed themes. */
					_n( '%d managed theme', '%d managed themes', $theme_count, 'ran-booster' ),
					$theme_count
				)
			),
			'steps'   => array(),
		);
	}

	/**
	 * Validate one read-only snapshot row with the same value objects used during hydration.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private function is_valid_inventory_record( array $record ): bool {
		try {
			new PackageModel(
				array(
					'package'           => $record['package'] ?? null,
					'repository'        => $record['repository'] ?? null,
					'deployment_policy' => $record['deployment_policy'] ?? null,
					'source'            => $record['source'] ?? null,
					'private'           => $record['private'] ?? null,
				)
			);
			ProviderCode::parse( is_string( $record['provider'] ?? null ) ? $record['provider'] : '' );
			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * A report-local observation deliberately omits durable journal and worker
	 * inspection: those paths may prepare the schema. It keeps the runtime and
	 * bounded filesystem/destination checks used by ordinary diagnostics.
	 *
	 * @return array{results: list<ProviderDiagnosticResult>, partial: bool}
	 */
	public function diagnose_for_support_report(): array {
		$runtime = $this->runtime_result();
		if ( $this->is_multisite() ) {
			return array(
				'results' => array( $runtime ),
				'partial' => true,
			);
		}
		if ( null !== $this->database && ! $this->database->is_supported() ) {
			return array(
				'results' => array( $runtime, new ProviderDiagnosticResult( ProviderDiagnosticResult::FAILED, 'local.database.unsupported', 'The database does not meet Booster storage requirements.', DatabaseCompatibilityFailure::REQUIREMENT ) ),
				'partial' => true,
			);
		}
		if ( null !== $this->database && ! $this->database->is_ready() ) {
			return array(
				'results' => array( $runtime, new ProviderDiagnosticResult( ProviderDiagnosticResult::FAILED, 'local.database.schema_unavailable', 'Booster database storage is not ready.', DatabaseLifecycleFailure::REQUIREMENT ) ),
				'partial' => true,
			);
		}
		return array(
			'results' => array( $runtime, $this->filesystem_result(), $this->destination_result() ),
			'partial' => false,
		);
	}

	private function runtime_result(): ProviderDiagnosticResult {
		if ( $this->is_multisite() ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'local.runtime.multisite_unsupported',
				'Booster beta supports single-site WordPress installations only.',
				'Use Booster on a single-site installation before running provider diagnostics.'
			);
		}

		if ( version_compare( $this->php_version(), self::MINIMUM_PHP_VERSION, '<' )
			|| version_compare( $this->wordpress_version(), self::MINIMUM_WORDPRESS_VERSION, '<' )
		) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'local.runtime.unsupported',
				'This site does not meet the supported WordPress and PHP runtime requirements.',
				'Upgrade to WordPress 7.0 or newer and PHP 8.3 or newer, then run diagnostics again.'
			);
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::PASSED,
			'local.runtime.ready',
			'The WordPress and PHP runtime is supported for this single-site installation.',
			'No action is required.'
		);
	}

	private function filesystem_result(): ProviderDiagnosticResult {
		try {
			if ( ! $this->filesystem_modification_allowed() ) {
				return new ProviderDiagnosticResult(
					ProviderDiagnosticResult::FAILED,
					'local.filesystem.modifications_disabled',
					'WordPress file modifications are disabled for this site.',
					'Allow file modifications for Booster deployments, then run diagnostics again.'
				);
			}

			if ( 'direct' !== $this->filesystem_method() ) {
				return new ProviderDiagnosticResult(
					ProviderDiagnosticResult::FAILED,
					'local.filesystem.direct_unavailable',
					'WordPress cannot use the direct filesystem method required for unattended deployments.',
					'Configure direct WordPress filesystem access, then run diagnostics again.'
				);
			}

			$secrets_path = $this->secrets->path();
			if ( ! is_string( $secrets_path )
				|| '' === trim( $secrets_path )
				|| is_link( $secrets_path )
				|| ( false !== $this->path_stat( $secrets_path ) && ! is_file( $secrets_path ) )
			) {
				return $this->filesystem_failure();
			}

			$directories = array_unique(
				array(
					$this->temporary_directory(),
					dirname( $secrets_path ),
				)
			);

			foreach ( $directories as $directory ) {
				if ( ! $this->probe_directory( $directory ) ) {
					return $this->filesystem_failure();
				}
			}

			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::PASSED,
				'local.filesystem.ready',
				'WordPress temporary storage and the credential-file location support secure local writes.',
				'No action is required.'
			);
		} catch ( Throwable ) {
			return $this->filesystem_failure();
		}
	}

	private function destination_result(): ProviderDiagnosticResult {
		try {
			$directories = array_unique(
				array(
					$this->plugin_directory(),
					$this->theme_directory(),
				)
			);

			foreach ( $directories as $directory ) {
				if ( ! $this->probe_directory( $directory ) ) {
					return $this->destination_failure();
				}
			}

			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::PASSED,
				'local.destinations.ready',
				'The configured plugin and theme destinations support secure local writes.',
				'No action is required.'
			);
		} catch ( Throwable ) {
			return $this->destination_failure();
		}
	}

	/**
	 * Report the identity-free operational state of the durable journal.
	 *
	 * @param array{queued: int, running: int, needs_attention: int}|null $snapshot
	 * @param array{valid: bool, maximum_rows: int, source: 'configured'|'default'}|null $retention
	 */
	private function deployment_attempts_result( ?array $snapshot, ?array $retention ): ProviderDiagnosticResult {
		if ( null === $snapshot ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'local.deployment_attempts.unavailable',
				'Booster could not read the durable deployment journal safely.',
				'Check the Booster database schema and database connection, then run diagnostics again.'
			);
		}
		if ( null === $retention ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::FAILED,
				'local.deployment_attempts.retention_unavailable',
				'Booster could not validate the shared history retention settings.',
				'Check RAN_BOOSTER_HISTORY_ROWS and RAN_BOOSTER_HISTORY_DAYS in wp-config.php, then run diagnostics again.'
			);
		}
		if ( ! $retention['valid'] ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'local.deployment_attempts.retention_configuration_invalid',
				'A history retention setting is invalid, so Booster is using the default for that setting.',
				'Set RAN_BOOSTER_HISTORY_ROWS to an integer from 200 through 100000 and RAN_BOOSTER_HISTORY_DAYS from 1 through 365, then run diagnostics again.'
			);
		}

		$unresolved = $snapshot['needs_attention'];
		if ( $unresolved > 0 ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'local.deployment_attempts.attention_required',
				sprintf( '%d deployment attempt%s require operator attention.', $unresolved, 1 === $unresolved ? '' : 's' ),
				'Review Deployment activity and reconcile only after confirming the worker has stopped.'
			);
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::PASSED,
			'local.deployment_attempts.ready',
			'The durable deployment journal is available and no attempts require operator attention.',
			'No action is required.'
		);
	}

	/**
	 * Report the read-only state of the sequential worker wake-up.
	 *
	 * @param array{queued: int, running: int, needs_attention: int}|null $snapshot
	 */
	private function deployment_worker_result( ?array $snapshot ): ProviderDiagnosticResult {
		if ( null === $snapshot ) {
			return $this->worker_unavailable();
		}
		$queued  = $snapshot['queued'];
		$running = $snapshot['running'];
		$wakeup  = $this->worker_inspection();
		if ( null === $wakeup ) {
			return $this->worker_unavailable();
		}
		if ( 'unavailable' === $wakeup['status'] ) {
			return $this->worker_unavailable();
		}
		if ( $queued > 0 && 0 === $running && 'scheduled' !== $wakeup['status'] ) {
			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'local.deployment_worker.wakeup_missing',
				sprintf( '%d deployment attempt%s are queued without a verified WordPress wake-up.', $queued, 1 === $queued ? '' : 's' ),
				'Verify WordPress cron in Site Health, then refresh Deployment activity before resubmitting work.'
			);
		}

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::PASSED,
			'local.deployment_worker.ready',
			sprintf( 'The sequential worker state is available (%d queued, %d running).', $queued, $running ),
			'No action is required.'
		);
	}

	/**
	 * Report any active (not superseded by a newer verified delivery) retained
	 * webhook intake rejection, optionally scoped to one provider code.
	 */
	public function webhook_intake_rejection_result( ?string $provider_code = null ): ?ProviderDiagnosticResult {
		$rejections = $this->webhook_rejections();
		if ( null !== $provider_code ) {
			$rejections = isset( $rejections[ $provider_code ] )
				? array( $provider_code => $rejections[ $provider_code ] )
				: array();
		}
		if ( array() === $rejections ) {
			return null;
		}

		$records    = $this->webhook_records();
		$rejections = array_filter(
			$rejections,
			static fn ( array $record, string $provider ): bool => ! WebhookStateStore::rejection_superseded( $records, $provider, $record['rejected_at'] ),
			ARRAY_FILTER_USE_BOTH
		);
		if ( array() === $rejections ) {
			return null;
		}

		$providers = array_keys( $rejections );
		usort(
			$providers,
			static function ( string $left, string $right ) use ( $rejections ): int {
				$time_order = WebhookStateStore::compare_timestamps( $rejections[ $right ]['rejected_at'], $rejections[ $left ]['rejected_at'] );

				return 0 !== $time_order ? $time_order : strcmp( $left, $right );
			}
		);

		if ( 1 === count( $providers ) ) {
			$provider                      = $providers[0];
			$record                        = $rejections[ $provider ];
			list( $summary, $remediation ) = self::REJECTION_DIAGNOSTICS[ $record['reason'] ] ?? self::DEFAULT_REJECTION_DIAGNOSTIC;
			$timestamp                     = WebhookStateStore::utc_seconds( $record['rejected_at'] );

			return new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'local.webhook_intake.rejected',
				sprintf( 'Last rejected webhook intake for %s: %s (%s) at %s.', $provider, $record['reason'], $summary, $timestamp ),
				$remediation
			);
		}

		$parts = array();
		foreach ( array_slice( $providers, 0, 3 ) as $provider ) {
			$record          = $rejections[ $provider ];
			list( $summary ) = self::REJECTION_DIAGNOSTICS[ $record['reason'] ] ?? self::DEFAULT_REJECTION_DIAGNOSTIC;
			$part            = sprintf( '%s %s at %s (%s)', $provider, $record['reason'], WebhookStateStore::utc_seconds( $record['rejected_at'] ), $summary );
			if ( array() !== $parts && strlen( implode( '; ', array_merge( $parts, array( $part ) ) ) ) > 420 ) {
				break;
			}
			$parts[] = $part;
		}

		$omitted = count( $providers ) - count( $parts );
		$message = 'Last rejected webhook intake: ' . implode( '; ', $parts )
			. ( $omitted > 0 ? sprintf( '; and %d more provider%s.', $omitted, 1 === $omitted ? '' : 's' ) : '.' );

		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::WARNING,
			'local.webhook_intake.rejected',
			$message,
			'Review each provider Push-to-Deploy card to verify webhook signature headers, signing secrets, and repository scope.'
		);
	}

	/**
	 * Read-only seam for retained per-provider webhook intake rejections.
	 *
	 * @return array<string, array{schema_version:6, reason:string, rejected_at:string}>
	 */
	protected function webhook_rejections(): array {
		if ( null === $this->webhook_state ) {
			return array();
		}
		try {
			return $this->webhook_state->all_rejections();
		} catch ( Throwable ) {
			return array();
		}
	}

	/**
	 * Read-only seam for retained per-repository passive webhook verification records.
	 *
	 * @return array<string, array{schema_version:6, last_verified_at:?string, last_verified_secret_id:?string, created_secret_id:?string, created_secret_revision:?int}>
	 */
	protected function webhook_records(): array {
		if ( null === $this->webhook_state ) {
			return array();
		}
		try {
			return $this->webhook_state->all();
		} catch ( Throwable ) {
			return array();
		}
	}

	/** @return array{queued: int, running: int, needs_attention: int}|null */
	protected function deployment_snapshot(): ?array {

		if ( null === $this->deployment_attempts ) {
			return null;
		}
		try {

			return $this->deployment_attempts->operational_snapshot();
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @return array{valid: bool, maximum_rows: int, source: 'configured'|'default'}|null */
	protected function retention_configuration(): ?array {

		if ( null === $this->deployment_attempts ) {
			return null;
		}
		try {

			return $this->deployment_attempts->retention_configuration_status();
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @return array{status: 'scheduled'|'missing'|'unavailable', scheduled_at: int|null}|null */
	protected function worker_inspection(): ?array {

		if ( null === $this->worker_wakeup ) {
			return null;
		}
		try {

			return $this->worker_wakeup->inspect();
		} catch ( Throwable ) {
			return null;
		}
	}

	private function worker_unavailable(): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::FAILED,
			'local.deployment_worker.unavailable',
			'Booster could not inspect the sequential deployment worker safely.',
			'Check the Booster deployment schema and WordPress cron support, then run diagnostics again.'
		);
	}

	private function filesystem_failure(): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::FAILED,
			'local.filesystem.unavailable',
			'WordPress temporary storage or the credential-file location did not complete a secure write test.',
			'Check directory ownership, write permissions and symbolic links, then run diagnostics again.'
		);
	}

	private function destination_failure(): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			ProviderDiagnosticResult::FAILED,
			'local.destinations.unavailable',
			'The configured plugin or theme destination did not complete a secure write test.',
			'Check both deployment destination directories and their write permissions, then run diagnostics again.'
		);
	}

	private function probe_directory( string $directory ): bool {
		$directory = $this->canonical_directory( $directory );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The private local storage boundary checks actual PHP-process writability alongside canonical path and inode checks.
		if ( null === $directory || ! is_writable( $directory ) ) {
			return false;
		}

		$directory_stat = $this->path_stat( $directory );
		if ( ! is_array( $directory_stat ) || 0040000 !== ( $directory_stat['mode'] & 0170000 ) ) {
			return false;
		}

		$handle       = null;
		$handle_stat  = null;
		$successful   = false;
		$cleanup_okay = true;

		try {
			$suffix = $this->random_suffix();
			if ( 1 !== preg_match( '/\A[a-f0-9]{32,64}\z/', $suffix ) ) {
				return false;
			}

			$source      = rtrim( $directory, '/\\' ) . DIRECTORY_SEPARATOR . '.ran-booster-diagnostic-' . $suffix . '.pending';
			$destination = rtrim( $directory, '/\\' ) . DIRECTORY_SEPARATOR . '.ran-booster-diagnostic-' . $suffix . '.verified';

			if ( false !== $this->path_stat( $source ) || false !== $this->path_stat( $destination ) ) {
				return false;
			}

			$handle = $this->open_exclusive( $source );
			if ( false === $handle ) {
				return false;
			}

			$handle_stat = fstat( $handle );
			if ( ! is_array( $handle_stat )
				|| 0100000 !== ( $handle_stat['mode'] & 0170000 )
				|| 0600 !== ( $handle_stat['mode'] & 0777 )
				|| 1 !== $handle_stat['nlink']
				|| ! $this->same_directory( $directory, $directory_stat )
				|| ! $this->handle_matches_path( $handle_stat, $source )
			) {
				return false;
			}

			$written = $this->write_marker( $handle, self::MARKER_CONTENT );
			if ( strlen( self::MARKER_CONTENT ) !== $written
				|| ! $this->flush_marker( $handle )
				|| false !== $this->path_stat( $destination )
				|| ! $this->promote_marker( $source, $destination )
				|| ! $this->same_directory( $directory, $directory_stat )
				|| ! $this->handle_matches_promoted_paths( $handle, $source, $destination )
			) {
				return false;
			}

			$successful = true;
		} catch ( Throwable ) {
			$successful = false;
		} finally {
			if ( is_resource( $handle ) && is_array( $handle_stat ) ) {
				$cleanup_okay = $this->cleanup_marker( $source ?? '', $handle_stat );
				$cleanup_okay = $this->cleanup_marker( $destination ?? '', $handle_stat ) && $cleanup_okay;
			}

			if ( is_resource( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusively created probe handle after its path/inode cleanup checks.
				fclose( $handle );
			}
		}

		return $successful && $cleanup_okay;
	}

	private function canonical_directory( string $directory ): ?string {
		if ( '' === trim( $directory ) || str_contains( $directory, "\0" ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probe failures are returned as safe typed results.
		$canonical = @realpath( $directory );
		if ( false === $canonical
			|| ! is_dir( $canonical )
			|| PosixLockedFile::has_symlink_component( $canonical, $this->path_stat( ... ) )
		) {
			return null;
		}

		return $canonical;
	}

	/** @param resource $handle */
	private function handle_matches_promoted_paths( mixed $handle, string $source, string $destination ): bool {
		$source_stat      = $this->path_stat( $source );
		$destination_stat = $this->path_stat( $destination );
		$handle_stat      = fstat( $handle );

		return is_array( $source_stat )
			&& is_array( $destination_stat )
			&& is_array( $handle_stat )
			&& 0100000 === ( $handle_stat['mode'] & 0170000 )
			&& 0600 === ( $handle_stat['mode'] & 0777 )
			&& 2 === $handle_stat['nlink']
			&& 2 === $source_stat['nlink']
			&& 2 === $destination_stat['nlink']
			&& PosixLockedFile::same_inode( $source_stat, $handle_stat )
			&& PosixLockedFile::same_inode( $destination_stat, $handle_stat );
	}

	/** @param array<string|int, int> $handle_stat */
	private function handle_matches_path( array $handle_stat, string $path ): bool {
		$path_stat = $this->path_stat( $path );

		return is_array( $path_stat )
			&& PosixLockedFile::is_regular_single_link( $path_stat )
			&& PosixLockedFile::same_inode( $path_stat, $handle_stat );
	}

	/** @param array<string|int, int> $handle_stat */
	private function cleanup_marker( string $path, array $handle_stat ): bool {
		if ( '' === $path ) {
			return true;
		}

		$path_stat = $this->path_stat( $path );
		if ( false === $path_stat ) {
			return true;
		}

		if ( ! PosixLockedFile::same_inode( $path_stat, $handle_stat ) ) {
			return false;
		}

		return $this->remove_marker( $path ) && false === $this->path_stat( $path );
	}

	/**
	 * Reobserve the directory because another process can replace it.
	 *
	 * @param array<string|int, int> $expected
	 * @phpstan-impure
	 */
	private function same_directory( string $path, array $expected ): bool {
		$current = $this->path_stat( $path );

		return is_array( $current )
			&& 0040000 === ( $current['mode'] & 0170000 )
			&& PosixLockedFile::same_inode( $current, $expected );
	}

	protected function is_multisite(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}

	protected function php_version(): string {
		return PHP_VERSION;
	}

	protected function wordpress_version(): string {
		global $wp_version;

		return is_string( $wp_version ) ? $wp_version : '';
	}

	protected function filesystem_modification_allowed(): bool {
		return wp_is_file_mod_allowed( 'ran_booster_diagnostics' );
	}

	protected function filesystem_method(): ?string {
		if ( ! function_exists( 'get_filesystem_method' )
			&& defined( 'ABSPATH' )
			&& is_string( constant( 'ABSPATH' ) )
			&& is_file( ABSPATH . 'wp-admin/includes/file.php' )
		) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return function_exists( 'get_filesystem_method' ) ? get_filesystem_method() : null;
	}

	protected function temporary_directory(): string {
		return function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
	}

	protected function plugin_directory(): string {
		return defined( 'WP_PLUGIN_DIR' ) && is_string( constant( 'WP_PLUGIN_DIR' ) ) ? WP_PLUGIN_DIR : '';
	}

	protected function theme_directory(): string {
		return function_exists( 'get_theme_root' ) ? get_theme_root() : '';
	}

	protected function random_suffix(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/** @return resource|false */
	protected function open_exclusive( string $path ): mixed {
		$previous_mask = umask( $this->creation_mask() );
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Probe failures are returned as safe typed results. Exclusive native creation must fail on an existing path and return the handle used for inode checks.
			return @fopen( $path, 'x+b' );
		} finally {
			umask( $previous_mask );
		}
	}

	protected function creation_mask(): int {
		return 0177;
	}

	/** @param resource $handle */
	protected function write_marker( mixed $handle, string $contents ): int|false {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Probe failures are returned as safe typed results. Write through the exclusive marker handle so short writes fail before no-clobber hard-link promotion.
		return @fwrite( $handle, $contents );
	}

	/** @param resource $handle */
	protected function flush_marker( mixed $handle ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probe failures are returned as safe typed results.
		return @fflush( $handle );
	}

	protected function promote_marker( string $source, string $destination ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probe failures are returned as safe typed results.
		return @link( $source, $destination );
	}

	protected function remove_marker( string $path ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Probe failures are returned as safe typed results. Remove the exact marker after the caller verifies the current native path/handle identity.
		return @unlink( $path );
	}

	/**
	 * Read current filesystem state without reusing an earlier observation.
	 *
	 * @return array<string|int, int>|false
	 * @phpstan-impure
	 */
	protected function path_stat( string $path ): array|false {
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probe failures are returned as safe typed results.
		return @lstat( $path );
	}
}
