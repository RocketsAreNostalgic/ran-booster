<?php
/**
 * Bounded interactive and support-report troubleshooting orchestration.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Troubleshooting;

use Closure;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticBudgetExceeded;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;

/**
 * Runs bounded troubleshooting across Core and either all registered providers or one selected provider.
 */
final class TroubleshootingService {

	private const MAX_RESULTS         = 8;
	private const MAX_SWEEP_PROVIDERS = 32;
	private const MAX_SWEEP_CALLS     = 20;

	private const PARTIAL_PRIORITY = array(
		'local_incomplete'         => 0,
		'deadline_exhausted'       => 1,
		'remote_calls_exhausted'   => 2,
		'provider_unavailable'     => 3,
		'provider_results_invalid' => 4,
		'result_limit_exhausted'   => 5,
	);

	public function __construct(
		private readonly LocalTroubleshootingService $local,
		private readonly ProviderRegistry $providers,
		private readonly ?Closure $clock = null,
		private readonly ?SecretsFile $secrets = null,
		private readonly ?CoreSelfUpdateStatus $core_self_update = null,
		private readonly ?ActivityStore $activity = null,
		private readonly ?DiagnosticRunStore $retained_runs = null,
		private readonly ?SupportReport $support_report = null,
		private readonly ?InstallationFacts $installation_facts = null
	) {
	}

	/**
	 * Standing facts never enumerate credential documents or execute checks.
	 * @param array{message:?string} $github Who supplies GitHub, when not Booster.
	 * @param array<string,mixed> $storage
	 * @return array<string,mixed>
	 */
	public function installation_payload( array $github, array $storage ): array {
		$facts   = $this->installation_facts ?? new InstallationFacts( $this->providers, $this->core_self_update );
		$payload = array(
			'providers'              => array(),
			'provider_locator_hints' => array(),
			'credentials'            => array(),
			'selected_provider'      => '',
			'credential_id'          => '',
			'repository'             => '',
			'ran'                    => false,
			'results'                => array(),
			'partial'                => false,
			'partial_reason'         => null,
			'report'                 => '',
			'core_self_update'       => $facts->core(),
		);
		$payload = $this->with_installation_context( $payload, $github );
		unset( $payload['installation_details'][ __( 'Diagnostic Git provider', 'ran-booster' ) ] );
		$payload['environment']           = $facts->environment() + array(
			'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' => InstallationFacts::deployment_failure_emails_constant(),
		);
		$payload['booster']               = InstallationFacts::core_runtime_constants();
		$payload['storage']               = $storage;
		$payload['storage_location_kind'] = $facts->storage_location_kind();
		$recorded_schema                  = function_exists( 'get_option' ) ? get_option( Database::VERSION_OPTION, '' ) : '';
		$database_status                  = $this->local->database_installation_status( is_string( $recorded_schema ) ? $recorded_schema : null );
		if ( null !== $database_status ) {
			$payload['database'] = $database_status;
		}
		$package_inventory_status = $this->local->package_inventory_status();
		if ( null !== $package_inventory_status ) {
			$payload['package_inventory'] = $package_inventory_status;
		}
		$payload['components']           = $facts->components();
		$payload['components_truncated'] = $facts->components_truncated();
		return $payload;
	}

	/**
	 * @param array<string,mixed> $storage
	 * @return array{text:string,filename:string}
	 */
	public function generate_support_report( array $storage ): array {
		if ( null === $this->support_report ) {
			return array(
				'text'     => json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fixed local fallback must remain valid JSON.
					array(
						'schema_version'     => 2,
						'capture_started_at' => gmdate( 'c' ),
						'capture_ended_at'   => gmdate( 'c' ),
						'coverage'           => 'Unavailable',
						'observation'        => 'Support collection is unavailable. No diagnostics were run.',
						'sections'           => new \stdClass(),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
				),
				'filename' => 'ran-booster-support-' . gmdate( 'Ymd-His' ) . '.json',
			);
		}
		return $this->support_report->generate( $storage, $this->fresh_support_diagnostics() );
	}

	/**
	 * Report generation may make one bounded, credential-free diagnostic sweep.
	 * It has no Activity or retained-run side effects.
	 *
	 * @return array{state:string,local:list<array{status:string,code:string,message:string,remediation:string}>,providers:array<string,list<array{status:string,code:string,message:string,remediation:string}>>,provider_states:array<string,string>,omitted:int}
	 */
	private function fresh_support_diagnostics(): array {
		if ( ! $this->can_generate_active_support_diagnostics() ) {
			return array(
				'state'           => 'permission_skipped',
				'local'           => array(),
				'providers'       => array(),
				'provider_states' => array(),
				'omitted'         => 0,
			);
		}
		$started = $this->now();
		try {
			$local = $this->local->diagnose_for_support_report();
		} catch ( \Throwable $exception ) {
			BoosterLogger::log_exception(
				'local diagnostic operation failed',
				$exception,
				array(
					'step' => 'support_report_local_diagnostics',
				)
			);
			return array(
				'state'           => 'local_incomplete',
				'local'           => array(),
				'providers'       => array(),
				'provider_states' => array(),
				'omitted'         => 0,
			);
		}
		$local_results = array_map( static fn( ProviderDiagnosticResult $result ): array => $result->to_array(), $local['results'] );
		if ( $local['partial'] ) {
			return array(
				'state'           => 'local_incomplete',
				'local'           => $local_results,
				'providers'       => array(),
				'provider_states' => array(),
				'omitted'         => 0,
			);
		}
		$claims        = 0;
		$groups        = array();
		$states        = array();
		$metadata_rows = $this->providers->ordered_metadata();
		foreach ( array_slice( $metadata_rows, 0, 32 ) as $metadata ) {
			if ( $claims >= 20 || $this->now() - $started >= 20.0 ) {
				$groups[ $metadata->code->value ] = array();
				$states[ $metadata->code->value ] = $claims >= 20 ? 'remote_calls_exhausted' : 'deadline_exhausted';
				continue;
			}
			$request = null;
			try {
				$request = new ProviderDiagnosticRequest( null, null, min( ProviderDiagnosticRequest::MAX_REMOTE_CALLS, 20 - $claims ), min( ProviderDiagnosticRequest::MAX_SECONDS, max( 0.001, 20.0 - ( $this->now() - $started ) ) ), $this->clock );
				$results = $this->providers->get( $metadata->code )->get_provider_diagnostics()->diagnose( $request );
				$seen    = array();
				$valid   = array();
				foreach ( array_slice( $results, 0, self::MAX_RESULTS ) as $result ) {
					if ( ! $this->valid_provider_result( $result, $metadata->code, $seen ) ) {
						continue;
					}
					$seen[ $result->code ] = true;
					$valid[]               = $result;
				}
				$groups[ $metadata->code->value ] = array_map( static fn( ProviderDiagnosticResult $result ): array => $result->to_array(), $valid );
				$states[ $metadata->code->value ] = $this->now() - $started >= 20.0 || $request->remaining_seconds() <= 0.0 || 'deadline' === $request->get_exhaustion_reason() ? 'deadline_exhausted' : ( 'remote_calls' === $request->get_exhaustion_reason() ? 'remote_calls_exhausted' : ( count( $valid ) === count( $results ) && count( $results ) <= self::MAX_RESULTS ? 'included' : 'provider_results_invalid' ) );
			} catch ( ProviderDiagnosticBudgetExceeded $failure ) {
				$groups[ $metadata->code->value ] = array();
				$states[ $metadata->code->value ] = ProviderDiagnosticBudgetExceeded::DEADLINE === $failure->get_reason() ? 'deadline_exhausted' : 'remote_calls_exhausted';
			} catch ( \Throwable $exception ) {
				BoosterLogger::log_provider_failure(
					'provider diagnostic operation failed',
					$exception,
					array(
						'provider' => $metadata->code->value,
						'step'     => 'support_report_provider_diagnostics',
					)
				);
				$groups[ $metadata->code->value ] = array();
				$states[ $metadata->code->value ] = 'provider_unavailable';
			} finally {
				$claims += $request?->get_remote_calls() ?? 0;
			}
		}
		return array(
			'state'           => 'completed',
			'local'           => $local_results,
			'providers'       => $groups,
			'provider_states' => $states,
			'omitted'         => max( 0, count( $metadata_rows ) - 32 ),
		);
	}

	private function can_generate_active_support_diagnostics(): bool {
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		foreach ( array( 'manage_options', 'install_plugins', 'update_plugins', 'install_themes', 'update_themes' ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				return false;
			}
		}
		return true;
	}

	private function now(): float {
		return null === $this->clock ? hrtime( true ) / 1_000_000_000 : ( $this->clock )();
	}

	/**
	 * Build the read-only GET payload from provider metadata and safe credential labels.
	 *
	 * @return array{providers: array<string, string>, provider_locator_hints: array<string, string>, credentials: array<string, list<array{id: string, label: string}>>, selected_provider: string, credential_id: string, repository: string, ran: bool, results: list<array{status: string, code: string, message: string, remediation: string}>, partial: bool, partial_reason: string|null, report: string, core_self_update: array<string, mixed>, retention_available?: bool}
	 */
	public function form_payload(): array {
		$options = $this->provider_options();

		return $this->payload(
			1 === count( $options ) ? (string) array_key_first( $options ) : '',
			null,
			null,
			array(),
			null,
			false,
			$options
		);
	}

	/**
	 * Add one captured, passive installation snapshot to both display and support report.
	 *
	 * @param array{providers:array<string,string>,provider_locator_hints:array<string,string>,credentials:array<string,list<array{id:string,label:string}>>,selected_provider:string,credential_id:string,repository:string,ran:bool,results:list<array{status:string,code:string,message:string,remediation:string}>,partial:bool,partial_reason:?string,report:string,core_self_update:array<string,mixed>,retention_available?:bool} $payload
	 * @param array{message:?string}|null $github Who supplies GitHub, when not Booster.
	 * @return array{providers:array<string,string>,provider_locator_hints:array<string,string>,credentials:array<string,list<array{id:string,label:string}>>,selected_provider:string,credential_id:string,repository:string,ran:bool,results:list<array{status:string,code:string,message:string,remediation:string}>,partial:bool,partial_reason:?string,report:string,core_self_update:array<string,mixed>,installation_details:array<string,array<string,string>>,github_supplier:?string}
	 */
	public function with_installation_context( array $payload, ?array $github = null ): array {
		$selected    = $payload['selected_provider'];
		$sections    = array(
			__( 'Diagnostic Git provider', 'ran-booster' ) => array(
				__( 'Git provider', 'ran-booster' )      => $this->installation_value( $payload['providers'][ $selected ] ?? null, 'label' ),
				__( 'Git provider code', 'ran-booster' ) => $this->installation_value( $selected, 'slug' ),
			),
		);
		$core        = $payload['core_self_update'];
		$core_fields = array(
			'installed_version' => array( __( 'Installed version', 'ran-booster' ), 'version' ),
			'requested_mode'    => array( __( 'Requested mode', 'ran-booster' ), 'slug' ),
			'effective_mode'    => array( __( 'Effective mode', 'ran-booster' ), 'slug' ),
			'reason'            => array( __( 'Policy reason', 'ran-booster' ), 'slug' ),
			'updater_state'     => array( __( 'Updater state', 'ran-booster' ), 'slug' ),
			'updater_code'      => array( __( 'Updater code', 'ran-booster' ), 'slug' ),
			'offered_version'   => array( __( 'Offered version', 'ran-booster' ), 'version' ),
			'marker_version'    => array( __( 'Marker version', 'ran-booster' ), 'version' ),
			'marker_commit'     => array( __( 'Marker commit', 'ran-booster' ), 'commit' ),
		);
		foreach ( $core_fields as $key => $field ) {
			$sections[ __( 'Core updates', 'ran-booster' ) ][ $field[0] ] = $this->installation_value( $core[ $key ] ?? null, $field[1] );
		}
		foreach ( array(
			'last_check' => __( 'Last check (UTC)', 'ran-booster' ),
			'next_check' => __( 'Next check (UTC)', 'ran-booster' ),
		) as $key => $label ) {
			$timestamp = $core[ $key ] ?? null;
			$sections[ __( 'Core updates', 'ran-booster' ) ][ $label ] = is_int( $timestamp ) && $timestamp >= 0 && $timestamp <= 253402300799 ? gmdate( 'c', $timestamp ) : __( 'Unavailable', 'ran-booster' );
		}
		foreach ( array(
			'last_successful_check' => __( 'Last successful operator check (UTC)', 'ran-booster' ),
			'check_cooldown_until'  => __( 'Operator check cooldown until (UTC)', 'ran-booster' ),
		) as $key => $label ) {
			$timestamp = $core[ $key ] ?? null;
			$sections[ __( 'Core updates', 'ran-booster' ) ][ $label ] = is_int( $timestamp ) && $timestamp > 0 && $timestamp <= 253402300799 ? gmdate( 'c', $timestamp ) : __( 'Unavailable', 'ran-booster' );
		}
		$outcome = $core['last_check_outcome'] ?? null;
		$code    = $core['last_check_code'] ?? null;
		$sections[ __( 'Core updates', 'ran-booster' ) ][ __( 'Last operator check outcome', 'ran-booster' ) ] = is_string( $outcome ) && in_array( $outcome, array( 'success', 'failed', 'unknown', 'rejected', 'skipped' ), true ) ? $outcome : __( 'Unavailable', 'ran-booster' );
		$sections[ __( 'Core updates', 'ran-booster' ) ][ __( 'Last operator check code', 'ran-booster' ) ]    = is_string( $code ) && strlen( $code ) <= 64 && preg_match( '/\A[a-z]+(?:_[a-z]+)*\z/', $code ) === 1 ? $code : __( 'Unavailable', 'ran-booster' );
		$payload['installation_details'] = $sections;
		$payload['github_supplier']      = $github['message'] ?? null;
		$lines                           = array( 'Booster installation context', __( 'Local declarations only; these claims do not verify publisher identity or remote access.', 'ran-booster' ) );
		foreach ( $sections as $heading => $rows ) {
			$lines[] = '';
			$lines[] = $heading;
			foreach ( $rows as $label => $value ) {
				$lines[] = $label . ': ' . $value;
			}
		}
		$lines[]           = '';
		$lines[]           = __( 'Diagnostic checks', 'ran-booster' );
		$lines[]           = $payload['ran'] ? $this->report( $payload['results'], $payload['partial'], $payload['partial_reason'] ) : __( 'Not run', 'ran-booster' );
		$payload['report'] = implode( "\n", $lines );
		return $payload;
	}

	/**
	 * A declared technical identifier, shown only when it fits the fixed grammar for its field, otherwise `Unavailable`.
	 *
	 * These are Core or provider declared identifiers, not failure text, so they do not pass through FailureText.
	 * A token prefix, URL, path or long opaque run matches none of the grammars.
	 *
	 * @param 'label'|'slug'|'version'|'commit' $kind
	 */
	private function installation_value( mixed $value, string $kind ): string {
		$grammar = match ( $kind ) {
			// A display name or implementation id: words, digits, spaces and common name punctuation, with no long opaque run.
			'label' => '/\A(?=.{1,64}\z)(?!.*[A-Za-z0-9]{20})[A-Za-z0-9][A-Za-z0-9 .,()\'+\/-]*\z/',
			// A provider code, algorithm id or state: lowercase words joined by . _ / or -.
			'slug' => '/\A(?=.{1,96}\z)(?!.*(?:gh[pousr]_|github_pat_))(?!.*[a-z0-9]{33})[a-z][a-z0-9]*(?:[._\/-][a-z0-9]+)*\z/',
			// A version, the literal Unknown that Core reports when a package version cannot be read, or a Composer dev version.
			'version' => '/\A(?:Unknown|dev-[A-Za-z0-9._-]{1,60}|(?=.{1,64}\z)[0-9]+(?:\.(?:[0-9]+|x))*-dev|(?=.{1,64}\z)v?[0-9]+(?:\.[0-9]+){0,3}(?:-[0-9A-Za-z]+(?:\.[0-9A-Za-z]+)*)?(?:\+[0-9A-Za-z]+(?:\.[0-9A-Za-z]+)*)?)\z/',
			'commit' => '/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/',
		};

		return is_string( $value ) && 1 === preg_match( $grammar, $value ) ? $value : __( 'Unavailable', 'ran-booster' );
	}

	/**
	 * Run local checks and either all registered providers (when $provider is null/empty) or one selected provider.
	 *
	 * @return array{providers: array<string, string>, provider_locator_hints: array<string, string>, credentials: array<string, list<array{id: string, label: string}>>, selected_provider: string, credential_id: string, repository: string, ran: bool, results: list<array{status: string, code: string, message: string, remediation: string}>, partial: bool, partial_reason: string|null, report: string, core_self_update: array<string, mixed>, retention_available?: bool}
	 */
	public function diagnose( ?string $provider = null, ?string $credential_id = null, ?string $repository = null ): array {
		$normalized_provider = null === $provider ? '' : trim( $provider );
		$options             = $this->provider_options();
		if ( '' === $normalized_provider ) {
			if ( 1 === count( $options ) ) {
				$normalized_provider = (string) array_key_first( $options );
			} else {
				return $this->diagnose_all_providers( $options );
			}
		}

		$retention_scope = $this->retained_runs?->scope_key();
		$actor           = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$id              = $this->begin_diagnostic_activity( $normalized_provider, $actor );
		$implementation  = $this->resolve_implementation( $normalized_provider );
		$payload         = $this->run_diagnostics( $normalized_provider, $credential_id, $repository, $options );
		$completed       = microtime( true );
		if ( null !== $this->retained_runs && isset( $this->providers->metadata()[ $normalized_provider ] ) ) {
			$payload['retention_available'] = $this->retain_run(
				$normalized_provider,
				$implementation,
				$retention_scope,
				$completed,
				null !== $credential_id,
				null !== $repository,
				$payload['partial'],
				$payload['partial_reason'],
				$payload['results']
			);
		}
		$this->record_outcome( $id, $payload );
		return $payload;
	}

	/**
	 * Run Core local checks once and diagnose every registered provider within bounded time, remote-call, and per-provider result limits.
	 *
	 * @param array<string, string> $options
	 * @return array{providers: array<string, string>, provider_locator_hints: array<string, string>, credentials: array<string, list<array{id: string, label: string}>>, selected_provider: string, credential_id: string, repository: string, ran: bool, results: list<array{status: string, code: string, message: string, remediation: string}>, partial: bool, partial_reason: string|null, report: string, core_self_update: array<string, mixed>, retention_available?: bool}
	 */
	private function diagnose_all_providers( array $options ): array {
		$started         = $this->now();
		$retention_scope = $this->retained_runs?->scope_key();
		$actor           = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$local_payload   = $this->local->diagnose();
		$local_results   = $local_payload['results'];

		if ( $local_payload['partial'] ) {
			return $this->payload( '', null, null, $local_results, 'local_incomplete', true, $options );
		}
		if ( array() === $options ) {
			return $this->payload( '', null, null, $local_results, 'provider_unavailable', true, $options );
		}
		if ( $this->now() - $started >= ProviderDiagnosticRequest::MAX_SECONDS ) {
			return $this->payload( '', null, null, $local_results, 'deadline_exhausted', true, $options );
		}

		$combined_results    = $local_results;
		$overall_partial     = null;
		$retention_available = null !== $this->retained_runs ? true : null;
		$total_claims        = 0;
		$provider_codes      = array_keys( $options );
		foreach ( array_slice( $provider_codes, 0, self::MAX_SWEEP_PROVIDERS ) as $provider_code_value ) {
			$activity_id    = $this->begin_diagnostic_activity( $provider_code_value, $actor );
			$implementation = $this->resolve_implementation( $provider_code_value );

			$remaining_seconds = ProviderDiagnosticRequest::MAX_SECONDS - ( $this->now() - $started );
			if ( $remaining_seconds <= 0.0 ) {
				$provider_run = array(
					'provider_results'  => array(),
					'webhook_rejection' => null,
					'partial_reason'    => 'deadline_exhausted',
					'remote_calls'      => 0,
				);
			} elseif ( $total_claims >= self::MAX_SWEEP_CALLS ) {
				$provider_run = array(
					'provider_results'  => array(),
					'webhook_rejection' => null,
					'partial_reason'    => 'remote_calls_exhausted',
					'remote_calls'      => 0,
				);
			} else {
				$request      = new ProviderDiagnosticRequest(
					null,
					null,
					min( ProviderDiagnosticRequest::MAX_REMOTE_CALLS, self::MAX_SWEEP_CALLS - $total_claims ),
					$remaining_seconds,
					$this->clock
				);
				$provider_run = $this->run_provider_checks( $provider_code_value, $request, $local_results );
			}

			$total_claims        += $provider_run['remote_calls'];
			$provider_partial     = $provider_run['partial_reason'];
			$provider_all_results = array_merge( $local_results, $provider_run['provider_results'] );
			if ( null !== $provider_run['webhook_rejection'] ) {
				$provider_all_results[] = $provider_run['webhook_rejection'];
			}
			array_push( $combined_results, ...$provider_run['provider_results'] );
			if ( null !== $provider_run['webhook_rejection'] ) {
				$combined_results[] = $provider_run['webhook_rejection'];
			}
			if ( null !== $provider_partial ) {
				$overall_partial = $this->higher_priority( $overall_partial, $provider_partial );
			}

			$provider_display_rows = array_map(
				static fn ( ProviderDiagnosticResult $result ): array => $result->to_array(),
				$provider_all_results
			);
			if ( null !== $this->retained_runs && isset( $this->providers->metadata()[ $provider_code_value ] ) ) {
				$retained = $this->retain_run(
					$provider_code_value,
					$implementation,
					$retention_scope,
					microtime( true ),
					false,
					false,
					null !== $provider_partial,
					$provider_partial,
					array_slice( $provider_display_rows, 0, self::MAX_RESULTS )
				);
				if ( ! $retained ) {
					$retention_available = false;
				}
			}
			$this->record_outcome(
				$activity_id,
				array(
					'results'        => $provider_display_rows,
					'partial_reason' => $provider_partial,
				)
			);
		}

		if ( count( $provider_codes ) > self::MAX_SWEEP_PROVIDERS ) {
			$overall_partial = $this->higher_priority( $overall_partial, 'result_limit_exhausted' );
		}

		$payload = $this->payload( '', null, null, $combined_results, $overall_partial, true, $options );
		if ( null !== $retention_available ) {
			$payload['retention_available'] = $retention_available;
		}

		return $payload;
	}

	private function begin_diagnostic_activity( string $provider, int $actor ): ?int {
		if ( null === $this->activity ) {
			return null;
		}
		try {
			$resolved = $this->providers->metadata()[ ProviderCode::parse( $provider )->value ] ?? null;
		} catch ( \InvalidArgumentException ) {
			return null;
		}
		if ( null === $resolved ) {
			return null;
		}

		$code = $resolved->code->value;
		return $this->activity->begin(
			$code,
			new ActivityRequest( 'diagnostics.run' ),
			array(
				'subject_type'     => 'provider',
				'subject_identity' => $code,
				'adoption_token'   => null,
				'context'          => '',
				'purpose'          => null,
				'provenance'       => 'core',
				'actor'            => $actor,
			)
		);
	}

	private function resolve_implementation( string $provider ): ?string {
		if ( null === $this->retained_runs || ! isset( $this->providers->metadata()[ $provider ] ) ) {
			return null;
		}

		try {
			return ( $this->installation_facts ?? new InstallationFacts( $this->providers ) )->implementation( $provider );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * @param list<array{status: string, code: string, message: string, remediation: string}> $results
	 */
	private function retain_run(
		string $provider,
		?string $implementation,
		?string $retention_scope,
		float $completed_at,
		bool $credential_selected,
		bool $repository_selected,
		bool $partial,
		?string $partial_reason,
		array $results
	): bool {
		if ( null === $this->retained_runs || null === $implementation || null === $retention_scope ) {
			return false;
		}

		try {
			return $this->retained_runs->save(
				$provider,
				array(
					'completed_at'        => $completed_at,
					'implementation'      => $implementation,
					'credential_selected' => $credential_selected,
					'repository_selected' => $repository_selected,
					'partial'             => $partial,
					'partial_reason'      => $partial_reason,
					'results'             => SupportReport::safe_diagnostic_results( $results ),
				),
				$retention_scope
			);
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @param array{results: list<array{status: string}>, partial_reason: string|null} $payload */
	private function record_outcome( ?int $id, array $payload ): void {
		if ( null === $this->activity || null === $id ) {
			return;
		}
		$counts = array(
			'pass'           => 0,
			'warning'        => 0,
			'fail'           => 0,
			'not_configured' => 0,
		);
		foreach ( $payload['results'] as $result ) {
			if ( isset( $counts[ $result['status'] ] ) ) {
				++$counts[ $result['status'] ];
			}
		}
		$partial           = $payload['partial_reason'];
		[$status, $reason] = match ( true ) {
			null !== $partial => array( 'failed', 'diagnostics.partial' ),
			$counts['fail'] > 0 => array( 'failed', 'diagnostics.failed' ),
			$counts['warning'] > 0 => array( 'rejected', 'diagnostics.warning' ),
			$counts['not_configured'] > 0 => array( 'skipped', 'diagnostics.not_configured' ),
			default => array( 'succeeded', 'diagnostics.passed' ),
		};
		$this->activity->complete(
			$id,
			$status,
			$reason,
			'',
			'',
			array(
				'diagnostic_passed'         => $counts['pass'],
				'diagnostic_warning'        => $counts['warning'],
				'diagnostic_failed'         => $counts['fail'],
				'diagnostic_not_configured' => $counts['not_configured'],
				'partial_reason'            => $partial,
			)
		);
	}

	/**
	 * @param array<string, string>|null $options
	 * @return array{providers: array<string, string>, provider_locator_hints: array<string, string>, credentials: array<string, list<array{id: string, label: string}>>, selected_provider: string, credential_id: string, repository: string, ran: bool, results: list<array{status: string, code: string, message: string, remediation: string}>, partial: bool, partial_reason: string|null, report: string, core_self_update: array<string, mixed>, retention_available?: bool}
	 */
	private function run_diagnostics( string $provider, ?string $credential_id, ?string $repository, ?array $options = null ): array {
		$input_invalid = false;
		try {
			$request = new ProviderDiagnosticRequest(
				$credential_id,
				$repository,
				ProviderDiagnosticRequest::MAX_REMOTE_CALLS,
				ProviderDiagnosticRequest::MAX_SECONDS,
				$this->clock
			);
		} catch ( \Throwable ) {
			$request = new ProviderDiagnosticRequest( null, null, ProviderDiagnosticRequest::MAX_REMOTE_CALLS, ProviderDiagnosticRequest::MAX_SECONDS, $this->clock );

			$credential_id = null;
			$repository    = null;
			$input_invalid = true;
		}

		$options       = $options ?? $this->provider_options();
		$local_payload = $this->local->diagnose();
		$results       = $local_payload['results'];

		if ( $local_payload['partial'] ) {
			$safe_provider = isset( $options[ $provider ] ) ? $provider : '';

			return $this->payload( $safe_provider, $credential_id, $repository, $results, 'local_incomplete', true, $options );
		}

		if ( $request->remaining_seconds() <= 0.0 ) {
			$safe_provider = isset( $options[ $provider ] ) ? $provider : '';

			return $this->payload( $safe_provider, $credential_id, $repository, $results, 'deadline_exhausted', true, $options );
		}

		if ( $input_invalid ) {
			$safe_provider = isset( $options[ $provider ] ) ? $provider : '';

			return $this->payload( $safe_provider, null, null, $results, 'provider_results_invalid', true, $options );
		}

		$provider_run = $this->run_provider_checks( $provider, $request, $results );
		array_push( $results, ...$provider_run['provider_results'] );
		if ( null !== $provider_run['webhook_rejection'] ) {
			$results[] = $provider_run['webhook_rejection'];
		}

		return $this->payload(
			$provider_run['provider_code'] ?? '',
			$credential_id,
			$repository,
			$results,
			$provider_run['partial_reason'],
			true,
			$options
		);
	}

	/**
	 * Execute bounded checks for one registered provider against an already-validated request budget.
	 *
	 * @param list<ProviderDiagnosticResult> $local_results
	 * @return array{provider_code: ?string, provider_results: list<ProviderDiagnosticResult>, webhook_rejection: ?ProviderDiagnosticResult, partial_reason: ?string, remote_calls: int}
	 */
	private function run_provider_checks( string $provider, ProviderDiagnosticRequest $request, array $local_results ): array {
		try {
			$provider_code = ProviderCode::parse( $provider );
			$aggregate     = $this->providers->get( $provider_code );
		} catch ( \Throwable ) {
			return array(
				'provider_code'     => null,
				'provider_results'  => array(),
				'webhook_rejection' => null,
				'partial_reason'    => 'provider_unavailable',
				'remote_calls'      => $request->get_remote_calls(),
			);
		}

		try {
			$raw_provider_results = $aggregate->get_provider_diagnostics()->diagnose( $request );
		} catch ( ProviderDiagnosticBudgetExceeded $exception ) {
			$reason = ProviderDiagnosticBudgetExceeded::DEADLINE === $exception->get_reason()
				? 'deadline_exhausted'
				: 'remote_calls_exhausted';

			return array(
				'provider_code'     => $provider_code->value,
				'provider_results'  => array(),
				'webhook_rejection' => null,
				'partial_reason'    => $reason,
				'remote_calls'      => $request->get_remote_calls(),
			);
		} catch ( \Throwable $exception ) {
			BoosterLogger::log_provider_failure(
				'provider diagnostic operation failed',
				$exception,
				array(
					'provider' => $provider_code->value,
					'step'     => 'provider_diagnostics',
				)
			);

			return array(
				'provider_code'     => $provider_code->value,
				'provider_results'  => array(),
				'webhook_rejection' => null,
				'partial_reason'    => $this->budget_partial_reason( $request ) ?? 'provider_unavailable',
				'remote_calls'      => $request->get_remote_calls(),
			);
		}

		if ( $request->remaining_seconds() <= 0.0 ) {
			return array(
				'provider_code'     => $provider_code->value,
				'provider_results'  => array(),
				'webhook_rejection' => null,
				'partial_reason'    => 'deadline_exhausted',
				'remote_calls'      => $request->get_remote_calls(),
			);
		}

		$partial        = null;
		$budget_partial = $this->budget_partial_reason( $request );
		if ( null !== $budget_partial ) {
			$partial = $this->higher_priority( $partial, $budget_partial );
		}

		$remaining = max( 0, self::MAX_RESULTS - count( $local_results ) );
		if ( count( $raw_provider_results ) > $remaining ) {
			$partial = $this->higher_priority( $partial, 'result_limit_exhausted' );
		}

		$seen             = array_fill_keys(
			array_map( static fn( ProviderDiagnosticResult $result ): string => $result->code, $local_results ),
			true
		);
		$accepted_results = array();
		foreach ( $raw_provider_results as $result ) {
			if ( count( $accepted_results ) >= $remaining ) {
				break;
			}

			if ( ! $this->valid_provider_result( $result, $provider_code, $seen ) ) {
				$partial = $this->higher_priority( $partial, 'provider_results_invalid' );
				break;
			}
			$this->record_provider_failure( $result, $provider_code, 'provider_diagnostics' );

			$seen[ $result->code ] = true;
			$accepted_results[]    = $result;
		}

		if ( count( $accepted_results ) < $remaining
			&& $aggregate instanceof WebhookNormalizer
			&& ! in_array( $partial, array( 'provider_unavailable', 'provider_results_invalid' ), true )
		) {
			if ( $request->remaining_seconds() <= 0.0 ) {
				$partial = $this->higher_priority( $partial, 'deadline_exhausted' );
			} else {
				try {
					$readiness = $aggregate->diagnose_webhook_readiness();
					if ( $this->valid_provider_result( $readiness, $provider_code, $seen ) ) {
						$this->record_provider_failure( $readiness, $provider_code, 'provider_webhook_readiness' );
						$accepted_results[] = $readiness;
					} else {
						$partial = $this->higher_priority( $partial, 'provider_results_invalid' );
					}
				} catch ( \Throwable $exception ) {
					BoosterLogger::log_provider_failure(
						'provider diagnostic operation failed',
						$exception,
						array(
							'provider' => $provider_code->value,
							'step'     => 'provider_webhook_readiness',
						)
					);
					$partial = $this->higher_priority( $partial, 'provider_unavailable' );
				}
			}
		}

		if ( $request->remaining_seconds() <= 0.0 ) {
			$partial = $this->higher_priority( $partial, 'deadline_exhausted' );
		}

		// Surface any active local rejection for this provider outside MAX_RESULTS so it never crowds out diagnose_webhook_readiness().
		$webhook_rejection = $this->local->webhook_intake_rejection_result( $provider_code->value );

		return array(
			'provider_code'     => $provider_code->value,
			'provider_results'  => $accepted_results,
			'webhook_rejection' => $webhook_rejection,
			'partial_reason'    => $partial,
			'remote_calls'      => $request->get_remote_calls(),
		);
	}

	private function record_provider_failure( ProviderDiagnosticResult $result, ProviderCode $provider, string $step ): void {
		if ( null === $result->failure ) {
			return;
		}

		BoosterLogger::log_provider_failure(
			'provider diagnostic operation failed',
			$result->failure,
			array(
				'provider' => $provider->value,
				'step'     => $step,
			)
		);
	}

	/** @return array<string, string> */
	private function provider_options(): array {
		$options = array();

		foreach ( $this->providers->ordered_metadata() as $metadata ) {
			$options[ $metadata->code->value ] = $metadata->label;
		}

		return $options;
	}

	/** @return array<string, string> */
	private function provider_locator_hints(): array {
		$hints = array();
		foreach ( $this->providers->ordered_metadata() as $metadata ) {
			$hints[ $metadata->code->value ] = $metadata->admin->repository_locator_hint ?? '';
		}

		return $hints;
	}

	/**
	 * Return only the saved credential details that are safe to render in a form.
	 *
	 * Reading these labels lets an administrator select a credential without
	 * entering its internal identifier. Configuration and secret material never
	 * enter the troubleshooting payload.
	 *
	 * @param array<string, string> $providers
	 * @return array<string, list<array{id: string, label: string}>>
	 */
	private function credential_choices( array $providers ): array {
		$choices = array();

		foreach ( array_keys( $providers ) as $provider ) {
			$choices[ $provider ] = array();
			if ( null === $this->secrets ) {
				continue;
			}

			try {
				$profiles = $this->secrets->credential_profiles( $provider );
			} catch ( \Throwable ) {
				continue;
			}

			foreach ( $profiles as $profile ) {
				$id    = is_string( $profile['id'] ?? null ) ? $profile['id'] : '';
				$label = is_string( $profile['label'] ?? null ) ? $profile['label'] : '';
				if ( '' === $id || '' === $label ) {
					continue;
				}

				$choices[ $provider ][] = array(
					'id'    => $id,
					'label' => $label,
				);
			}
		}

		return $choices;
	}

	/** @param array<string, bool> $seen */
	private function valid_provider_result( mixed $result, ProviderCode $provider, array $seen ): bool {
		return $result instanceof ProviderDiagnosticResult
			&& str_starts_with( $result->code, $provider->value . '.' )
			&& ! isset( $seen[ $result->code ] );
	}

	private function higher_priority( ?string $current, string $candidate ): string {
		if ( null === $current ) {
			return $candidate;
		}

		return self::PARTIAL_PRIORITY[ $candidate ] < self::PARTIAL_PRIORITY[ $current ]
			? $candidate
			: $current;
	}

	private function budget_partial_reason( ProviderDiagnosticRequest $request ): ?string {
		return match ( $request->get_exhaustion_reason() ) {
			ProviderDiagnosticBudgetExceeded::DEADLINE     => 'deadline_exhausted',
			ProviderDiagnosticBudgetExceeded::REMOTE_CALLS => 'remote_calls_exhausted',
			default                                        => null,
		};
	}

	/**
	 * @param list<ProviderDiagnosticResult> $results
	 * @param array<string, string>           $providers
	 * @return array{providers: array<string, string>, provider_locator_hints: array<string, string>, credentials: array<string, list<array{id: string, label: string}>>, selected_provider: string, credential_id: string, repository: string, ran: bool, results: list<array{status: string, code: string, message: string, remediation: string}>, partial: bool, partial_reason: string|null, report: string, core_self_update: array<string, mixed>, retention_available?: bool}
	 */
	private function payload(
		string $provider,
		?string $credential_id,
		?string $repository,
		array $results,
		?string $partial_reason,
		bool $ran,
		array $providers
	): array {
		$display_results = array_map(
			static fn( ProviderDiagnosticResult $result ): array => $result->to_array(),
			$results
		);
		$partial         = null !== $partial_reason;

		return array(
			'providers'              => $providers,
			'provider_locator_hints' => $this->provider_locator_hints(),
			'credentials'            => $this->credential_choices( $providers ),
			'selected_provider'      => $provider,
			'credential_id'          => $credential_id ?? '',
			'repository'             => $repository ?? '',
			'ran'                    => $ran,
			'results'                => $display_results,
			'partial'                => $partial,
			'partial_reason'         => $partial_reason,
			'report'                 => $ran ? $this->report( $display_results, $partial, $partial_reason ) : '',

			'core_self_update'       => null === $this->core_self_update
				? array()

				: $this->core_self_update->diagnostics(),
		);
	}

	/**
	 * @param list<array{status: string, code: string, message: string, remediation: string}> $results
	 */
	private function report( array $results, bool $partial, ?string $partial_reason ): string {
		$lines = array(
			'Booster troubleshooting report',
			'Partial: ' . ( $partial ? 'yes' : 'no' ),
			'Partial reason: ' . ( $partial_reason ?? 'none' ),
		);

		foreach ( $results as $result ) {
			$lines[] = sprintf(
				'[%s] %s | %s | %s',
				$result['status'],
				$result['code'],
				$result['message'],
				$result['remediation']
			);
		}

		return implode( "\n", $lines );
	}
}
