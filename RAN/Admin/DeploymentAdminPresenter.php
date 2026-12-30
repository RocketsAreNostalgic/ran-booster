<?php
/**
 * Admin presenter for deployment notices, manual action outcomes, and Activity history rows.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\Component\AdminNotice;
use RAN\Deployment\{DeploymentAttempt, DeploymentAttemptRepository, DeploymentOutcome, DeploymentStorageFailure, PackageMutationGuard, RepositoryBranchCheckEvidenceStore};
use RAN\RepositoryProvider\{InvalidProviderCode, ProviderCode, ProviderFailure};
use RAN\Logging\BoosterLogger;
use RAN\Activity\ActivityStore;
use RAN\{Package, PackageSource};
use RAN\Storage\{PluginRepository, ThemeRepository};
use RAN\UpdaterSupport\V1\PluginFileIdentifier;
use RAN\WordPress\WordPressUpdaterLock;
use Throwable;

/** @internal Core deployment activity and failure-notice presenter. */
final class DeploymentAdminPresenter {

	public const USER_META_KEY = '_ran_booster_background_failure_notice_fingerprint';
	/** Filter token for Core site-level system activity; colon syntax cannot collide with any ProviderCode. */
	public const CORE_SYSTEM_PROVIDER_FILTER = 'system:core';
	/** Failed branch outcomes whose copy refines from retained Core Activity facts (#853, #854, #2045). */
	private const REFINED_OUTCOMES = array(
		DeploymentOutcome::CODE_POLICY_BLOCKED,
		DeploymentOutcome::CODE_PREFLIGHT_FAILED,
		DeploymentOutcome::CODE_UPGRADER_FAILED,
		DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
	);
	private bool $rendered         = false;

	public function __construct(
		private ?BackgroundDeploymentFailureMonitor $monitor = null,
		private ?DeploymentAttemptRepository $attempts = null,
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null,
		private ?ActivityStore $activity_store = null,
		private ?ProviderTabLinks $links = null
	) {
	}

	public function should_render(): bool {
		if ( ! current_user_can( 'manage_options' ) || null === $this->monitor ) {
			return false;
		}
		$fingerprint = $this->monitor->fingerprint();
		$user_id     = get_current_user_id();

		return null !== $fingerprint && $user_id > 0
			&& ! hash_equals( $fingerprint, (string) get_user_meta( $user_id, self::USER_META_KEY, true ) );
	}

	/** Whether the rendered background failure notice includes a live rate-limit retry time needing the `<time>` upgrade script (#853). */
	public function shows_rate_limit_retry_time(): bool {
		$primary = $this->monitor?->failures()[0] ?? null;
		if ( null === $primary || 'running' === $primary['state'] || DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED !== $primary['outcome_code'] ) {
			return false;
		}

		return null !== DeploymentOutcome::rate_limit_facts(
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			$this->retained_branch_facts( (string) $primary['correlation_id'], (int) $primary['attempt_id'] )
		);
	}

	public function render(): void {
		if ( $this->rendered || ! $this->should_render() ) {
			return;
		}
		$this->rendered = true;
		$failures       = $this->monitor?->failures() ?? array();
		$fingerprint    = $this->monitor?->fingerprint() ?? '';
		$state          = wp_create_nonce( DeploymentAdminController::NONCE_ACTION . ':' . $fingerprint );
		$primary        = $failures[0];
		$count          = count( $failures );
		$summary        = sprintf(
			/* translators: %d is the number of managed packages with a current update failure or stuck run. */
			_n( '%d managed package needs attention.', '%d managed packages need attention.', $count, 'ran-booster' ),
			$count
		);
		$show_credential = is_string( $primary['credential_id'] )
			&& '' !== $primary['credential_id']
			&& ! PackageMutationGuard::file_mods_disabled()
			&& \RAN\Secrets\CredentialAuthority::held();
		$detail_html     = 'running' === $primary['state']
			? esc_html__( 'Still running. Review it in Activity.', 'ran-booster' )
			: DeploymentOutcomeMessage::for_code_html( (string) $primary['outcome_code'], $this->retained_branch_facts( (string) $primary['correlation_id'], (int) $primary['attempt_id'] ), (string) $primary['provider_label'] );
		$actions         = '<a class="' . esc_attr( ButtonClasses::for( 'neutral', 'solid', true, true ) . ' ran-wp-ui-notice__action-button' ) . '" href="' . esc_url( $this->activity_url( $primary ) ) . '">' . esc_html__( 'Review deployment', 'ran-booster' ) . '</a>';
		if ( $show_credential ) {
			$actions .= '<a class="' . esc_attr( ButtonClasses::for( 'neutral', 'outline', true, true ) . ' ran-wp-ui-notice__action-button' ) . '" href="' . esc_url( $this->credential_url( $primary ) ) . '">' . esc_html__( 'Replace credential', 'ran-booster' ) . '</a>';
		}
		AdminNotice::print(
			'error',
			'<p>' . esc_html( $summary ) . ' ' . esc_html( (string) $primary['package_slug'] . ' (' . (string) $primary['provider_label'] . '): ' ) . wp_kses_post( $detail_html ) . '</p>',
			array(
				'title'          => __( 'RAN Booster update failed', 'ran-booster' ),
				'actions'        => $actions,
				'inline'         => false,
				'dismissible'    => true,
				'dismiss_button' => true,
				'global'         => true,
				'attributes'     => array(
					'data-ran-booster-background-failure-notice' => true,
					'data-ran-booster-notice-preference' => 'failure',
					'data-ran-booster-notice-state'      => $state,
				),
			)
		);
	}

	/**
	 * @param string|null $explanation_html Escaped copy that replaces the outcome's own explanation.
	 * @return array{message: array<string, string>, context: array<string, string>}|null
	 */
	public function deployment_failure( mixed $outcome_code, mixed $reference, string $operation, ?string $explanation_html = null ): ?array {

		if ( ! is_string( $outcome_code ) || ! is_string( $reference ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $reference ) ) {
			return null;
		}
		status_header( 400 );
		$provider_label = '';
		$facts          = null === $explanation_html ? $this->retained_branch_facts( $reference, operation: $operation, provider_label: $provider_label ) : null;
		$outcome_html   = $explanation_html ?? DeploymentOutcomeMessage::for_code_html( $outcome_code, $facts, $provider_label );
		$activity_url   = current_user_can( 'manage_options' ) ? AdminRoutes::activity_id_url( $reference ) : null;
		if ( null !== $activity_url ) {
			/* translators: 1: safe deployment result, 2: activity page URL, 3: activity ID. */
			$message = sprintf( __( '%1$s <a href="%2$s">Activity ID</a>: <code>%3$s</code>.', 'ran-booster' ), $outcome_html, esc_url( $activity_url ), esc_html( $reference ) );
		} else {
			/* translators: 1: safe deployment result, 2: activity ID. */
			$message = sprintf( __( '%1$s Activity ID: <code>%2$s</code>.', 'ran-booster' ), $outcome_html, esc_html( $reference ) );
		}

		return $this->outcome( 'error', 'ran_booster_deployment_failed', $message, $reference, $operation, $outcome_code );
	}

	/** @param array<string,mixed>|null $record Already-read Activity row.
	 * @param array<string,mixed>|null $attempt_data Already-read attempt. */
	private function retained_branch_facts( string $correlation, ?int $attempt_id = null, ?string $operation = null, ?array $record = null, ?array $attempt_data = null, string &$provider_label = '' ): ?string {
		try {
			if ( null === $record ) {
				$page = $this->activity_store?->activity_history( array( 'correlation' => $correlation ), limit: 2 );
				if ( null === $page || ! $page['available'] || 1 !== count( $page['records'] ) ) {
					return null;
				}
				$record = $page['records'][0];
			}
			$encoded = $this->branch_facts( $record, $correlation, $attempt_id );
			$facts   = null === $encoded ? null : json_decode( $encoded, true );
			if ( ! is_array( $facts ) || ( null !== $operation && ( ( $record['operation'] ?? '' ) . '-' . ( $record['subject_type'] ?? '' ) !== $operation || 'manual' !== ( $facts['deployment_source'] ?? null ) ) ) ) {
				return null;
			}
			if ( null !== $attempt_id ) {
				$data = $attempt_data ?? $this->attempts?->find_exact( $attempt_id )?->safe_data();
				if ( null === $data || $data['correlation_id'] !== $correlation || 'failed' !== $data['state']
					|| ! in_array( $data['outcome_code'], self::REFINED_OUTCOMES, true )
					|| ( $record['reason'] ?? null ) !== $data['outcome_code']
					|| null !== $data['mutation_started_at'] || 'branch' !== $data['package_source'] || ( $record['operation'] ?? null ) !== $data['operation']
					|| ( $record['subject_type'] ?? null ) !== $data['package_type'] || ( $facts['deployment_source'] ?? null ) !== $data['source'] ) {
					return null;
				}
			}
			$provider_label = $this->provider_label( (string) ( $record['provider'] ?? '' ), array() );
			return $encoded;
		} catch ( Throwable ) {
			return null; // Missing or unreadable retained evidence keeps the generic explanation.
		}
	}

	/** @param array<string,int|string|null> $record */
	private function branch_facts( array $record, string $correlation, ?int $attempt_id = null ): ?string {
		$encoded = $record['facts'] ?? null;
		$facts   = is_string( $encoded ) && strlen( $encoded ) <= 4096 ? json_decode( $encoded, true ) : null;
		return 'core' === ( $record['provenance'] ?? null ) && in_array( $record['operation'] ?? null, array( 'install', 'update' ), true )
			&& in_array( $record['subject_type'] ?? null, array( 'plugin', 'theme' ), true )
			&& 'failed' === ( $record['status'] ?? null ) && in_array( $record['reason'] ?? null, self::REFINED_OUTCOMES, true )
			&& 1 === preg_match( '/\A[a-f0-9]{32}\z/', $correlation ) && ( $record['correlation'] ?? null ) === $correlation
			&& is_array( $facts ) && is_int( $facts['deployment_attempt_id'] ?? null ) && $facts['deployment_attempt_id'] > 0
			&& ( null === $attempt_id || $facts['deployment_attempt_id'] === $attempt_id ) ? $encoded : null;
	}

	/**
	 * Extract bounded Core-provenance Activity facts JSON for a failed or needs_attention branch attempt detail view.
	 *
	 * @param array<string, mixed> $record Activity row.
	 */
	private function detail_facts( array $record, string $correlation, int $attempt_id ): ?string {
		if ( 'core' !== ( $record['provenance'] ?? null )
			|| ! in_array( $record['operation'] ?? null, array( 'install', 'update' ), true )
			|| ! in_array( $record['subject_type'] ?? null, array( 'plugin', 'theme' ), true )
			|| ! is_string( $record['correlation'] ?? null )
			|| ! hash_equals( $record['correlation'], $correlation ) ) {
			return null;
		}
		$encoded = $record['facts'] ?? null;
		if ( ! is_string( $encoded ) || strlen( $encoded ) > 4096 ) {
			return null;
		}
		$facts = json_decode( $encoded, true );
		if ( ! is_array( $facts ) || ( $facts['deployment_attempt_id'] ?? null ) !== $attempt_id ) {
			return null;
		}
		$status = $record['status'] ?? null;
		$state  = $facts['deployment_state'] ?? null;
		if ( ! ( ( 'failed' === $status && ( null === $state || 'failed' === $state ) )
			|| ( 'incomplete' === $status && 'needs_attention' === $state ) ) ) {
			return null;
		}

		return $encoded;
	}

	/** @param array<string,mixed> $record Activity row. */
	private function source_reference( array $record ): ?string {
		$facts = is_string( $record['facts'] ?? null ) && strlen( $record['facts'] ) <= 4096 ? json_decode( $record['facts'], true ) : null;
		return 'core' === ( $record['provenance'] ?? null )
			&& in_array( $record['status'] ?? null, array( 'failed', 'rejected' ), true )
			&& in_array( $record['operation'] ?? null, array( 'install', 'update', 'credential.validate' ), true )
			&& is_array( $facts ) ? ProviderFailure::normalize_source_code( $facts['source_code'] ?? null ) : null;
	}

	/** @param array<string,string> $labels */
	private function provider_label( string $provider, array $labels ): string {
		if ( isset( $labels[ $provider ] ) ) {
			return $labels[ $provider ];
		}
		if ( 'gh' === $provider ) {
			return __( 'GitHub', 'ran-booster' );
		}
		foreach ( \RAN\Booster::extension_declarations( false ) as $extension ) {
			if ( ( $extension['provider_code'] ?? null ) === $provider
				&& is_string( $extension['name'] ?? null )
				&& '' !== $extension['name'] ) {
				return $extension['name'];
			}
		}

		return $provider;
	}

	/** @return array{message: array<string, string>, context: array<string, string>}|null */
	public function active_deployment( DeploymentStorageFailure $failure, string $operation ): ?array {
		$attempt = $failure->get_active_attempt();
		if ( null === $attempt ) {
			return null;
		}
		$reference    = (string) $attempt['correlation_id'];
		$state        = (string) $attempt['state'];
		$package_type = (string) $attempt['package_type'];
		$package_slug = (string) $attempt['package_slug'];
		$activity_url = AdminRoutes::admin_url() . '?page=ran-booster&tab=troubleshooting&panel=activity'
			. '&attempt=' . rawurlencode( (string) $attempt['id'] ) . '&reference=' . rawurlencode( $reference );
		if ( $failure->is_left_running() ) {
			/* translators: 1: activity ID, 2: activity record link. */
			$message = sprintf( __( 'Deployment attempt left running. Activity ID: <code>%1$s</code>. <a href="%2$s">Reconcile it in Recent Activity</a>.', 'ran-booster' ), $reference, esc_url( $activity_url ) );
			status_header( 409 );

			return $this->outcome( 'error', 'ran_booster_deployment_left_running', $message, $reference, $operation );
		}
		if ( 'needs_attention' === $state ) {
			/* translators: 1: package type, 2: package slug, 3: activity record link. */
			$message = sprintf( __( 'Booster could not confirm how an earlier deployment of the %1$s %2$s ended, so it has paused retries. No deployment is currently running. <a href="%3$s">Check the package and allow another attempt</a>.', 'ran-booster' ), esc_html( $package_type ), esc_html( $package_slug ), esc_url( $activity_url ) );
		} else {
			/* translators: 1: package type, 2: package slug, 3: deployment state, 4: activity record link. */
			$message = sprintf( __( 'Booster is already tracking the %1$s %2$s in state %3$s. <a href="%4$s">Review this deployment activity record</a> before trying again.', 'ran-booster' ), esc_html( $package_type ), esc_html( $package_slug ), esc_html( $state ), esc_url( $activity_url ) );
		}
		status_header( 409 );

		return $this->outcome( 'needs_attention' === $state ? 'error' : 'info', 'ran_booster_deployment_active', $message, $reference, $operation );
	}

	/**
	 * @param array<string, string> $provider_labels
	 * @return array<string, mixed>
	 */
	public function activity( array $provider_labels = array() ): array {
		$mode                   = 'list';
		$items                  = array();
		$unavailable            = null === $this->attempts;
		$has_cursor             = false;
		$next_cursor            = null;
		$activity_filter_key    = null;
		$later_verified_attempt = null;
		$package_settings_urls  = array();
		$package_display_names  = array();
		$package_labels         = array();
		$filter_options         = array(
			'providers' => array(),
			'packages'  => array(),
		);
		$filter_state           = array(
			'provider'    => '',
			'package'     => '',
			'activity_id' => '',
		);
		$filter_notice          = null;
		$base                   = compact( 'mode', 'items', 'unavailable', 'has_cursor', 'next_cursor', 'activity_filter_key', 'later_verified_attempt', 'package_settings_urls', 'package_display_names', 'package_labels', 'filter_options', 'filter_state', 'filter_notice' );
		$has_attempt            = $this->query_has_key( 'attempt' );
		$has_ref                = $this->query_has_key( 'reference' );
		$base['mode']           = $has_attempt || $has_ref ? 'detail' : 'list';

		$base['failure_reference_label'] = __( 'Failure reference', 'ran-booster' );
		if ( null === $this->attempts ) {
			return $base;
		}
		$inventory                     = $this->package_activity_inventory();
		$base['package_settings_urls'] = $inventory['urls'];
		$base['package_display_names'] = $inventory['names'];
		$base['package_labels']        = $inventory['labels'];
		$attempt                       = $this->query_value( 'attempt' );
		$attempt_id                    = null === $attempt ? null : self::positive_integer( $attempt );
		$reference                     = $this->query_value( 'reference' );
		$reference                     = null !== $reference && 1 === preg_match( '/^[a-f0-9]{32}$/D', $reference ) ? $reference : null;
		if ( $has_attempt || $has_ref ) {
			if ( null === $attempt_id || null === $reference ) {
				return $base;
			}
			try {
				$detail         = $this->attempts->find_exact( $attempt_id );
				$base['detail'] = null !== $detail && hash_equals( $detail->get_correlation_id(), $reference ) ? $detail : null;
				if ( null !== $base['detail'] ) {
					try {
						$page = $this->activity_store?->activity_history( array( 'correlation' => $reference ), limit: 2 );
					} catch ( Throwable ) {
						$page = null;
					}
					$data                     = $base['detail']->safe_data();
					$activity_record          = null !== $page && $page['available'] && 1 === count( $page['records'] ) ? $page['records'][0] : null;
					$base['outcome_facts']    = null !== $activity_record && in_array( $data['outcome_code'], self::REFINED_OUTCOMES, true ) ? $this->retained_branch_facts( $reference, $attempt_id, record: $activity_record, attempt_data: $data ) : null;
					$base['cause']            = null !== $activity_record ? ActivityStore::branch_cause( $activity_record, $data['outcome_code'] ) : null;
					$base['facts']            = null !== $activity_record ? $this->detail_facts( $activity_record, $reference, $attempt_id ) : null;
					$base['source_reference'] = null !== $activity_record ? $this->source_reference( $activity_record ) : null;
					$base['source_label']     = $this->provider_label( $data['provider'], $provider_labels );
					$base['lock_owner']       = $this->attempt_lock_owner( $base['detail']->get_id() );
				} else {
					$retained = $this->retained_activity_detail( $attempt_id, $reference, $provider_labels );
					if ( true === ( $retained['unavailable'] ?? false ) ) {
						$base['unavailable'] = true;
					} elseif ( is_array( $retained ) && isset( $retained['item'] ) ) {
						$base['detail_record']    = $retained['item'];
						$base['outcome_facts']    = $retained['outcome_facts'];
						$base['cause']            = $retained['cause'];
						$base['facts']            = $retained['facts'];
						$base['source_reference'] = $retained['source_reference'];
						$base['source_label']     = $retained['source_label'];
					}
				}
				if ( null !== $base['detail'] && 'restoration_uncertain' === $base['detail']->get_outcome()?->get_code() ) {
					$data    = $base['detail']->safe_data();
					$summary = $this->attempts->package_activity_summary( (string) $data['package_type'], (string) $data['package_slug'], $base['detail']->get_request()->adoption_token );
					if ( null !== $summary['last_successful'] && $summary['last_successful']->get_id() > $base['detail']->get_id() ) {
						$base['later_verified_attempt'] = $summary['last_successful'];
					}
				}
			} catch ( Throwable $failure ) {
				$this->log_read_failure( 'deployment activity detail unavailable', $failure, 'deployment_activity_detail' );
				$base['unavailable'] = true;
			}

			return $base;
		}
		return $this->shared_history( $base, $provider_labels );
	}

	/**
	 * Build a read-only detail projection from retained Activity when the attempt journal row has been pruned.
	 *
	 * @param array<string, string> $provider_labels
	 * @return array{unavailable: true}|array{item: array<string, int|string|null>, outcome_facts: ?string, cause: array{kind: 'outcome'|'code', code: string}|null, facts: ?string, source_reference: ?string, source_label: string}|null
	 */
	private function retained_activity_detail( int $attempt_id, string $reference, array $provider_labels ): ?array {
		if ( null === $this->activity_store ) {
			return null;
		}
		try {
			$page = $this->activity_store->activity_history( array( 'correlation' => $reference ), limit: 2 );
		} catch ( Throwable $failure ) {
			$this->log_read_failure( 'deployment activity detail unavailable', $failure, 'deployment_activity_detail' );
			return array( 'unavailable' => true );
		}
		if ( ! $page['available'] ) {
			return array( 'unavailable' => true );
		}
		if ( 1 !== count( $page['records'] ) ) {
			return null;
		}
		$record = $page['records'][0];
		if ( ! is_string( $record['correlation'] ?? null ) || ! hash_equals( $record['correlation'], $reference ) ) {
			return null;
		}
		$decoded = is_string( $record['facts'] ?? null ) ? json_decode( $record['facts'], true ) : null;
		$facts   = is_array( $decoded ) ? $decoded : array();
		if ( ( $facts['deployment_attempt_id'] ?? null ) !== $attempt_id ) {
			return null;
		}
		$state       = in_array( $facts['deployment_state'] ?? null, array( 'queued', 'running', 'succeeded', 'failed', 'needs_attention' ), true ) ? (string) $facts['deployment_state'] : (string) ( $record['status'] ?? '' );
		$outcome     = is_string( $facts['deployment_outcome'] ?? null ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $facts['deployment_outcome'] ) ? $facts['deployment_outcome'] : ( is_string( $record['reason'] ?? null ) && '' !== $record['reason'] ? $record['reason'] : null );
		$source      = in_array( $facts['deployment_source'] ?? null, array( 'manual', 'webhook' ), true ) ? (string) $facts['deployment_source'] : '';
		$slug        = is_string( $facts['deployment_package_slug'] ?? null ) && '' !== $facts['deployment_package_slug'] && strlen( $facts['deployment_package_slug'] ) <= 191 && 1 === preg_match( '//u', $facts['deployment_package_slug'] ) && ! preg_match( '/[\x00-\x1F\x7F]/', $facts['deployment_package_slug'] ) ? $facts['deployment_package_slug'] : (string) ( $record['subject_identity'] ?? '' );
		$requested   = is_string( $facts['deployment_requested_ref'] ?? null ) && strlen( $facts['deployment_requested_ref'] ) <= 255 && 1 === preg_match( '//u', $facts['deployment_requested_ref'] ) && ! preg_match( '/[\x00-\x1F\x7F]/', $facts['deployment_requested_ref'] ) ? $facts['deployment_requested_ref'] : '';
		$resolved    = is_string( $facts['deployment_resolved_ref'] ?? null ) && strlen( $facts['deployment_resolved_ref'] ) <= 191 && 1 === preg_match( '//u', $facts['deployment_resolved_ref'] ) && ! preg_match( '/[\x00-\x1F\x7F]/', $facts['deployment_resolved_ref'] ) ? $facts['deployment_resolved_ref'] : null;
		$mutation    = is_string( $facts['deployment_mutation_started_at'] ?? null ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $facts['deployment_mutation_started_at'] ) ? $facts['deployment_mutation_started_at'] : null;
		$finished    = is_string( $facts['deployment_finished_at'] ?? null ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $facts['deployment_finished_at'] ) ? $facts['deployment_finished_at'] : ( is_string( $record['completed_at'] ?? null ) ? $record['completed_at'] : null );
		$resolved_at = is_string( $facts['deployment_resolved_at'] ?? null ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $facts['deployment_resolved_at'] ) ? $facts['deployment_resolved_at'] : null;
		$resolved_by = is_int( $facts['deployment_resolved_by'] ?? null ) && $facts['deployment_resolved_by'] > 0 ? $facts['deployment_resolved_by'] : null;
		$provider    = (string) ( $record['provider'] ?? '' );

		return array(
			'item'             => array(
				'id'                  => $attempt_id,
				'correlation_id'      => $reference,
				'state'               => DeploymentOutcome::display_state( $state, $outcome ),
				'source'              => $source,
				'delivery_id'         => null,
				'package_type'        => (string) ( $record['subject_type'] ?? '' ),
				'package_slug'        => $slug,
				'provider'            => $provider,
				'requested_ref'       => $requested,
				'resolved_ref'        => $resolved,
				'mutation_started_at' => $mutation,
				'finished_at'         => $finished,
				'outcome_code'        => $outcome,
				'resolved_at'         => $resolved_at,
				'resolved_by'         => $resolved_by,
			),
			'outcome_facts'    => in_array( $outcome, self::REFINED_OUTCOMES, true ) ? $this->branch_facts( $record, $reference, $attempt_id ) : null,
			'cause'            => ActivityStore::branch_cause( $record, $outcome ),
			'facts'            => $this->detail_facts( $record, $reference, $attempt_id ),
			'source_reference' => $this->source_reference( $record ),
			'source_label'     => $this->provider_label( $provider, $provider_labels ),
		);
	}

	/**
	 * The lock this attempt still holds, for the same operator the release route accepts. The record must name this
	 * attempt and the current lock row, so a later holder or a foreign lock is never offered (#1333).
	 *
	 * @return array{token: string, operation: string, started_at: int}|null
	 */
	private function attempt_lock_owner( int $attempt_id ): ?array {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' ) ) {
			return null;
		}
		try {
			return ( new WordPressUpdaterLock() )->recorded_attempt_owner( $attempt_id );
		} catch ( Throwable ) {
			return null; // An unreadable lock offers no release.
		}
	}

	/**
	 * @param array<string, mixed> $base
	 * @param array<string, string> $provider_labels
	 * @return array<string, mixed>
	 */
	private function shared_history( array $base, array $provider_labels ): array {
		$base['has_cursor'] = $this->query_has_key( 'before' );
		$base['items']      = array();
		try {
			$choices = $this->activity_store?->activity_filter_choices();
			if ( null === $choices || ! $choices['available'] ) {
				throw new \RuntimeException( 'Activity storage is unavailable.' );
			}
			$selection              = $this->activity_filter_selection( $choices['providers'], $choices['packages'], $provider_labels, $base['package_labels'] );
			$base['filters']        = $selection['filters'];
			$base['filter_options'] = $selection['options'];
			$base['filter_state']   = $selection['state'];
			$base['filter_notice']  = $selection['notice'];
			if ( $selection['reset_cursor'] ) {
				$base['has_cursor'] = false;
			}
			ksort( $base['filters'], SORT_STRING );
			$filter_key                  = hash( 'sha256', http_build_query( $base['filters'], '', '&', PHP_QUERY_RFC3986 ) );
			$base['activity_filter_key'] = $filter_key;
			$cursor                      = null;
			if ( $base['has_cursor'] ) {
				$raw    = $this->query_value( 'before' );
				$parsed = null === $raw ? null : self::parse_activity_cursor( $raw );
				if ( null === $parsed ) {
					throw new \InvalidArgumentException( 'Invalid activity cursor.' );
				}
				$cursor = array(
					'time'   => $parsed['time'],
					'source' => $parsed['source'],
					'id'     => $parsed['id'],
				);
				if ( ! hash_equals( $filter_key, $parsed['filter_key'] ) ) {
					$cursor             = null;
					$base['has_cursor'] = false;
				}
			}
			$page = $this->activity_store->activity_history( $base['filters'], $cursor, 26 );
			if ( ! $page['available'] || null === $this->attempts ) {
				throw new \RuntimeException( 'Activity storage is unavailable.' );
			}
			$rows = array();
			foreach ( $page['records'] as $record ) {
				$facts       = is_string( $record['facts'] ?? null ) ? json_decode( $record['facts'], true ) : null;
				$attempt_id  = is_array( $facts ) && is_int( $facts['deployment_attempt_id'] ?? null ) ? $facts['deployment_attempt_id'] : null;
				$state       = is_array( $facts ) && in_array( $facts['deployment_state'] ?? null, array( 'queued', 'running', 'succeeded', 'failed', 'needs_attention' ), true ) ? $facts['deployment_state'] : $record['status'];
				$source      = is_array( $facts ) && in_array( $facts['deployment_source'] ?? null, array( 'manual', 'webhook' ), true ) ? $facts['deployment_source'] : null;
				$slug        = is_array( $facts ) && is_string( $facts['deployment_package_slug'] ?? null ) && '' !== $facts['deployment_package_slug'] && strlen( $facts['deployment_package_slug'] ) <= 191 && 1 === preg_match( '//u', $facts['deployment_package_slug'] ) && ! preg_match( '/[\x00-\x1F\x7F]/', $facts['deployment_package_slug'] ) ? $facts['deployment_package_slug'] : $record['subject_identity'];
				$requested   = is_array( $facts ) && is_string( $facts['deployment_requested_ref'] ?? null ) && strlen( $facts['deployment_requested_ref'] ) <= 255 && 1 === preg_match( '//u', $facts['deployment_requested_ref'] ) && ! preg_match( '/[\x00-\x1F\x7F]/', $facts['deployment_requested_ref'] ) ? $facts['deployment_requested_ref'] : null;
				$resolved    = is_array( $facts ) && is_string( $facts['deployment_resolved_ref'] ?? null ) && strlen( $facts['deployment_resolved_ref'] ) <= 191 && 1 === preg_match( '//u', $facts['deployment_resolved_ref'] ) && ! preg_match( '/[\x00-\x1F\x7F]/', $facts['deployment_resolved_ref'] ) ? $facts['deployment_resolved_ref'] : null;
				$mutation    = is_array( $facts ) && is_string( $facts['deployment_mutation_started_at'] ?? null ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $facts['deployment_mutation_started_at'] ) ? $facts['deployment_mutation_started_at'] : null;
				$outcome     = is_array( $facts ) && is_string( $facts['deployment_outcome'] ?? null ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $facts['deployment_outcome'] ) ? $facts['deployment_outcome'] : ( $record['reason'] ?? null );
				$state       = DeploymentOutcome::display_state( (string) $state, is_string( $outcome ) ? $outcome : null );
				$completed   = null === $attempt_id && 'incomplete' === $state ? null : ( $record['completed_at'] ?? null );
				$finished    = is_array( $facts ) && is_string( $facts['deployment_finished_at'] ?? null ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $facts['deployment_finished_at'] ) ? $facts['deployment_finished_at'] : $completed;
				$resolved_at = is_array( $facts ) && is_string( $facts['deployment_resolved_at'] ?? null ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $facts['deployment_resolved_at'] ) ? $facts['deployment_resolved_at'] : null;
				$resolved_by = is_array( $facts ) && is_int( $facts['deployment_resolved_by'] ?? null ) && $facts['deployment_resolved_by'] > 0 ? $facts['deployment_resolved_by'] : null;
				$rows[]      = array_merge(
					$record,
					array(
						'record_source'       => null === $attempt_id ? 'activity' : 'deployment',
						'activity_record_id'  => $record['id'],
						'created_at'          => $record['sort_at'],
						'state'               => $state,
						'package_type'        => $record['subject_type'],
						'package_slug'        => $slug,
						'correlation_id'      => $record['correlation'],
						'id'                  => $attempt_id ?? $record['id'],
						'source'              => $source,
						'requested_ref'       => $requested,
						'resolved_ref'        => $resolved,
						'mutation_started_at' => $mutation,
						'completed_at'        => $completed,
						'finished_at'         => $finished,
						'outcome_code'        => $outcome,
						'outcome_facts'       => $this->branch_facts( $record, (string) $record['correlation'], $attempt_id ),
						'cause'               => ActivityStore::branch_cause( $record, is_string( $outcome ) ? $outcome : null ),
						'resolved_at'         => $resolved_at,
						'resolved_by'         => $resolved_by,
						'provider_label'      => $this->provider_label( (string) ( $record['provider'] ?? '' ), $provider_labels ),
						'source_reference'    => $this->source_reference( $record ),
					)
				);
			}
			$base['items']       = array_slice( $rows, 0, 25 );
			$last                = end( $base['items'] );
			$base['next_cursor'] = count( $page['records'] ) > 25 && false !== $last ? 'v1|' . $filter_key . '|' . $last['created_at'] . '|activity|' . $last['activity_record_id'] : null;
			$base['unavailable'] = false;
		} catch ( Throwable $failure ) {
			$this->log_read_failure( 'shared activity history unavailable', $failure, 'activity_history' );
			$base['unavailable'] = true;
			$base['items']       = array();
		}
		return $base;
	}

	/**
	 * Normalize the Activity browse controls against retained choices and bounded ID syntax before querying history.
	 * @param list<array{provider:string,has_non_package:bool}> $providers
	 * @param list<array{provider:string,subject_type:string,subject_identity:string}> $packages
	 * @param array<string, string> $provider_labels
	 * @param array<string, string> $package_labels
	 * @return array{filters:array<string,string>,options:array{providers:list<array{value:string,label:string}>,packages:list<array<string,string>>},state:array{provider:string,package:string,activity_id:string},notice:?string,reset_cursor:bool}
	 */
	private function activity_filter_selection( array $providers, array $packages, array $provider_labels, array $package_labels ): array {
		$notice = null;
		foreach ( array( 'activity_subject_type', 'activity_subject_identity', 'activity_operation', 'activity_outcome' ) as $legacy ) {
			if ( $this->query_has_key( $legacy ) ) {
				$notice = __( 'Older activity filters were cleared. Use Git provider and Activity subject to filter activity.', 'ran-booster' );
				break;
			}
		}
		$provider_options = array();
		$has_core_system  = false;
		foreach ( $providers as $choice ) {
			if ( '' === $choice['provider'] ) {
				$has_core_system = true;
				continue;
			}
			$provider_options[] = array(
				'value' => $choice['provider'],
				'label' => $this->provider_label( $choice['provider'], $provider_labels ),
			);
		}
		if ( $has_core_system ) {
			$provider_options[] = array(
				'value' => self::CORE_SYSTEM_PROVIDER_FILTER,
				'label' => __( 'Booster Core (system activity)', 'ran-booster' ),
			);
		}
		$package_options = array();
		foreach ( $packages as $package ) {
			$value = wp_json_encode( array( $package['provider'], $package['subject_type'], $package['subject_identity'] ) );
			if ( ! is_string( $value ) ) {
				continue;
			}
			$package_options[] = array(
				'value'            => $value,
				'provider'         => $package['provider'],
				'subject_type'     => $package['subject_type'],
				'subject_identity' => $package['subject_identity'],
				'label'            => sprintf( '%1$s · %2$s: %3$s', $this->provider_label( $package['provider'], $provider_labels ), 'theme' === $package['subject_type'] ? __( 'Theme', 'ran-booster' ) : __( 'Plugin', 'ran-booster' ), $package_labels[ $package['provider'] . "\0" . $package['subject_type'] . "\0" . $package['subject_identity'] ] ?? $package['subject_identity'] ),
			);
		}
		$provider                 = $this->activity_filter_value( 'activity_provider' );
		$selected_provider_value  = null;
		$selected_provider_filter = null;
		if ( $this->query_has_key( 'activity_provider' ) && null === $provider && '' !== $this->query_value( 'activity_provider' ) ) {
			$notice = __( 'That Git provider filter was cleared.', 'ran-booster' );
		} elseif ( self::CORE_SYSTEM_PROVIDER_FILTER === $provider ) {
			if ( $has_core_system ) {
				$selected_provider_value  = self::CORE_SYSTEM_PROVIDER_FILTER;
				$selected_provider_filter = '';
			} else {
				$notice = __( 'That Git provider is no longer available in retained activity.', 'ran-booster' );
			}
		} elseif ( null !== $provider ) {
			if ( in_array( $provider, array_column( $providers, 'provider' ), true ) ) {
				$selected_provider_value  = $provider;
				$selected_provider_filter = $provider;
			} else {
				$notice = __( 'That Git provider is no longer available in retained activity.', 'ran-booster' );
			}
		}
		$visible_packages = null === $selected_provider_filter
			? $package_options
			: array_values( array_filter( $package_options, static fn ( array $option ): bool => $selected_provider_filter === $option['provider'] ) );
		$has_non_package  = count(
			array_filter(
				$providers,
				static fn ( array $choice ): bool => ( null === $selected_provider_filter || $selected_provider_filter === $choice['provider'] ) && $choice['has_non_package']
			)
		) > 0;
		if ( $has_non_package ) {
			array_unshift(
				$visible_packages,
				array(
					'value' => 'non-package',
					'label' => __( 'Non-package events', 'ran-booster' ),
				)
			);
		}
		$package              = $this->activity_filter_value( 'activity_package' );
		$selected_package     = null;
		$selected_non_package = false;
		if ( $this->query_has_key( 'activity_package' ) && null === $package && '' !== $this->query_value( 'activity_package' ) ) {
			$notice = __( 'That Activity subject filter was cleared.', 'ran-booster' );
		} elseif ( 'non-package' === $package ) {
			if ( ! $has_non_package ) {
				$notice = __( 'That Activity subject is no longer available in retained activity.', 'ran-booster' );
			} else {
				$selected_non_package = true;
			}
		} elseif ( null !== $package ) {
			$decoded = json_decode( $package, true );
			foreach ( $package_options as $option ) {
				if ( is_array( $decoded ) && array( $option['provider'], $option['subject_type'], $option['subject_identity'] ) === $decoded ) {
					$selected_package = $option;
					break;
				}
			}
			if ( null === $selected_package ) {
				$requested_package = $this->requested_empty_package_option( $decoded, $provider_labels, $package_labels );
				if ( null === $requested_package ) {
					$notice = __( 'That Activity subject is no longer available in retained activity.', 'ran-booster' );
				} elseif ( null !== $selected_provider_filter && $selected_provider_filter !== $requested_package['provider'] ) {
					$notice = __( 'The Activity subject filter was cleared because it does not match the selected Git provider.', 'ran-booster' );
				} else {
					$selected_package   = array(
						'value'            => $requested_package['value'],
						'provider'         => $requested_package['provider'],
						'subject_type'     => $requested_package['subject_type'],
						'subject_identity' => $requested_package['subject_identity'],
						'label'            => $requested_package['label'],
					);
					$visible_packages[] = $selected_package;
					$notice             = $requested_package['managed']
						? __( 'No activity has been recorded for this package yet. Run a check or deployment from its settings page, or clear filters to view other activity.', 'ran-booster' )
						: __( 'No retained activity was found for that Activity subject. Clear filters to view other recorded activity.', 'ran-booster' );
				}
			} elseif ( null !== $selected_provider_filter && $selected_provider_filter !== $selected_package['provider'] ) {
				$selected_package = null;
				$notice           = __( 'The Activity subject filter was cleared because it does not match the selected Git provider.', 'ran-booster' );
			}
		}
		$raw_activity_id      = $this->activity_filter_value( 'activity_id' );
		$selected_activity_id = null !== $raw_activity_id ? AdminRoutes::normalize_activity_id( $raw_activity_id ) : null;
		if ( null === $selected_activity_id
			&& $this->query_has_key( 'activity_id' )
			&& ( ( null === $raw_activity_id && '' !== $this->query_value( 'activity_id' ) )
				|| ( null !== $raw_activity_id && '' !== trim( $raw_activity_id ) ) ) ) {
			$notice = __( 'That Activity ID filter was cleared. Enter a 32-character hexadecimal Activity ID.', 'ran-booster' );
		}
		$reset_cursor = null !== $notice;
		$filters      = array();
		if ( null !== $selected_provider_filter ) {
			$filters['provider'] = $selected_provider_filter;
		}
		if ( $selected_non_package ) {
			$filters['non_package'] = '1';
		} elseif ( null !== $selected_package ) {
			$filters['provider']         = $selected_package['provider'];
			$filters['subject_type']     = $selected_package['subject_type'];
			$filters['subject_identity'] = $selected_package['subject_identity'];
		}
		if ( null !== $selected_activity_id ) {
			$filters['correlation'] = $selected_activity_id;
		}
		return array(
			'filters'      => $filters,
			'options'      => array(
				'providers' => $provider_options,
				'packages'  => $visible_packages,
			),
			'state'        => array(
				'provider'    => $selected_provider_value ?? '',
				'package'     => $selected_non_package ? 'non-package' : ( $selected_package['value'] ?? '' ),
				'activity_id' => $selected_activity_id ?? '',
			),
			'notice'       => $notice,
			'reset_cursor' => $reset_cursor,
		);
	}

	/**
	 * Match and consume one deployment-action failure message against the rendered Activity view model.
	 *
	 * @param array<string, mixed>    $activity
	 * @param array<array-key, mixed> $messages
	 * @return array{target: 'runner'|'reconcile'|'resolve', attempt_id: ?int, feedback: string, message: string}|null
	 */
	public static function extract_action_error( array $activity, array &$messages ): ?array {
		$mode           = 'detail' === ( $activity['mode'] ?? 'list' ) ? 'detail' : 'list';
		$items          = is_array( $activity['items'] ?? null ) ? $activity['items'] : array();
		$detail_attempt = ( $activity['detail'] ?? null ) instanceof DeploymentAttempt ? $activity['detail'] : null;

		foreach ( $messages as $index => $notice ) {
			if ( ! is_array( $notice )
				|| 'ran_booster_deployment_action_unavailable' !== ( $notice['code'] ?? null )
				|| 'error' !== ( $notice['type'] ?? null )
				|| ! is_string( $notice['message'] ?? null ) ) {
				continue;
			}
			$data       = is_array( $notice['data'] ?? null ) ? $notice['data'] : array();
			$action     = is_string( $data['action'] ?? null ) ? $data['action'] : '';
			$attempt_id = is_int( $data['attempt_id'] ?? null ) ? $data['attempt_id'] : null;
			$target     = self::match_action_error_target( $mode, $items, $detail_attempt, $action, $attempt_id );
			if ( null === $target ) {
				continue;
			}
			$messages[ $index ]['message'] = null;

			return array(
				'target'     => $target,
				'attempt_id' => 'runner' === $target ? null : $attempt_id,
				'feedback'   => is_string( $notice['feedback'] ?? null ) ? $notice['feedback'] : 'deployment_action_failed',
				'message'    => $notice['message'],
			);
		}

		return null;
	}

	/**
	 * Extract validated Activity list browse query parameters from the current request for safe PRG redirects.
	 *
	 * @return array<string, string>
	 */
	public static function validated_activity_list_query(): array {
		$query = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers verify action nonces before redirecting; every value is strictly validated below.
		$provider = isset( $_GET['activity_provider'] ) && is_string( $_GET['activity_provider'] ) ? wp_unslash( $_GET['activity_provider'] ) : '';
		if ( self::CORE_SYSTEM_PROVIDER_FILTER === $provider ) {
			$query['activity_provider'] = self::CORE_SYSTEM_PROVIDER_FILTER;
		} elseif ( '' !== $provider ) {
			try {
				$query['activity_provider'] = ProviderCode::parse( $provider )->value;
			} catch ( InvalidProviderCode ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Invalid filters are dropped rather than echoed into redirects.
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers verify action nonces before redirecting; every value is strictly validated below.
		$package = isset( $_GET['activity_package'] ) && is_string( $_GET['activity_package'] ) ? wp_unslash( $_GET['activity_package'] ) : '';
		if ( 'non-package' === $package ) {
			$query['activity_package'] = 'non-package';
		} elseif ( '' !== $package && strlen( $package ) <= 1024 && 1 !== preg_match( '/[\x00-\x1F\x7F]/', $package ) ) {
			$tuple = self::parse_activity_package_tuple( json_decode( $package, true ), true );
			if ( null !== $tuple ) {
				$encoded = wp_json_encode( $tuple );
				if ( is_string( $encoded ) ) {
					$query['activity_package'] = $encoded;
				}
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers verify action nonces before redirecting; every value is strictly validated below.
		$activity_id = isset( $_GET['activity_id'] ) && is_string( $_GET['activity_id'] ) ? AdminRoutes::normalize_activity_id( wp_unslash( $_GET['activity_id'] ) ) : null;
		if ( null !== $activity_id ) {
			$query['activity_id'] = $activity_id;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers verify action nonces before redirecting; every value is strictly validated below.
		$before = isset( $_GET['before'] ) && is_string( $_GET['before'] ) ? wp_unslash( $_GET['before'] ) : '';
		$cursor = '' === $before ? null : self::parse_activity_cursor( $before );
		if ( null !== $cursor ) {
			$query['before'] = $cursor['canonical'];
		}

		return $query;
	}

	/**
	 * @param array<array-key, mixed> $items
	 * @return 'runner'|'reconcile'|'resolve'|null
	 */
	private static function match_action_error_target( string $mode, array $items, ?DeploymentAttempt $detail_attempt, string $action, ?int $attempt_id ): ?string {
		if ( 'list' === $mode ) {
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				if ( 'request-deployment-runner' === $action && 'queued' === ( $item['state'] ?? null ) ) {
					return 'runner';
				}
				if ( 'reconcile-deployment-worker' === $action && null !== $attempt_id
					&& 'activity' !== ( $item['record_source'] ?? '' )
					&& 'running' === ( $item['state'] ?? null )
					&& (int) ( $item['id'] ?? 0 ) === $attempt_id ) {
					return 'reconcile';
				}
			}

			return null;
		}
		if ( null === $detail_attempt || null === $attempt_id ) {
			return null;
		}
		$detail_data = $detail_attempt->safe_data();
		if ( (int) $detail_data['id'] !== $attempt_id ) {
			return null;
		}
		if ( 'resolve-needs-attention' === $action && $detail_attempt->requires_operator_resolution() ) {
			return 'resolve';
		}
		if ( 'reconcile-deployment-worker' === $action
			&& 'running' === DeploymentOutcome::display_state( $detail_data['state'], $detail_data['outcome_code'] ) ) {
			return 'reconcile';
		}

		return null;
	}

	/** @return array{filter_key: string, time: string, source: 'activity'|'deployment', id: int, canonical: string}|null */
	private static function parse_activity_cursor( string $raw ): ?array {
		if ( 1 !== preg_match( '/\Av1\|([a-f0-9]{64})\|(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(activity|deployment)\|([1-9][0-9]*)\z/', $raw, $parts ) ) {
			return null;
		}
		$id = self::positive_integer( $parts[4] );
		if ( null === $id ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $parts[2], new \DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $parts[2] ) {
			return null;
		}

		return array(
			'filter_key' => $parts[1],
			'time'       => $parts[2],
			'source'     => $parts[3],
			'id'         => $id,
			'canonical'  => 'v1|' . $parts[1] . '|' . $parts[2] . '|' . $parts[3] . '|' . $id,
		);
	}

	/** @return array{0: string, 1: 'plugin'|'theme', 2: string}|null */
	private static function parse_activity_package_tuple( mixed $decoded, bool $allow_plugin_slug = false ): ?array {
		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) || 3 !== count( $decoded ) ) {
			return null;
		}
		[$subject_provider, $subject_type, $subject_identity] = $decoded;
		if ( ! is_string( $subject_provider ) ) {
			return null;
		}
		try {
			$subject_provider = ProviderCode::parse( $subject_provider )->value;
		} catch ( InvalidProviderCode ) {
			return null;
		}
		if ( ! is_string( $subject_type ) || ! in_array( $subject_type, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}
		$max_identity_bytes = 'plugin' === $subject_type ? 255 : 191;
		$is_slug            = static fn ( string $value ): bool => 1 === preg_match( '/\A[a-zA-Z0-9][a-zA-Z0-9_.-]*(?:\/[a-zA-Z0-9][a-zA-Z0-9_.-]*)*\z/D', $value );
		$valid_identity     = is_string( $subject_identity )
			&& '' !== $subject_identity
			&& strlen( $subject_identity ) <= $max_identity_bytes
			&& ( 'plugin' === $subject_type
				? ( PluginFileIdentifier::is_valid( $subject_identity ) || ( $allow_plugin_slug && $is_slug( $subject_identity ) ) )
				: $is_slug( $subject_identity ) );

		return $valid_identity ? array( $subject_provider, $subject_type, $subject_identity ) : null;
	}

	/**
	 * Keep a valid package subject filter pinned when that package has no retained rows, so Activity shows an empty state instead of another package's rows.
	 *
	 * @param array<string, string> $provider_labels
	 * @param array<string, string> $package_labels
	 * @return array{value:string,provider:string,subject_type:string,subject_identity:string,label:string,managed:bool}|null
	 */
	private function requested_empty_package_option( mixed $decoded, array $provider_labels, array $package_labels ): ?array {
		$tuple = self::parse_activity_package_tuple( $decoded );
		if ( null === $tuple ) {
			return null;
		}
		[$subject_provider, $subject_type, $subject_identity] = $tuple;
		$value = wp_json_encode( $tuple );
		if ( ! is_string( $value ) ) {
			return null;
		}
		$label_key = $subject_provider . "\0" . $subject_type . "\0" . $subject_identity;

		return array(
			'value'            => $value,
			'provider'         => $subject_provider,
			'subject_type'     => $subject_type,
			'subject_identity' => $subject_identity,
			'label'            => sprintf(
				'%1$s · %2$s: %3$s',
				$this->provider_label( $subject_provider, $provider_labels ),
				'theme' === $subject_type ? __( 'Theme', 'ran-booster' ) : __( 'Plugin', 'ran-booster' ),
				$package_labels[ $label_key ] ?? $subject_identity
			),
			'managed'          => isset( $package_labels[ $label_key ] ),
		);
	}

	private function activity_filter_value( string $key ): ?string {
		if ( ! $this->query_has_key( $key ) ) {
			return null;
		}
		$value = $this->query_value( $key );
		return null !== $value && '' !== $value && strlen( $value ) <= 1024 && ! preg_match( '/[\x00-\x1F\x7F]/', $value ) ? $value : null;
	}

	/**
	 * @param list<Package> $packages
	 * @return array{items: array<array-key, array{latest: \RAN\Deployment\DeploymentAttempt|null, last_successful: \RAN\Deployment\DeploymentAttempt|null, check?: array{available: bool, latest: array<string, int|string|null>|null, observation: array<string, int|string|null>|null, earlier?: mixed, earlier_observation?: mixed}, release_update?: array{state: 'needs_review'|'failed', record: ?array<string, int|string|null>}}>, unavailable: bool}
	 */
	public function package_activity( array $packages, string $type ): array {
		if ( null === $this->attempts ) {
			return $this->package_activity_result();
		}
		$attempt_targets = array();
		$eligible        = array();
		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package ) {
				return $this->package_activity_result();
			}
			if ( PackageSource::RELEASE_ASSET === $package->get_source() && null === $this->activity_store ) {
				continue;
			}
			$identifier                     = $package->get_identifier();
			$attempt_targets[ $identifier ] = array(
				'slug'           => (string) $package->get_slug(),
				'adoption_token' => \RAN\AdoptionIdentity::of( $package ),
			);
			$eligible[ $identifier ]        = $package;
		}

		try {
			$summaries        = $this->attempts->package_activity_summaries( $type, $attempt_targets );
			$checks           = null !== $this->activity_store && array() !== $eligible
				? $this->batched_package_checks( $this->activity_store, $type, $eligible )
				: array();
			$release_packages = array_values( array_filter( $eligible, static fn ( Package $package ): bool => PackageSource::RELEASE_ASSET === $package->get_source() ) );
			$release_updates  = array() !== $release_packages ? ( $this->failed_update_outcomes( $release_packages, $type ) ?? array() ) : array();
			$items            = array();
			foreach ( $summaries as $identifier => $summary ) {
				$items[ $identifier ] = $summary
					+ ( isset( $checks[ $identifier ] ) ? array( 'check' => $checks[ $identifier ] ) : array() )
					+ ( isset( $release_updates[ $identifier ] ) ? array( 'release_update' => $release_updates[ $identifier ] ) : array() );
			}
		} catch ( Throwable $failure ) {
			$this->log_read_failure( 'package deployment activity unavailable', $failure, 'package_activity_summary', 'read-' . $type . '-package-activity' );
			return $this->package_activity_result();
		}

		return $this->package_activity_result( $items, false );
	}

	/**
	 * Load check summaries and cross-revision fallback observations for eligible packages in bounded batches.
	 *
	 * @param array<string, Package> $eligible
	 * @return array<string, array{available: bool, latest: array<string, int|string|null>|null, observation: array<string, int|string|null>|null, earlier?: mixed, earlier_observation?: mixed}>
	 */
	private function batched_package_checks( ActivityStore $activity_store, string $type, array $eligible ): array {
		/** @var array<string, array{available: bool, latest: array<string, int|string|null>|null, observation: array<string, int|string|null>|null, earlier?: mixed, earlier_observation?: mixed}> $checks */
		$checks           = array();
		$evidence         = new RepositoryBranchCheckEvidenceStore();
		$summary_ids      = array();
		$summary_targets  = array();
		$summary_packages = array();
		foreach ( $eligible as $identifier => $package ) {
			$purpose = PackageSource::RELEASE_ASSET === $package->get_source() ? 'release.check' : 'branch.check';
			$capture = $evidence->activity_context( $type, $package, $purpose );
			if ( null === $capture['adoption_token'] ) {
				$checks[ $identifier ] = array(
					'available'   => true,
					'latest'      => null,
					'observation' => null,
				);
				continue;
			}
			$summary_ids[]      = $identifier;
			$summary_packages[] = $package;
			$summary_targets[]  = array(
				'subject_type'     => $type,
				'subject_identity' => $capture['subject_identity'],
				'adoption_token'   => $capture['adoption_token'],
				'context'          => $capture['context'],
				'purpose'          => $purpose,
			);
		}
		if ( array() === $summary_targets ) {
			return $checks;
		}

		$batched             = $activity_store->summaries( $summary_targets );
		$established_ids     = array();
		$established_targets = array();
		$earlier_ids         = array();
		$earlier_targets     = array();
		foreach ( $summary_ids as $index => $identifier ) {
			$check                 = $batched['summaries'][ $index ];
			$checks[ $identifier ] = $check;
			if ( true !== $check['available'] ) {
				continue;
			}
			$package    = $summary_packages[ $index ];
			$target     = $summary_targets[ $index ];
			$base_query = array(
				'subject_type'     => $target['subject_type'],
				'subject_identity' => $target['subject_identity'],
				'adoption_token'   => $target['adoption_token'],
				'purpose'          => $target['purpose'],
			);
			if ( PackageSource::RELEASE_ASSET === $package->get_source() && \RAN\Deployment\DeploymentPolicy::DISABLED === $package->get_deployment_policy() && null === $check['observation'] ) {
				// A settings save starts a new context, so a disabled release package looks across revisions for its last established result.
				$established_ids[]     = $identifier;
				$established_targets[] = $base_query;
			}
			if ( null === $check['latest'] ) {
				$earlier_ids[]     = $identifier;
				$earlier_targets[] = $base_query;
			}
		}
		if ( array() !== $established_targets ) {
			$established = $activity_store->latest_for_adoptions( $established_targets, true );
			foreach ( $established_ids as $index => $identifier ) {
				if ( ! isset( $checks[ $identifier ] ) ) {
					continue;
				}
				$entry = $established['results'][ $index ];
				if ( true === $entry['available'] ) {
					$checks[ $identifier ] = $checks[ $identifier ] + array( 'earlier_observation' => $entry['record'] );
				} else {
					// A failed fallback read is not an empty history.
					$checks[ $identifier ] = array(
						'available'   => false,
						'latest'      => $checks[ $identifier ]['latest'],
						'observation' => $checks[ $identifier ]['observation'],
					) + $checks[ $identifier ];
				}
			}
		}
		if ( array() !== $earlier_targets ) {
			$earlier = $activity_store->latest_for_adoptions( $earlier_targets );
			foreach ( $earlier_ids as $index => $identifier ) {
				if ( ! isset( $checks[ $identifier ] ) ) {
					continue;
				}
				$entry = $earlier['results'][ $index ];
				if ( true === $entry['available'] ) {
					$checks[ $identifier ] = $checks[ $identifier ] + array( 'earlier' => $entry['record'] );
				} else {
					// A failed fallback read is not an empty history.
					$checks[ $identifier ] = array(
						'available'   => false,
						'latest'      => $checks[ $identifier ]['latest'],
						'observation' => $checks[ $identifier ]['observation'],
					) + $checks[ $identifier ];
				}
			}
		}

		return $checks;
	}

	/**
	 * Identifiers whose decisive update outcome is failed or needs review, from one read; null when Activity cannot answer.
	 *
	 * @param list<Package> $packages
	 * @return list<string>|null
	 */
	public function failed_update_identifiers( array $packages, string $type ): ?array {
		$failed = $this->failed_update_outcomes( $packages, $type );

		return null === $failed ? null : array_keys( $failed );
	}

	/**
	 * Map identifiers to their active decisive failed/needs_review outcomes in one read; null when Activity cannot answer.
	 *
	 * @param list<Package> $packages
	 * @return array<string, array{state: 'needs_review'|'failed', record: ?array<string, int|string|null>}>|null
	 */
	private function failed_update_outcomes( array $packages, string $type ): ?array {
		$adopted = array();
		$read    = array();
		foreach ( $packages as $package ) {
			$token = \RAN\AdoptionIdentity::of( $package );
			if ( null !== $token && is_string( $package->get_identifier() ) ) {
				$adopted[] = $package->get_identifier();
				$read[]    = array(
					'subject_type'     => $type,
					'subject_identity' => $package->get_identifier(),
					'adoption_token'   => $token,
				);
			}
		}
		try {
			$outcomes = $this->activity_store?->decisive_update_outcomes( $read );
		} catch ( Throwable $failure ) {
			$this->log_read_failure( 'package update outcomes unavailable', $failure, 'decisive_update_outcomes', 'read-' . $type . '-package-attention' );
			return null;
		}
		if ( null === $outcomes || ! $outcomes['available'] ) {
			return null;
		}
		$failed = array();
		foreach ( $outcomes['outcomes'] as $index => $outcome ) {
			if ( 'clear' !== $outcome['state'] ) {
				$failed[ $adopted[ $index ] ] = array(
					'state'  => $outcome['state'],
					'record' => $outcome['record'],
				);
			}
		}
		return $failed;
	}

	/** @param array<string, int|string|null> $failure */
	private function activity_url( array $failure ): string {
		return AdminRoutes::admin_url() . '?page=ran-booster&tab=troubleshooting&panel=activity&attempt=' . rawurlencode( (string) $failure['attempt_id'] ) . '&reference=' . rawurlencode( (string) $failure['correlation_id'] );
	}

	/** @param array<string, int|string|null> $failure */
	private function credential_url( array $failure ): string {
		return ProviderTabLinks::link( $this->links, AdminRoutes::admin_url(), (string) $failure['provider'], '&view=credentials&replace_credential=' . rawurlencode( (string) $failure['credential_id'] ) );
	}

	/** @return array{urls:array<'plugin'|'theme', array<string, string>>,names:array<'plugin'|'theme', array<string, string>>,labels:array<string,string>} */
	private function package_activity_inventory(): array {
		$urls   = array(
			'plugin' => array(),
			'theme'  => array(),
		);
		$names  = array(
			'plugin' => array(),
			'theme'  => array(),
		);
		$labels = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			try {
				$packages         = 'plugin' === $type ? $this->plugins?->all_deployment_plugins() : $this->themes?->all_deployment_themes();
				$view             = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
				$id_urls          = array();
				$id_names         = array();
				$slug_urls        = array();
				$slug_names       = array();
				$seen_identifiers = array();
				$seen_slugs       = array();
				foreach ( $packages ?? array() as $package ) {
					if ( ! $package instanceof Package ) {
						continue;
					}
					$identifier = $package->get_identifier();
					$slug       = $package->get_slug();
					$name       = $package->get_display_name();
					$provider   = $package->get_provider_code();
					$url        = '' !== $identifier
						? add_query_arg(
							array(
								'page'    => $view->get_page_slug(),
								'package' => $identifier,
							),
							is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
						)
						: '';
					if ( '' !== $identifier ) {
						if ( isset( $seen_identifiers[ $identifier ] ) ) {
							unset( $id_urls[ $identifier ], $id_names[ $identifier ] );
						} else {
							$seen_identifiers[ $identifier ] = true;
							$id_urls[ $identifier ]          = $url;
							$id_names[ $identifier ]         = $name;
							if ( is_string( $provider ) && '' !== $provider ) {
								$labels[ $provider . "\0" . $type . "\0" . $identifier ] = $name . ' (' . $identifier . ')';
							}
						}
					}
					if ( '' !== $slug ) {
						if ( isset( $seen_slugs[ $slug ] ) ) {
							unset( $slug_urls[ $slug ], $slug_names[ $slug ] );
						} else {
							$seen_slugs[ $slug ] = true;
							if ( '' !== $url ) {
								$slug_urls[ $slug ]  = $url;
								$slug_names[ $slug ] = $name;
							}
						}
					}
				}
				$urls[ $type ]  = $id_urls + $slug_urls;
				$names[ $type ] = $id_names + $slug_names;
			} catch ( Throwable $failure ) {
				$this->log_read_failure( 'deployment activity package settings links unavailable', $failure, 'deployment_activity_package_links' );
			}
		}

		return compact( 'urls', 'names', 'labels' );
	}

	private function query_has_key( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence keeps malformed detail identities from broadening into a list query.
		return array_key_exists( $key, $_GET );
	}

	private function query_value( string $key ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, subsequently validated activity state.
		return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? (string) wp_unslash( $_GET[ $key ] ) : null;
	}

	private static function positive_integer( string $value ): ?int {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) || strlen( $value ) > strlen( (string) PHP_INT_MAX ) ) {
			return null;
		}
		$integer = filter_var( $value, FILTER_VALIDATE_INT );

		return false !== $integer && $integer > 0 ? $integer : null;
	}

	/** @return array{message: array{type: string, code: string, message: string}, context: array{correlation_id: string, operation: string, step: string, outcome_code?: string}} */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- compact() reads type, code and operation to preserve the outcome and logging context keys.
	private function outcome( string $type, string $code, string $message, string $correlation_id_input, string $operation, ?string $outcome_code = null ): array {
		$correlation_id = $correlation_id_input;
		$step           = 'manual_package_operation';
		$context        = compact( 'correlation_id', 'operation', 'step' );
		if ( null !== $outcome_code ) {
			$context['outcome_code'] = $outcome_code;
		}
		$message = compact( 'type', 'code', 'message' );
		return compact( 'message', 'context' );
	}

	/**
	 * @param array<array-key, array{latest: \RAN\Deployment\DeploymentAttempt|null, last_successful: \RAN\Deployment\DeploymentAttempt|null, check?: array{available: bool, latest: array<string, int|string|null>|null, observation: array<string, int|string|null>|null, earlier?: mixed, earlier_observation?: mixed}, release_update?: array{state: 'needs_review'|'failed', record: ?array<string, int|string|null>}}> $items
	 * @return array{items: array<array-key, array{latest: \RAN\Deployment\DeploymentAttempt|null, last_successful: \RAN\Deployment\DeploymentAttempt|null, check?: array{available: bool, latest: array<string, int|string|null>|null, observation: array<string, int|string|null>|null, earlier?: mixed, earlier_observation?: mixed}, release_update?: array{state: 'needs_review'|'failed', record: ?array<string, int|string|null>}}>, unavailable: bool}
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- compact() reads items and unavailable to build the package activity result.
	private function package_activity_result( array $items = array(), bool $unavailable = true ): array {
		return compact( 'items', 'unavailable' );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- compact() reads step and operation for the exception logging context.
	private function log_read_failure( string $message, Throwable $failure, string $step, ?string $operation = null ): void {
		$source  = 'admin';
		$context = array_filter( compact( 'source', 'step', 'operation' ), static fn ( mixed $value ): bool => null !== $value );
		BoosterLogger::log_exception( $message, $failure, $context );
	}
}
