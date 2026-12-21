<?php
/**
 * Local same-request troubleshooting checks, WP-Cron inspection, and bounded loopback diagnostics.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Troubleshooting;

use DateTimeImmutable;
use DateTimeZone;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\Secrets\PosixLockedFile;
use RAN\Secrets\SecretsFile;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageModel;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\FailureText;
use RAN\Webhook\WebhookStateStore;
use SensitiveParameter;
use Throwable;

/**
 * Runs local, same-request troubleshooting checks.
 */
class LocalTroubleshootingService {

	private const MINIMUM_PHP_VERSION           = '8.3';
	private const MINIMUM_WORDPRESS_VERSION     = '7.0';
	private const MARKER_CONTENT                = "RAN Booster troubleshooting marker.\n";
	private const OVERDUE_EVENT_SECONDS         = 300;
	private const DISABLED_CRON_OVERDUE_SECONDS = 900;
	private const STUCK_CRON_LOCK_SECONDS       = 300;
	private const RECENT_WORKER_TICK_SECONDS    = 900;
	private const LOOPBACK_TIMEOUT_SECONDS      = 3;
	private const AUTO_UPDATE_CRON_HOOKS        = array( 'wp_maybe_auto_update', 'wp_version_check' );
	private const LOOPBACK_PROBE_TOKEN          = 'ran_booster_probe';

	/**
	 * English fallback `[summary, remediation]` pairs safe for `FailureText::display()` covering reachable `WebhookRejected` intake codes.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private const REJECTION_DIAGNOSTICS = array(
		'signature_missing'               => array(
			'missing webhook signature header',
			'Confirm a webhook secret is configured at the Git provider and check whether a proxy, CDN, or firewall is stripping the signature header.',
		),
		'signature_malformed'             => array(
			'malformed webhook signature header',
			'Confirm the Git provider webhook uses the expected signature format and that no proxy alters or duplicates the signature header.',
		),
		'signature_mismatch'              => array(
			'webhook signature did not match any saved signing secret',
			'Verify that the webhook secret configured at the Git provider matches a saved Booster signing secret for this provider.',
		),
		'scope_mismatch'                  => array(
			'matching signing secret is not scoped to the target repository',
			'Assign a repository-scoped or matching owner-scoped signing secret for the managed repository on the provider tab.',
		),
		'profiles_missing'                => array(
			'no webhook signing secrets saved for this provider',
			'Add a webhook signing secret on the provider tab and configure the matching secret on the Git provider webhook.',
		),
		'profile_invalid'                 => array(
			'saved webhook signing secret profile is invalid',
			'Review and re-save the webhook signing secret on the provider tab.',
		),
		'profiles_over_limit'             => array(
			'saved webhook signing secrets exceed the provider limit',
			'Remove unused webhook signing secrets on the provider tab until the count is within the allowed limit.',
		),
		'secret_invalid'                  => array(
			'saved webhook signing secret is invalid for the verification scheme',
			'Replace the webhook signing secret with a valid secret meeting the provider verification requirements.',
		),
		'secret_store_unavailable'        => array(
			'credentials sidecar was unavailable during webhook verification',
			'Review Secure credential storage in Booster Settings to restore readable sidecar access.',
		),
		'timestamp_expired'               => array(
			'webhook delivery timestamp fell outside the allowed window',
			'Verify server clock synchronization and retry delivery from the Git provider.',
		),
		'delivery_replayed'               => array(
			'duplicate webhook delivery ID was rejected by replay protection',
			'Trigger a fresh webhook delivery rather than replaying an already-processed delivery ID.',
		),
		'verification_scheme_unsupported' => array(
			'provider webhook verification scheme is unsupported',
			'Update the Git provider integration plugin to a version compatible with this Booster release.',
		),
		'request_too_large'               => array(
			'incoming webhook payload exceeded the 512 KiB size limit',
			'Very large pushes can exceed the 512 KiB webhook limit; use Reinstall on the affected package to pull the latest commit, and inspect the delivery in the Git provider webhook history.',
		),
		'payload_invalid'                 => array(
			'incoming webhook payload could not be parsed',
			'Confirm the Git provider webhook content type is set to JSON and inspect recent deliveries.',
		),
		'event_fanout_exceeded'           => array(
			'incoming webhook exceeded the maximum events per delivery',
			'Avoid oversized multi-event webhook payloads and inspect recent deliveries in the Git provider.',
		),
	);

	/** @var array{0: string, 1: string} */
	private const DEFAULT_REJECTION_DIAGNOSTIC = array(
		'incoming webhook delivery was rejected',
		'Review the provider Push-to-Deploy card and enable temporary logging in Troubleshooting if needed.',
	);

	/**
	 * Translated plain-text `[summary, remediation]` pair for reachable `WebhookRejected` intake codes.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function translated_rejection_diagnostic( string $reason ): array {
		return match ( $reason ) {
			'signature_missing'               => array(
				__( 'missing webhook signature header', 'ran-booster' ),
				__( 'Confirm a webhook secret is configured at the Git provider and check whether a proxy, CDN, or firewall is stripping the signature header.', 'ran-booster' ),
			),
			'signature_malformed'             => array(
				__( 'malformed webhook signature header', 'ran-booster' ),
				__( 'Confirm the Git provider webhook uses the expected signature format and that no proxy alters or duplicates the signature header.', 'ran-booster' ),
			),
			'signature_mismatch'              => array(
				__( 'webhook signature did not match any saved signing secret', 'ran-booster' ),
				__( 'Verify that the webhook secret configured at the Git provider matches a saved Booster signing secret for this provider.', 'ran-booster' ),
			),
			'scope_mismatch'                  => array(
				__( 'matching signing secret is not scoped to the target repository', 'ran-booster' ),
				__( 'Assign a repository-scoped or matching owner-scoped signing secret for the managed repository on the provider tab.', 'ran-booster' ),
			),
			'profiles_missing'                => array(
				__( 'no webhook signing secrets saved for this provider', 'ran-booster' ),
				__( 'Add a webhook signing secret on the provider tab and configure the matching secret on the Git provider webhook.', 'ran-booster' ),
			),
			'profile_invalid'                 => array(
				__( 'saved webhook signing secret profile is invalid', 'ran-booster' ),
				__( 'Review and re-save the webhook signing secret on the provider tab.', 'ran-booster' ),
			),
			'profiles_over_limit'             => array(
				__( 'saved webhook signing secrets exceed the provider limit', 'ran-booster' ),
				__( 'Remove unused webhook signing secrets on the provider tab until the count is within the allowed limit.', 'ran-booster' ),
			),
			'secret_invalid'                  => array(
				__( 'saved webhook signing secret is invalid for the verification scheme', 'ran-booster' ),
				__( 'Replace the webhook signing secret with a valid secret meeting the provider verification requirements.', 'ran-booster' ),
			),
			'secret_store_unavailable'        => array(
				__( 'credentials sidecar was unavailable during webhook verification', 'ran-booster' ),
				__( 'Review Secure credential storage in Booster Settings to restore readable sidecar access.', 'ran-booster' ),
			),
			'timestamp_expired'               => array(
				__( 'webhook delivery timestamp fell outside the allowed window', 'ran-booster' ),
				__( 'Verify server clock synchronization and retry delivery from the Git provider.', 'ran-booster' ),
			),
			'delivery_replayed'               => array(
				__( 'duplicate webhook delivery ID was rejected by replay protection', 'ran-booster' ),
				__( 'Trigger a fresh webhook delivery rather than replaying an already-processed delivery ID.', 'ran-booster' ),
			),
			'verification_scheme_unsupported' => array(
				__( 'provider webhook verification scheme is unsupported', 'ran-booster' ),
				__( 'Update the Git provider integration plugin to a version compatible with this Booster release.', 'ran-booster' ),
			),
			'request_too_large'               => array(
				__( 'incoming webhook payload exceeded the 512 KiB size limit', 'ran-booster' ),
				__( 'Very large pushes can exceed the 512 KiB webhook limit; use Reinstall on the affected package to pull the latest commit, and inspect the delivery in the Git provider webhook history.', 'ran-booster' ),
			),
			'payload_invalid'                 => array(
				__( 'incoming webhook payload could not be parsed', 'ran-booster' ),
				__( 'Confirm the Git provider webhook content type is set to JSON and inspect recent deliveries.', 'ran-booster' ),
			),
			'event_fanout_exceeded'           => array(
				__( 'incoming webhook exceeded the maximum events per delivery', 'ran-booster' ),
				__( 'Avoid oversized multi-event webhook payloads and inspect recent deliveries in the Git provider.', 'ran-booster' ),
			),
			default                           => array(
				__( 'incoming webhook delivery was rejected', 'ran-booster' ),
				__( 'Review the provider Push-to-Deploy card and enable temporary logging in Troubleshooting if needed.', 'ran-booster' ),
			),
		};
	}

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
					self::diagnostic_result(
						ProviderDiagnosticResult::FAILED,
						'local.database.unsupported',
						'The database does not meet Booster storage requirements.',
						static fn (): string => __( 'The database does not meet Booster storage requirements.', 'ran-booster' ),
						DatabaseCompatibilityFailure::REQUIREMENT,
						static fn (): string => DatabaseCompatibilityFailure::translated_requirement()
					),
				),
				'partial' => true,
			);
		}
		if ( null !== $this->database && ! $this->database->is_ready() ) {
			return array(
				'results' => array(
					$runtime,
					self::diagnostic_result(
						ProviderDiagnosticResult::FAILED,
						'local.database.schema_unavailable',
						'Booster database storage is not ready.',
						static fn (): string => __( 'Booster database storage is not ready.', 'ran-booster' ),
						DatabaseLifecycleFailure::REQUIREMENT,
						static fn (): string => DatabaseLifecycleFailure::translated_requirement()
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
					__( 'Repair or remove the invalid package record in Booster’s package table, or connect the package again after verifying its provider and repository.', 'ran-booster' ),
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
				'results' => array(
					$runtime,
					self::diagnostic_result(
						ProviderDiagnosticResult::FAILED,
						'local.database.unsupported',
						'The database does not meet Booster storage requirements.',
						static fn (): string => __( 'The database does not meet Booster storage requirements.', 'ran-booster' ),
						DatabaseCompatibilityFailure::REQUIREMENT,
						static fn (): string => DatabaseCompatibilityFailure::translated_requirement()
					),
				),
				'partial' => true,
			);
		}
		if ( null !== $this->database && ! $this->database->is_ready() ) {
			return array(
				'results' => array(
					$runtime,
					self::diagnostic_result(
						ProviderDiagnosticResult::FAILED,
						'local.database.schema_unavailable',
						'Booster database storage is not ready.',
						static fn (): string => __( 'Booster database storage is not ready.', 'ran-booster' ),
						DatabaseLifecycleFailure::REQUIREMENT,
						static fn (): string => DatabaseLifecycleFailure::translated_requirement()
					),
				),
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
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.runtime.multisite_unsupported',
				'Booster beta supports single-site WordPress installations only.',
				static fn (): string => __( 'Booster beta supports single-site WordPress installations only.', 'ran-booster' ),
				'Use Booster on a single-site installation before running provider diagnostics.',
				static fn (): string => __( 'Use Booster on a single-site installation before running provider diagnostics.', 'ran-booster' )
			);
		}

		if ( version_compare( $this->php_version(), self::MINIMUM_PHP_VERSION, '<' )
			|| version_compare( $this->wordpress_version(), self::MINIMUM_WORDPRESS_VERSION, '<' )
		) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.runtime.unsupported',
				'This site does not meet the supported WordPress and PHP runtime requirements.',
				static fn (): string => __( 'This site does not meet the supported WordPress and PHP runtime requirements.', 'ran-booster' ),
				'Upgrade to WordPress 7.0 or newer and PHP 8.3 or newer, then run diagnostics again.',
				static fn (): string => __( 'Upgrade to WordPress 7.0 or newer and PHP 8.3 or newer, then run diagnostics again.', 'ran-booster' )
			);
		}

		return self::diagnostic_result(
			ProviderDiagnosticResult::PASSED,
			'local.runtime.ready',
			'The WordPress and PHP runtime is supported for this single-site installation.',
			static fn (): string => __( 'The WordPress and PHP runtime is supported for this single-site installation.', 'ran-booster' ),
			'No action is required.',
			static fn (): string => __( 'No action is required.', 'ran-booster' )
		);
	}

	private function filesystem_result(): ProviderDiagnosticResult {
		try {
			if ( ! $this->filesystem_modification_allowed() ) {
				return $this->file_modifications_disabled_result();
			}

			$detected_method = $this->filesystem_method();
			if ( 'direct' !== $detected_method ) {
				return $this->direct_filesystem_unavailable_result( $detected_method );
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

			return self::diagnostic_result(
				ProviderDiagnosticResult::PASSED,
				'local.filesystem.ready',
				'WordPress temporary storage and the credential-file location support secure local writes.',
				static fn (): string => __( 'WordPress temporary storage and the credential-file location support secure local writes.', 'ran-booster' ),
				'No action is required.',
				static fn (): string => __( 'No action is required.', 'ran-booster' )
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

			return self::diagnostic_result(
				ProviderDiagnosticResult::PASSED,
				'local.destinations.ready',
				'The configured plugin and theme destinations support secure local writes.',
				static fn (): string => __( 'The configured plugin and theme destinations support secure local writes.', 'ran-booster' ),
				'No action is required.',
				static fn (): string => __( 'No action is required.', 'ran-booster' )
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
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.deployment_attempts.unavailable',
				'Booster could not read the durable deployment journal safely.',
				static fn (): string => __( 'Booster could not read the durable deployment journal safely.', 'ran-booster' ),
				'Check the Booster database schema and database connection, then run diagnostics again.',
				static fn (): string => __( 'Check the Booster database schema and database connection, then run diagnostics again.', 'ran-booster' )
			);
		}
		if ( null === $retention ) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.deployment_attempts.retention_unavailable',
				'Booster could not validate the shared history retention settings.',
				static fn (): string => __( 'Booster could not validate the shared history retention settings.', 'ran-booster' ),
				'Check RAN_BOOSTER_HISTORY_ROWS and RAN_BOOSTER_HISTORY_DAYS in wp-config.php, then run diagnostics again.',
				static fn (): string => __( 'Check RAN_BOOSTER_HISTORY_ROWS and RAN_BOOSTER_HISTORY_DAYS in wp-config.php, then run diagnostics again.', 'ran-booster' )
			);
		}
		if ( ! $retention['valid'] ) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::WARNING,
				'local.deployment_attempts.retention_configuration_invalid',
				'A history retention setting is invalid, so Booster is using the default for that setting.',
				static fn (): string => __( 'A history retention setting is invalid, so Booster is using the default for that setting.', 'ran-booster' ),
				'Set RAN_BOOSTER_HISTORY_ROWS to an integer from 200 through 100000 and RAN_BOOSTER_HISTORY_DAYS from 1 through 365, then run diagnostics again.',
				static fn (): string => __( 'Set RAN_BOOSTER_HISTORY_ROWS to an integer from 200 through 100000 and RAN_BOOSTER_HISTORY_DAYS from 1 through 365, then run diagnostics again.', 'ran-booster' )
			);
		}

		$unresolved = $snapshot['needs_attention'];
		if ( $unresolved > 0 ) {
			$english_message = 1 === $unresolved
				? '1 deployment attempt requires operator attention.'
				: sprintf( '%d deployment attempts require operator attention.', $unresolved );

			return self::diagnostic_result(
				ProviderDiagnosticResult::WARNING,
				'local.deployment_attempts.attention_required',
				$english_message,
				static fn (): string => sprintf(
					/* translators: %d: Number of deployment attempts requiring operator attention. */
					_n( '%d deployment attempt requires operator attention.', '%d deployment attempts require operator attention.', $unresolved, 'ran-booster' ),
					$unresolved
				),
				'Review Deployment activity and reconcile only after confirming the worker has stopped.',
				static fn (): string => __( 'Review Deployment activity and reconcile only after confirming the worker has stopped.', 'ran-booster' )
			);
		}

		return self::diagnostic_result(
			ProviderDiagnosticResult::PASSED,
			'local.deployment_attempts.ready',
			'The durable deployment journal is available and no attempts require operator attention.',
			static fn (): string => __( 'The durable deployment journal is available and no attempts require operator attention.', 'ran-booster' ),
			'No action is required.',
			static fn (): string => __( 'No action is required.', 'ran-booster' )
		);
	}

	/** @internal Read-only FS_METHOD check returning a sanitized non-direct constant value without filesystem writes. */
	public static function configured_non_direct_filesystem_method(): ?string {
		$configured = defined( 'FS_METHOD' ) && is_string( constant( 'FS_METHOD' ) ) ? self::sanitize_filesystem_method( constant( 'FS_METHOD' ) ) : null;

		return null !== $configured && 'direct' !== $configured ? $configured : null;
	}

	private function file_modifications_disabled_result(): ProviderDiagnosticResult {
		list( $source, $attributions ) = InstallationFacts::file_mod_restriction_cause();
		$english_labels                = array_map(
			static fn ( array $entry ): string => ( 'mu_plugin' === $entry[0] ? 'must-use plugin ' : 'plugin ' ) . $entry[1],
			$attributions
		);
		$english_candidate             = array() !== $english_labels
			? 'WordPress file modifications are disabled by a file_mod_allowed filter (registered by ' . implode( ', ', $english_labels ) . ').'
			: null;

		if ( 'constant' === $source ) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.filesystem.modifications_disabled',
				'WordPress file modifications are disabled by the DISALLOW_FILE_MODS constant in wp-config.php.',
				static fn (): string => __( 'WordPress file modifications are disabled by the DISALLOW_FILE_MODS constant in wp-config.php.', 'ran-booster' ),
				'Set DISALLOW_FILE_MODS to false or remove it in wp-config.php to allow Booster deployments, then run diagnostics again.',
				static fn (): string => __( 'Set DISALLOW_FILE_MODS to false or remove it in wp-config.php to allow Booster deployments, then run diagnostics again.', 'ran-booster' )
			);
		}

		if ( null !== $english_candidate && FailureText::display( $english_candidate, 512 ) === $english_candidate ) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.filesystem.modifications_disabled',
				$english_candidate,
				static function () use ( $attributions ): string {
					$labels = array_map(
						static fn ( array $entry ): string => 'mu_plugin' === $entry[0]
							/* translators: %s: must-use plugin filename basename. */
							? sprintf( __( 'must-use plugin %s', 'ran-booster' ), $entry[1] )
							/* translators: %s: plugin directory slug or filename basename. */
							: sprintf( __( 'plugin %s', 'ran-booster' ), $entry[1] ),
						$attributions
					);

					return sprintf(
						/* translators: %s: Comma-separated list of plugins or must-use plugins registering the filter. */
						__( 'WordPress file modifications are disabled by a file_mod_allowed filter (registered by %s).', 'ran-booster' ),
						implode( ', ', $labels )
					);
				},
				'Review the file_mod_allowed filter registered by that plugin or must-use plugin to allow Booster deployments, then run diagnostics again.',
				static fn (): string => __( 'Review the file_mod_allowed filter registered by that plugin or must-use plugin to allow Booster deployments, then run diagnostics again.', 'ran-booster' )
			);
		}

		return self::diagnostic_result(
			ProviderDiagnosticResult::FAILED,
			'local.filesystem.modifications_disabled',
			'WordPress file modifications are disabled by a file_mod_allowed filter.',
			static fn (): string => __( 'WordPress file modifications are disabled by a file_mod_allowed filter.', 'ran-booster' ),
			'Check active plugins, must-use plugins, and themes for a file_mod_allowed filter callback, then run diagnostics again.',
			static fn (): string => __( 'Check active plugins, must-use plugins, and themes for a file_mod_allowed filter callback, then run diagnostics again.', 'ran-booster' )
		);
	}

	private function direct_filesystem_unavailable_result( ?string $detected_method ): ProviderDiagnosticResult {
		$method     = self::sanitize_filesystem_method( $detected_method );
		$configured = self::configured_non_direct_filesystem_method();
		$ownership  = null !== $method && null === $configured ? $this->plugin_directory_ownership_mismatch() : null;

		if ( null !== $method && $configured === $method ) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.filesystem.direct_unavailable',
				sprintf( 'WordPress cannot use the direct filesystem method required for unattended deployments (detected %s via explicit FS_METHOD constant).', $method ),
				static fn (): string => sprintf(
					/* translators: %s: Configured WordPress filesystem method name. */
					__( 'WordPress cannot use the direct filesystem method required for unattended deployments (detected %s via explicit FS_METHOD constant).', 'ran-booster' ),
					$method
				),
				'Remove or change the FS_METHOD constant in wp-config.php to direct if PHP can write to WordPress directories safely, then run diagnostics again.',
				static fn (): string => __( 'Remove or change the FS_METHOD constant in wp-config.php to direct if PHP can write to WordPress directories safely, then run diagnostics again.', 'ran-booster' )
			);
		}
		if ( null !== $method && true === $ownership ) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.filesystem.direct_unavailable',
				sprintf( 'WordPress cannot use the direct filesystem method required for unattended deployments (detected %s; the PHP process user does not own WP_PLUGIN_DIR).', $method ),
				static fn (): string => sprintf(
					/* translators: %s: Detected WordPress filesystem method name. */
					__( 'WordPress cannot use the direct filesystem method required for unattended deployments (detected %s; the PHP process user does not own WP_PLUGIN_DIR).', 'ran-booster' ),
					$method
				),
				'Align WordPress file and WP_PLUGIN_DIR ownership with the PHP process user or configure direct filesystem access in wp-config.php, then run diagnostics again.',
				static fn (): string => __( 'Align WordPress file and WP_PLUGIN_DIR ownership with the PHP process user or configure direct filesystem access in wp-config.php, then run diagnostics again.', 'ran-booster' )
			);
		}
		if ( null !== $method ) {
			return self::diagnostic_result(
				ProviderDiagnosticResult::FAILED,
				'local.filesystem.direct_unavailable',
				sprintf( 'WordPress cannot use the direct filesystem method required for unattended deployments (WordPress resolved %s instead of direct).', $method ),
				static fn (): string => sprintf(
					/* translators: %s: Resolved WordPress filesystem method name. */
					__( 'WordPress cannot use the direct filesystem method required for unattended deployments (WordPress resolved %s instead of direct).', 'ran-booster' ),
					$method
				),
				'Verify WordPress directory ownership and permissions or configure direct filesystem access, then run diagnostics again.',
				static fn (): string => __( 'Verify WordPress directory ownership and permissions or configure direct filesystem access, then run diagnostics again.', 'ran-booster' )
			);
		}

		return self::diagnostic_result(
			ProviderDiagnosticResult::FAILED,
			'local.filesystem.direct_unavailable',
			'WordPress cannot use the direct filesystem method required for unattended deployments.',
			static fn (): string => __( 'WordPress cannot use the direct filesystem method required for unattended deployments.', 'ran-booster' ),
			'Configure direct WordPress filesystem access, then run diagnostics again.',
			static fn (): string => __( 'Configure direct WordPress filesystem access, then run diagnostics again.', 'ran-booster' )
		);
	}

	private static function sanitize_filesystem_method( ?string $method ): ?string {
		$normalized = null !== $method ? strtolower( trim( $method ) ) : '';

		return '' !== $normalized && 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,23}\z/', $normalized ) && FailureText::display( $normalized, 24 ) === $normalized ? $normalized : null;
	}

	/**
	 * Read-only WP-Cron schedule snapshot for passive Activity rendering and diagnostics.
	 *
	 * Never schedules events, mutates transients/options, or performs loopback HTTP calls.
	 *
	 * @return array{disable_wp_cron: bool, cron_array_available: bool, worker_scheduled_at: ?int, doing_cron_age_seconds: ?int, doing_cron_stuck: bool, overdue_other_count: int, overdue_other_oldest_age_seconds: ?int, auto_update_due: bool, auto_update_hooks: list<'wp_maybe_auto_update'|'wp_version_check'>, last_worker_wakeup_at: ?int}
	 */
	public static function wp_cron_status(): array {
		return self::analyze_wp_cron(
			function_exists( '_get_cron_array' ) ? _get_cron_array() : null,
			defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' ),
			function_exists( 'get_transient' ) ? get_transient( 'doing_cron' ) : false,
			time(),
			self::default_cron_lock_timeout()
		) + array(
			'last_worker_wakeup_at' => DeploymentCoordinator::last_worker_wakeup_at(),
		);
	}

	/**
	 * Report the read-only state of the sequential worker wake-up, active queue depth,
	 * WP-Cron health, and (during explicit diagnostics) bounded wp-cron.php loopback status.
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
		if ( null === $wakeup || 'unavailable' === $wakeup['status'] ) {
			return $this->worker_unavailable();
		}

		$now                    = $this->now_timestamp();
		$last_activity_at       = $this->last_worker_activity_timestamp();
		$cron                   = self::analyze_wp_cron(
			$this->cron_array(),
			$this->disable_wp_cron(),
			$this->doing_cron_lock(),
			$now,
			$this->cron_lock_timeout_seconds()
		);
		$overdue_threshold      = $cron['disable_wp_cron'] ? self::DISABLED_CRON_OVERDUE_SECONDS : self::OVERDUE_EVENT_SECONDS;
		$worker_scheduled_at    = $cron['worker_scheduled_at'] ?? $wakeup['scheduled_at'];
		$worker_overdue_seconds = null !== $worker_scheduled_at && ( $now - $worker_scheduled_at ) >= $overdue_threshold
			? ( $now - $worker_scheduled_at )
			: null;
		$no_recent_tick         = null === $last_activity_at || ( $now - $last_activity_at ) >= self::RECENT_WORKER_TICK_SECONDS;
		$loopback               = $cron['disable_wp_cron'] ? null : $this->probe_wp_cron_loopback();

		$last_activity_utc = null !== $last_activity_at ? gmdate( 'Y-m-d\TH:i:s\Z', $last_activity_at ) : null;
		if ( null !== $last_activity_utc ) {
			$english_context = sprintf( '%1$d queued, %2$d running; last worker activity %3$s', $queued, $running, $last_activity_utc );
			$context         = static fn (): string => sprintf(
				/* translators: 1: Number of queued deployments, 2: Number of running deployments, 3: UTC timestamp of the last recorded worker activity. */
				__( '%1$d queued, %2$d running; last worker activity %3$s', 'ran-booster' ),
				$queued,
				$running,
				$last_activity_utc
			);
		} elseif ( $queued > 0 || $cron['disable_wp_cron'] ) {
			$english_context = sprintf( '%1$d queued, %2$d running; no recent worker activity recorded', $queued, $running );
			$context         = static fn (): string => sprintf(
				/* translators: 1: Number of queued deployments, 2: Number of running deployments. */
				__( '%1$d queued, %2$d running; no recent worker activity recorded', 'ran-booster' ),
				$queued,
				$running
			);
		} else {
			$english_context = sprintf( '%1$d queued, %2$d running', $queued, $running );
			$context         = static fn (): string => sprintf(
				/* translators: 1: Number of queued deployments, 2: Number of running deployments. */
				__( '%1$d queued, %2$d running', 'ran-booster' ),
				$queued,
				$running
			);
		}

		$english_findings    = array();
		$translated_findings = array();
		$primary_code        = null;
		$english_remediation = null;
		$remediation         = null;
		$add_finding         = static function (
			string $code,
			string $english_detail,
			callable $translated_detail,
			string $english_action,
			callable $translated_action
		) use (
			&$english_findings,
			&$translated_findings,
			&$primary_code,
			&$english_remediation,
			&$remediation
		): void {
			$english_findings[]    = $english_detail;
			$translated_findings[] = $translated_detail;
			if ( null === $primary_code ) {
				$primary_code        = $code;
				$english_remediation = $english_action;
				$remediation         = $translated_action;
			}
		};

		if ( is_array( $loopback ) && ! $loopback['ok'] ) {
			$status_code      = $loopback['status_code'];
			$error_category   = $loopback['error_category'];
			$english_loopback = null !== $status_code
				? sprintf( 'wp-cron.php loopback returned HTTP %d', $status_code )
				: match ( $error_category ) {
					'timeout' => 'wp-cron.php loopback timed out',
					'tls'     => 'wp-cron.php loopback failed with a TLS transport error',
					'dns'     => 'wp-cron.php loopback failed with a DNS transport error',
					default   => 'wp-cron.php loopback failed with a connection error',
				};
			$translated_loopback = static fn (): string => null !== $status_code
				? sprintf(
					/* translators: %d: HTTP status code returned by wp-cron.php loopback. */
					__( 'wp-cron.php loopback returned HTTP %d', 'ran-booster' ),
					$status_code
				)
				: match ( $error_category ) {
					'timeout' => __( 'wp-cron.php loopback timed out', 'ran-booster' ),
					'tls'     => __( 'wp-cron.php loopback failed with a TLS transport error', 'ran-booster' ),
					'dns'     => __( 'wp-cron.php loopback failed with a DNS transport error', 'ran-booster' ),
					default   => __( 'wp-cron.php loopback failed with a connection error', 'ran-booster' ),
				};
			$add_finding(
				'local.deployment_worker.loopback_failed',
				$english_loopback,
				$translated_loopback,
				'Allow local loopback requests to wp-cron.php (check basic authentication, firewall rules, TLS certificates, and DNS), or configure system cron with DISABLE_WP_CRON.',
				static fn (): string => __( 'Allow local loopback requests to wp-cron.php (check basic authentication, firewall rules, TLS certificates, and DNS), or configure system cron with DISABLE_WP_CRON.', 'ran-booster' )
			);
		}
		if ( $cron['doing_cron_stuck'] && null !== $cron['doing_cron_age_seconds'] ) {
			$doing_cron_age = self::format_age( $cron['doing_cron_age_seconds'] );
			$add_finding(
				'local.deployment_worker.cron_lock_stuck',
				sprintf( 'doing_cron lock held for %s', $doing_cron_age ),
				static fn (): string => sprintf(
					/* translators: %s: Elapsed age of the stuck doing_cron lock. */
					__( 'doing_cron lock held for %s', 'ran-booster' ),
					$doing_cron_age
				),
				'Check for a stalled PHP cron process or stuck doing_cron lock in Site Health before requesting the deployment runner.',
				static fn (): string => __( 'Check for a stalled PHP cron process or stuck doing_cron lock in Site Health before requesting the deployment runner.', 'ran-booster' )
			);
		}
		if ( $cron['disable_wp_cron'] && ( $queued > 0 || null !== $worker_overdue_seconds ) && $no_recent_tick ) {
			$add_finding(
				'local.deployment_worker.cron_disabled',
				'DISABLE_WP_CRON is enabled with no recent worker tick',
				static fn (): string => __( 'DISABLE_WP_CRON is enabled with no recent worker tick', 'ran-booster' ),
				'Confirm an external system cron job runs wp-cron.php or wp cron event run, or use Request deployment runner in Activity.',
				static fn (): string => __( 'Confirm an external system cron job runs wp-cron.php or wp cron event run, or use Request deployment runner in Activity.', 'ran-booster' )
			);
		}
		if ( null !== $worker_overdue_seconds ) {
			$overdue_age = self::format_age( $worker_overdue_seconds );
			$add_finding(
				'local.deployment_worker.wakeup_overdue',
				sprintf( 'ran_booster_run_deployment overdue by %s', $overdue_age ),
				static fn (): string => sprintf(
					/* translators: %s: Overdue duration of the scheduled deployment worker event. */
					__( 'ran_booster_run_deployment overdue by %s', 'ran-booster' ),
					$overdue_age
				),
				'Check WP-Cron execution in Site Health and confirm wp-cron.php can run due events before resubmitting work.',
				static fn (): string => __( 'Check WP-Cron execution in Site Health and confirm wp-cron.php can run due events before resubmitting work.', 'ran-booster' )
			);
		}
		if ( $queued > 0 && 0 === $running && 'scheduled' !== $wakeup['status'] ) {
			$english_missing = 1 === $queued
				? '1 deployment attempt is queued without a verified WordPress wake-up'
				: sprintf( '%d deployment attempts are queued without a verified WordPress wake-up', $queued );
			$add_finding(
				'local.deployment_worker.wakeup_missing',
				$english_missing,
				static fn (): string => sprintf(
					/* translators: %d: Number of queued deployment attempts without a verified WordPress wake-up. */
					_n( '%d deployment attempt is queued without a verified WordPress wake-up', '%d deployment attempts are queued without a verified WordPress wake-up', $queued, 'ran-booster' ),
					$queued
				),
				'Verify WordPress cron in Site Health, then refresh Deployment activity before resubmitting work.',
				static fn (): string => __( 'Verify WordPress cron in Site Health, then refresh Deployment activity before resubmitting work.', 'ran-booster' )
			);
		}

		$english_overdue_other_note    = null;
		$translated_overdue_other_note = null;
		if ( $cron['overdue_other_count'] > 0 ) {
			$overdue_count                 = $cron['overdue_other_count'];
			$auto_update_due               = $cron['auto_update_due'];
			$auto_update_hooks             = $cron['auto_update_hooks'];
			$english_overdue_other_note    = self::english_overdue_cron_note( $overdue_count, $auto_update_due, $auto_update_hooks );
			$translated_overdue_other_note = static fn (): string => self::translated_overdue_cron_note( $overdue_count, $auto_update_due, $auto_update_hooks );
			if ( null !== $cron['overdue_other_oldest_age_seconds'] && $cron['overdue_other_oldest_age_seconds'] >= $overdue_threshold ) {
				$add_finding(
					'local.deployment_worker.cron_backlog',
					$english_overdue_other_note,
					$translated_overdue_other_note,
					$auto_update_due
						? 'Review overdue WP-Cron tasks in Site Health; requesting the deployment runner may also trigger WordPress automatic updates.'
						: 'Review overdue WP-Cron tasks in Site Health; requesting the deployment runner will also run due WordPress cron tasks.',
					static fn (): string => $auto_update_due
						? __( 'Review overdue WP-Cron tasks in Site Health; requesting the deployment runner may also trigger WordPress automatic updates.', 'ran-booster' )
						: __( 'Review overdue WP-Cron tasks in Site Health; requesting the deployment runner will also run due WordPress cron tasks.', 'ran-booster' )
				);
			}
		}

		if ( null !== $primary_code && null !== $english_remediation && null !== $remediation ) {
			if ( null !== $english_overdue_other_note && null !== $translated_overdue_other_note && ! in_array( $english_overdue_other_note, $english_findings, true ) ) {
				$english_findings[]    = $english_overdue_other_note;
				$translated_findings[] = $translated_overdue_other_note;
			}

			return self::diagnostic_result(
				ProviderDiagnosticResult::WARNING,
				$primary_code,
				self::join_bounded_clauses(
					sprintf( 'Deployment worker warning (%s): ', $english_context ),
					$english_findings,
					512
				),
				static fn (): string => self::join_bounded_clauses(
					sprintf(
						/* translators: %s: Summary of deployment worker queue and recent activity. */
						__( 'Deployment worker warning (%s):', 'ran-booster' ),
						$context()
					) . ' ',
					array_map( static fn ( callable $clause ): string => $clause(), $translated_findings ),
					512
				),
				$english_remediation,
				$remediation
			);
		}

		$english_notes    = array();
		$translated_notes = array();
		if ( $cron['disable_wp_cron'] ) {
			$english_notes[]    = 'DISABLE_WP_CRON is enabled';
			$translated_notes[] = static fn (): string => __( 'DISABLE_WP_CRON is enabled', 'ran-booster' );
		}
		if ( is_array( $loopback ) && null !== $loopback['status_code'] ) {
			$loopback_status    = $loopback['status_code'];
			$english_notes[]    = sprintf( 'wp-cron.php loopback HTTP %d', $loopback_status );
			$translated_notes[] = static fn (): string => sprintf(
				/* translators: %d: HTTP status code returned by wp-cron.php loopback. */
				__( 'wp-cron.php loopback HTTP %d', 'ran-booster' ),
				$loopback_status
			);
		}
		if ( null !== $english_overdue_other_note && null !== $translated_overdue_other_note ) {
			$english_notes[]    = $english_overdue_other_note;
			$translated_notes[] = $translated_overdue_other_note;
		}
		$english_prefix  = sprintf( 'The sequential worker state is available (%s)', $english_context );
		$english_message = array() === $english_notes ? $english_prefix . '.' : self::join_bounded_clauses( $english_prefix . '; ', $english_notes, 512 );

		return self::diagnostic_result(
			ProviderDiagnosticResult::PASSED,
			'local.deployment_worker.ready',
			$english_message,
			static function () use ( $context, $translated_notes ): string {
				$prefix = sprintf(
					/* translators: %s: Summary of deployment worker queue and recent activity. */
					__( 'The sequential worker state is available (%s)', 'ran-booster' ),
					$context()
				);
				if ( array() === $translated_notes ) {
					return $prefix . '.';
				}

				return self::join_bounded_clauses(
					$prefix . '; ',
					array_map( static fn ( callable $note ): string => $note(), $translated_notes ),
					512
				);
			},
			'No action is required.',
			static fn (): string => __( 'No action is required.', 'ran-booster' )
		);
	}

	/**
	 * @param list<'wp_maybe_auto_update'|'wp_version_check'> $auto_update_hooks
	 */
	private static function english_overdue_cron_note( int $count, bool $auto_update_due, array $auto_update_hooks ): string {
		$noun = 1 === $count ? 'task' : 'tasks';
		if ( ! $auto_update_due ) {
			return sprintf( '%d overdue non-Booster WP-Cron %s', $count, $noun );
		}

		return match ( $auto_update_hooks ) {
			array( 'wp_maybe_auto_update' ) => sprintf( '%d overdue non-Booster WP-Cron %s (including wp_maybe_auto_update)', $count, $noun ),
			array( 'wp_version_check' )     => sprintf( '%d overdue non-Booster WP-Cron %s (including wp_version_check, which triggers wp_maybe_auto_update)', $count, $noun ),
			default                         => sprintf( '%d overdue non-Booster WP-Cron %s (including wp_maybe_auto_update and wp_version_check)', $count, $noun ),
		};
	}

	/**
	 * @param list<'wp_maybe_auto_update'|'wp_version_check'> $auto_update_hooks
	 */
	private static function translated_overdue_cron_note( int $count, bool $auto_update_due, array $auto_update_hooks ): string {
		if ( ! $auto_update_due ) {
			return sprintf(
				/* translators: %d: Number of overdue non-Booster WP-Cron tasks. */
				_n( '%d overdue non-Booster WP-Cron task', '%d overdue non-Booster WP-Cron tasks', $count, 'ran-booster' ),
				$count
			);
		}

		return match ( $auto_update_hooks ) {
			array( 'wp_maybe_auto_update' ) => sprintf(
				/* translators: %d: Number of overdue non-Booster WP-Cron tasks. */
				_n( '%d overdue non-Booster WP-Cron task (including wp_maybe_auto_update)', '%d overdue non-Booster WP-Cron tasks (including wp_maybe_auto_update)', $count, 'ran-booster' ),
				$count
			),
			array( 'wp_version_check' )     => sprintf(
				/* translators: %d: Number of overdue non-Booster WP-Cron tasks. */
				_n( '%d overdue non-Booster WP-Cron task (including wp_version_check, which triggers wp_maybe_auto_update)', '%d overdue non-Booster WP-Cron tasks (including wp_version_check, which triggers wp_maybe_auto_update)', $count, 'ran-booster' ),
				$count
			),
			default                         => sprintf(
				/* translators: %d: Number of overdue non-Booster WP-Cron tasks. */
				_n( '%d overdue non-Booster WP-Cron task (including wp_maybe_auto_update and wp_version_check)', '%d overdue non-Booster WP-Cron tasks (including wp_maybe_auto_update and wp_version_check)', $count, 'ran-booster' ),
				$count
			),
		};
	}

	/**
	 * Pure analyzer for WP-Cron schedule, DISABLE_WP_CRON, and doing_cron lock state.
	 *
	 * @return array{disable_wp_cron: bool, cron_array_available: bool, worker_scheduled_at: ?int, doing_cron_age_seconds: ?int, doing_cron_stuck: bool, overdue_other_count: int, overdue_other_oldest_age_seconds: ?int, auto_update_due: bool, auto_update_hooks: list<'wp_maybe_auto_update'|'wp_version_check'>}
	 */
	private static function analyze_wp_cron( mixed $cron_array, bool $disable_wp_cron, mixed $doing_cron, int $now, int $lock_timeout ): array {
		$worker_scheduled_at      = null;
		$overdue_other_count      = 0;
		$overdue_other_oldest_age = null;
		$due_auto_update_hooks    = array();

		if ( is_array( $cron_array ) ) {
			foreach ( $cron_array as $timestamp => $hooks ) {
				if ( ! is_numeric( $timestamp ) || ! is_array( $hooks ) ) {
					continue;
				}
				$event_time = (int) $timestamp;
				if ( $event_time <= 0 ) {
					continue;
				}
				foreach ( $hooks as $hook => $events ) {
					if ( ! is_string( $hook ) || ! is_array( $events ) || array() === $events ) {
						continue;
					}
					if ( WordPressWorkerWakeup::HOOK === $hook ) {
						$worker_scheduled_at = null === $worker_scheduled_at ? $event_time : min( $worker_scheduled_at, $event_time );
						continue;
					}
					if ( str_starts_with( $hook, 'ran_booster_' ) || $event_time > $now ) {
						continue;
					}
					$instances = count( array_filter( $events, 'is_array' ) );
					if ( $instances > 0 ) {
						$overdue_other_count     += $instances;
						$age                      = max( 0, $now - $event_time );
						$overdue_other_oldest_age = null === $overdue_other_oldest_age ? $age : max( $overdue_other_oldest_age, $age );
						if ( in_array( $hook, self::AUTO_UPDATE_CRON_HOOKS, true ) ) {
							$due_auto_update_hooks[ $hook ] = true;
						}
					}
				}
			}
		}

		$auto_update_hooks = array();
		foreach ( self::AUTO_UPDATE_CRON_HOOKS as $auto_update_hook ) {
			if ( isset( $due_auto_update_hooks[ $auto_update_hook ] ) ) {
				$auto_update_hooks[] = $auto_update_hook;
			}
		}

		$doing_cron_age   = null;
		$doing_cron_stuck = false;
		if ( ( is_string( $doing_cron ) || is_int( $doing_cron ) || is_float( $doing_cron ) ) && is_numeric( $doing_cron ) ) {
			$lock_at = (int) floor( (float) $doing_cron );
			if ( $lock_at > 0 ) {
				$doing_cron_age   = max( 0, $now - $lock_at );
				$doing_cron_stuck = $doing_cron_age >= $lock_timeout;
			}
		}

		return array(
			'disable_wp_cron'                  => $disable_wp_cron,
			'cron_array_available'             => is_array( $cron_array ),
			'worker_scheduled_at'              => $worker_scheduled_at,
			'doing_cron_age_seconds'           => $doing_cron_age,
			'doing_cron_stuck'                 => $doing_cron_stuck,
			'overdue_other_count'              => $overdue_other_count,
			'overdue_other_oldest_age_seconds' => $overdue_other_oldest_age,
			'auto_update_due'                  => array() !== $auto_update_hooks,
			'auto_update_hooks'                => $auto_update_hooks,
		);
	}

	/**
	 * Run one bounded, credential-free loopback POST to wp-cron.php during explicit diagnostics.
	 *
	 * Passes a non-empty doing_wp_cron token that never matches _get_cron_lock() so WordPress
	 * exits before running due cron tasks or writing doing_cron, while still testing reachability.
	 *
	 * @return array{ok: bool, status_code: ?int, error_category: 'tls'|'dns'|'timeout'|'connection'|null}|null
	 */
	protected function probe_wp_cron_loopback(): ?array {
		$url = $this->wp_cron_url();
		if ( null === $url ) {
			return null;
		}
		$parts = function_exists( 'wp_parse_url' )
			? wp_parse_url( $url )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback supports isolated unit tests without WordPress bootstrap.
			: parse_url( $url );
		if ( ! is_array( $parts )
			|| ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true )
			|| ! is_string( $parts['host'] ?? null )
			|| '' === trim( $parts['host'] )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
		) {
			return self::loopback_error( 'connection' );
		}

		try {
			$sslverify = function_exists( 'apply_filters' )
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WordPress Core's local loopback SSL verification filter matching spawn_cron() and Site Health.
				? (bool) apply_filters( 'https_local_ssl_verify', false, $url )
				: false;
			$response = $this->http_post_wp_cron(
				$url,
				array(
					'timeout'     => self::LOOPBACK_TIMEOUT_SECONDS,
					'blocking'    => true,
					'redirection' => 0,
					'sslverify'   => $sslverify,
					'cookies'     => array(),
					'headers'     => array(),
				)
			);
		} catch ( Throwable $exception ) {
			return self::loopback_error( self::classify_loopback_error( $exception->getMessage() ) );
		}

		if ( null === $response ) {
			return null;
		}
		if ( $response instanceof \WP_Error || ( is_object( $response ) && method_exists( $response, 'get_error_message' ) ) ) {
			$raw_message = $response->get_error_message();

			return self::loopback_error( self::classify_loopback_error( is_string( $raw_message ) ? $raw_message : '' ) );
		}

		$code = self::response_status_code( $response );
		if ( null === $code ) {
			return self::loopback_error( 'connection' );
		}

		return array(
			'ok'             => $code >= 200 && $code < 300,
			'status_code'    => $code,
			'error_category' => null,
		);
	}

	/**
	 * @param 'tls'|'dns'|'timeout'|'connection' $category
	 * @return array{ok: false, status_code: null, error_category: 'tls'|'dns'|'timeout'|'connection'}
	 */
	private static function loopback_error( string $category ): array {
		return array(
			'ok'             => false,
			'status_code'    => null,
			'error_category' => $category,
		);
	}

	/**
	 * Map a raw transport error message to a closed ASCII category without echoing raw details.
	 *
	 * @return 'tls'|'dns'|'timeout'|'connection'
	 */
	private static function classify_loopback_error( #[SensitiveParameter] string $message ): string {
		$normalized = strtolower( $message );
		if ( 1 === preg_match( '/curl error 28\b|timed?\s*out|timeout/', $normalized ) ) {
			return 'timeout';
		}
		if ( 1 === preg_match( '/curl error (?:35|51|58|59|60|77|80|82|83|90|91)\b|\b(?:ssl|tls)\b|certificate|handshake/', $normalized ) ) {
			return 'tls';
		}
		if ( 1 === preg_match( '/curl error 6\b|could not resolve|name or service not known|nodename nor servname|getaddrinfo|\bdns\b/', $normalized ) ) {
			return 'dns';
		}

		return 'connection';
	}

	private static function response_status_code( #[SensitiveParameter] mixed $response ): ?int {
		if ( ! is_array( $response ) || ! is_array( $response['response'] ?? null ) || ! is_numeric( $response['response']['code'] ?? null ) ) {
			return null;
		}
		$code = (int) $response['response']['code'];

		return $code >= 100 && $code <= 599 ? $code : null;
	}

	private static function parse_utc_timestamp( ?string $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );

		return false === $parsed ? null : $parsed->getTimestamp();
	}

	private static function default_cron_lock_timeout(): int {
		return defined( 'WP_CRON_LOCK_TIMEOUT' ) && is_numeric( constant( 'WP_CRON_LOCK_TIMEOUT' ) )
			? max( self::STUCK_CRON_LOCK_SECONDS, (int) constant( 'WP_CRON_LOCK_TIMEOUT' ) )
			: self::STUCK_CRON_LOCK_SECONDS;
	}

	private static function format_age( int $seconds ): string {
		$seconds = max( 0, $seconds );
		foreach ( array(
			array( 86400, 'd', 3600, 'h' ),
			array( 3600, 'h', 60, 'm' ),
			array( 60, 'm', 1, 's' ),
		) as list( $major_size, $major_unit, $minor_size, $minor_unit ) ) {
			if ( $seconds >= $major_size ) {
				$major = intdiv( $seconds, $major_size );
				$minor = intdiv( $seconds % $major_size, $minor_size );

				return 0 === $minor ? $major . $major_unit : $major . $major_unit . ' ' . $minor . $minor_unit;
			}
		}

		return $seconds . 's';
	}

	/**
	 * Join clauses under a byte ceiling, dropping trailing clauses before exceeding the bound.
	 *
	 * @param list<string> $clauses
	 */
	private static function join_bounded_clauses( string $prefix, array $clauses, int $max_bytes ): string {
		$selected = array();
		foreach ( $clauses as $clause ) {
			$candidate = $prefix . implode( '; ', array_merge( $selected, array( $clause ) ) ) . '.';
			if ( array() !== $selected && strlen( $candidate ) > $max_bytes ) {
				break;
			}
			$selected[] = $clause;
		}

		return $prefix . implode( '; ', $selected ) . '.';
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
			$provider                                      = $providers[0];
			$record                                        = $rejections[ $provider ];
			$reason                                        = $record['reason'];
			list( $english_summary, $english_remediation ) = self::REJECTION_DIAGNOSTICS[ $reason ] ?? self::DEFAULT_REJECTION_DIAGNOSTIC;
			$timestamp                                     = WebhookStateStore::utc_seconds( $record['rejected_at'] );

			return self::diagnostic_result(
				ProviderDiagnosticResult::WARNING,
				'local.webhook_intake.rejected',
				sprintf( 'Last rejected webhook intake for %1$s: %2$s (%3$s) at %4$s.', $provider, $reason, $english_summary, $timestamp ),
				static function () use ( $provider, $reason, $timestamp ): string {
					list( $summary ) = self::translated_rejection_diagnostic( $reason );

					return sprintf(
						/* translators: 1: Provider code, 2: Machine rejection reason code, 3: Rejection summary, 4: UTC timestamp. */
						__( 'Last rejected webhook intake for %1$s: %2$s (%3$s) at %4$s.', 'ran-booster' ),
						$provider,
						$reason,
						$summary,
						$timestamp
					);
				},
				$english_remediation,
				static function () use ( $reason ): string {
					list( , $remediation ) = self::translated_rejection_diagnostic( $reason );

					return $remediation;
				}
			);
		}

		$english_parts = array();
		foreach ( array_slice( $providers, 0, 3 ) as $provider ) {
			$record                  = $rejections[ $provider ];
			$reason                  = $record['reason'];
			list( $english_summary ) = self::REJECTION_DIAGNOSTICS[ $reason ] ?? self::DEFAULT_REJECTION_DIAGNOSTIC;
			$english_part            = sprintf( '%1$s %2$s at %3$s (%4$s)', $provider, $reason, WebhookStateStore::utc_seconds( $record['rejected_at'] ), $english_summary );
			if ( array() !== $english_parts && strlen( implode( '; ', array_merge( $english_parts, array( $english_part ) ) ) ) > 420 ) {
				break;
			}
			$english_parts[] = $english_part;
		}
		$english_omitted = count( $providers ) - count( $english_parts );
		$english_joined  = implode( '; ', $english_parts );
		$english_message = $english_omitted > 0
			? sprintf( 'Last rejected webhook intake: %1$s; and %2$d more %3$s.', $english_joined, $english_omitted, 1 === $english_omitted ? 'provider' : 'providers' )
			: sprintf( 'Last rejected webhook intake: %s.', $english_joined );

		return self::diagnostic_result(
			ProviderDiagnosticResult::WARNING,
			'local.webhook_intake.rejected',
			$english_message,
			static function () use ( $providers, $rejections ): string {
				$parts = array();
				foreach ( array_slice( $providers, 0, 3 ) as $provider ) {
					$record          = $rejections[ $provider ];
					list( $summary ) = self::translated_rejection_diagnostic( $record['reason'] );
					$part            = sprintf(
						/* translators: 1: Provider code, 2: Machine rejection reason code, 3: UTC timestamp, 4: Rejection summary. */
						__( '%1$s %2$s at %3$s (%4$s)', 'ran-booster' ),
						$provider,
						$record['reason'],
						WebhookStateStore::utc_seconds( $record['rejected_at'] ),
						$summary
					);
					if ( array() !== $parts && strlen( implode( '; ', array_merge( $parts, array( $part ) ) ) ) > 420 ) {
						break;
					}
					$parts[] = $part;
				}

				$omitted = count( $providers ) - count( $parts );
				$joined  = implode( '; ', $parts );

				return $omitted > 0
					? sprintf(
						/* translators: 1: Semicolon-separated provider webhook rejection summaries, 2: Number of additional omitted providers. */
						_n( 'Last rejected webhook intake: %1$s; and %2$d more provider.', 'Last rejected webhook intake: %1$s; and %2$d more providers.', $omitted, 'ran-booster' ),
						$joined,
						$omitted
					)
					: sprintf(
						/* translators: %s: Semicolon-separated provider webhook rejection summaries. */
						__( 'Last rejected webhook intake: %s.', 'ran-booster' ),
						$joined
					);
			},
			'Review each provider Push-to-Deploy card to verify webhook signature headers, signing secrets, and repository scope.',
			static fn (): string => __( 'Review each provider Push-to-Deploy card to verify webhook signature headers, signing secrets, and repository scope.', 'ran-booster' )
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

	/**
	 * Derive the latest UTC worker activity timestamp from the recorded worker wake-up option
	 * and existing deployment attempts.
	 *
	 * Queries the attempts table directly via $wpdb when available so a large backlog of queued
	 * rows cannot crowd out recent worker activity, with paginated repository fallback for isolated tests.
	 */
	protected function last_worker_activity_timestamp(): ?int {
		$recorded_wakeup = $this->last_worker_wakeup_timestamp();
		$attempt_latest  = $this->latest_attempt_activity_timestamp();
		if ( null !== $recorded_wakeup && null !== $attempt_latest ) {
			return max( $recorded_wakeup, $attempt_latest );
		}

		return $recorded_wakeup ?? $attempt_latest;
	}

	private function latest_attempt_activity_timestamp(): ?int {
		if ( null === $this->deployment_attempts ) {
			return null;
		}
		try {
			$direct = $this->query_last_worker_activity_via_wpdb();
			if ( null !== $direct ) {
				return $direct['timestamp'];
			}

			$latest    = null;
			$before_id = null;
			for ( $page = 0; $page < 10; ++$page ) {
				$attempts = $this->deployment_attempts->recent_history( 100, $before_id );
				if ( array() === $attempts ) {
					break;
				}
				foreach ( $attempts as $attempt ) {
					$data = $attempt->safe_data();
					foreach ( array( $data['finished_at'], $data['mutation_started_at'], 'running' === $data['state'] ? $data['created_at'] : null ) as $timestamp ) {
						$epoch = self::parse_utc_timestamp( $timestamp );
						if ( null !== $epoch && ( null === $latest || $epoch > $latest ) ) {
							$latest = $epoch;
						}
					}
					$before_id = $attempt->get_id();
				}
				if ( null !== $latest || count( $attempts ) < 100 ) {
					break;
				}
			}

			return $latest;
		} catch ( Throwable ) {
			return null;
		}
	}

	protected function last_worker_wakeup_timestamp(): ?int {
		return DeploymentCoordinator::last_worker_wakeup_at();
	}

	/**
	 * Read the maximum qualifying worker activity timestamp directly from the attempts table.
	 *
	 * @return array{timestamp: ?int}|null Null when $wpdb is unavailable or the read fails.
	 */
	private function query_last_worker_activity_via_wpdb(): ?array {
		if ( ! isset( $GLOBALS['wpdb'] )
			|| ! is_object( $GLOBALS['wpdb'] )
			|| ! method_exists( $GLOBALS['wpdb'], 'prepare' )
			|| ! method_exists( $GLOBALS['wpdb'], 'get_results' )
		) {
			return null;
		}
		$wpdb       = $GLOBALS['wpdb'];
		$table_name = Database::attempt_table_name();
		if ( '' === trim( $table_name ) ) {
			return null;
		}
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		$query = $wpdb->prepare(
			"SELECT MAX(finished_at) AS max_finished_at, MAX(mutation_started_at) AS max_mutation_started_at, MAX(CASE WHEN state = 'running' THEN created_at ELSE NULL END) AS max_running_created_at FROM %i WHERE package_type IN ('plugin', 'theme') AND (finished_at IS NOT NULL OR mutation_started_at IS NOT NULL OR state = 'running')",
			$table_name
		);
		if ( ! is_string( $query ) || '' === $query ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared read-only aggregate against Booster's custom deployment-attempts table avoids queued-row pagination limits.
		$rows       = $wpdb->get_results( $query );
		$properties = get_object_vars( $wpdb );
		if ( ! is_array( $rows ) || '' !== trim( (string) ( $properties['last_error'] ?? '' ) ) || ! isset( $rows[0] ) || ! is_object( $rows[0] ) ) {
			return null;
		}
		$row    = get_object_vars( $rows[0] );
		$latest = null;
		foreach ( array( 'max_finished_at', 'max_mutation_started_at', 'max_running_created_at' ) as $column ) {
			$value = $row[ $column ] ?? null;
			$epoch = is_string( $value ) ? self::parse_utc_timestamp( $value ) : null;
			if ( null !== $epoch && ( null === $latest || $epoch > $latest ) ) {
				$latest = $epoch;
			}
		}

		return array( 'timestamp' => $latest );
	}

	protected function now_timestamp(): int {
		return time();
	}

	protected function disable_wp_cron(): bool {
		return defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' );
	}

	protected function cron_lock_timeout_seconds(): int {
		return self::default_cron_lock_timeout();
	}

	/** @return array<int|string, mixed>|null */
	protected function cron_array(): ?array {
		if ( ! function_exists( '_get_cron_array' ) ) {
			return null;
		}
		$crons = _get_cron_array();

		return is_array( $crons ) ? $crons : null;
	}

	protected function doing_cron_lock(): mixed {
		return function_exists( 'get_transient' ) ? get_transient( 'doing_cron' ) : false;
	}

	protected function wp_cron_url(): ?string {
		if ( ! function_exists( 'site_url' ) ) {
			return null;
		}
		$url = site_url( 'wp-cron.php?doing_wp_cron=' . self::LOOPBACK_PROBE_TOKEN );

		return is_string( $url ) && '' !== trim( $url ) ? $url : null;
	}

	/**
	 * Send one bounded loopback HTTP POST without credentials, cookies, or redirects.
	 *
	 * @param array{timeout: int, blocking: true, redirection: 0, sslverify: bool, cookies: array<never>, headers: array<never>} $args
	 */
	protected function http_post_wp_cron( #[SensitiveParameter] string $url, array $args ): mixed {
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return null;
		}

		return wp_remote_post( $url, $args );
	}

	/**
	 * Build a diagnostic result whose translated text falls back to its English source
	 * whenever a translation does not pass FailureText::display() (for example long compound
	 * words, attached slashes, or exceeding 512 bytes) or gettext helpers are unavailable.
	 *
	 * @param callable(): string $translate_message
	 * @param callable(): string $translate_remediation
	 */
	private static function diagnostic_result(
		string $status,
		string $code,
		string $english_message,
		callable $translate_message,
		string $english_remediation,
		callable $translate_remediation
	): ProviderDiagnosticResult {
		return new ProviderDiagnosticResult(
			$status,
			$code,
			self::safe_diagnostic_text( $english_message, $translate_message ),
			self::safe_diagnostic_text( $english_remediation, $translate_remediation )
		);
	}

	/**
	 * @param callable(): string $translate
	 */
	private static function safe_diagnostic_text( string $english, callable $translate ): string {
		if ( ! function_exists( '__' ) ) {
			return $english;
		}
		$translated = $translate();

		return FailureText::display( $translated, 512 ) === $translated ? $translated : $english;
	}

	private function worker_unavailable(): ProviderDiagnosticResult {
		return self::diagnostic_result(
			ProviderDiagnosticResult::FAILED,
			'local.deployment_worker.unavailable',
			'Booster could not inspect the sequential deployment worker safely.',
			static fn (): string => __( 'Booster could not inspect the sequential deployment worker safely.', 'ran-booster' ),
			'Check the Booster deployment schema and WordPress cron support, then run diagnostics again.',
			static fn (): string => __( 'Check the Booster deployment schema and WordPress cron support, then run diagnostics again.', 'ran-booster' )
		);
	}

	private function filesystem_failure(): ProviderDiagnosticResult {
		return self::diagnostic_result(
			ProviderDiagnosticResult::FAILED,
			'local.filesystem.unavailable',
			'WordPress temporary storage or the credential-file location did not complete a secure write test.',
			static fn (): string => __( 'WordPress temporary storage or the credential-file location did not complete a secure write test.', 'ran-booster' ),
			'Check directory ownership, write permissions and symbolic links, then run diagnostics again.',
			static fn (): string => __( 'Check directory ownership, write permissions and symbolic links, then run diagnostics again.', 'ran-booster' )
		);
	}

	private function destination_failure(): ProviderDiagnosticResult {
		return self::diagnostic_result(
			ProviderDiagnosticResult::FAILED,
			'local.destinations.unavailable',
			'The configured plugin or theme destination did not complete a secure write test.',
			static fn (): string => __( 'The configured plugin or theme destination did not complete a secure write test.', 'ran-booster' ),
			'Check both deployment destination directories and their write permissions, then run diagnostics again.',
			static fn (): string => __( 'Check both deployment destination directories and their write permissions, then run diagnostics again.', 'ran-booster' )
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

	protected function plugin_directory_ownership_mismatch(): ?bool {
		$plugin_directory = $this->plugin_directory();
		if ( '' === trim( $plugin_directory ) || 'Windows' === PHP_OS_FAMILY || ! function_exists( 'posix_geteuid' ) || ! is_dir( $plugin_directory ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable directories degrade to unknown ownership rather than emitting warnings.
		$stat = @stat( $plugin_directory );

		return is_array( $stat ) && isset( $stat['uid'] ) && is_int( $stat['uid'] ) ? posix_geteuid() !== $stat['uid'] : null;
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
