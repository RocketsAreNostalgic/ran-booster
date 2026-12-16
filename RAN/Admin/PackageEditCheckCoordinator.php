<?php
/**
 * Coordinates package edit-screen branch/release verification checks, verified push evidence, and recovery state.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use InvalidArgumentException;
use LogicException;
use RAN\Activity\ActivityStore;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\Storage\PackageModel;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\WordPressUpdaterLock;
use Throwable;

/**
 * Coordinates post-save branch/release verification, verified push delivery evidence, and damaged-record recovery projections.
 *
 * @internal Owned by RAN\Dashboard; keeps package check orchestration and recovery rules separate from template rendering.
 * @phpstan-import-type BranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 * @phpstan-import-type PackageProviderSettings from ProviderSettingsPresenter
 */
final readonly class PackageEditCheckCoordinator {
	/** @var list<string> */
	private const array CONFIRM_SKIP_OUTCOMES = array(
		'credential_rejected',
		'credential_expired',
		'credential_unavailable',
		'access_denied',
		'rate_limited',
		'provider_unreachable',
		'provider_unavailable',
		'not_found_or_no_access',
		'unable_to_check',
	);

	public function __construct(
		private PackageRepositoryBranchCheckService $branch_checks,
		private ProviderRepositoryInventoryPresenter $inventory,
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ?DeploymentAttemptRepository $deployment_attempts = null,
		private ?PackageRemovalService $removals = null,
		private ?ProviderTabLinks $tab_links = null,
		private ?ReleaseManagementControls $release_management = null
	) {}

	/**
	 * Validate a cached repository confirmation payload before replaying it.
	 *
	 * @return array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null
	 */
	public static function validated_confirm_result( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! is_string( $value['outcome'] ?? null ) ) {
			return null;
		}
		$outcome = $value['outcome'];
		if ( ! in_array( $outcome, array( 'current', 'renamed', 'different', 'unavailable' ), true ) ) {
			return null;
		}
		$result = array( 'outcome' => $outcome );
		if ( is_string( $value['repository'] ?? null ) && '' !== $value['repository'] ) {
			$result['repository'] = $value['repository'];
		}
		if ( is_string( $value['repository_id'] ?? null ) && '' !== $value['repository_id'] ) {
			$result['repository_id'] = $value['repository_id'];
		}

		return $result;
	}

	/**
	 * Prefix package list return query arguments with return_type and return_*.
	 *
	 * @param array<string, string> $context
	 * @return array<string, string>
	 */
	public static function prefix_return_args( string $type, array $context ): array {
		$args = array( 'return_type' => $type );
		foreach ( $context as $key => $value ) {
			$args[ 'return_' . $key ] = $value;
		}

		return $args;
	}

	/**
	 * Execute or replay a nonce-verified one-time package repository branch check.
	 *
	 * @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET.
	 * @return array{
	 *   outcome: BranchCheckOutcome|null,
	 *   replayed: bool,
	 *   replayed_at: ?string,
	 *   confirm: array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null,
	 *   lock_owner_holder: ?string
	 * }
	 */
	public function branch_check( Package $package, string $type, bool $has_identity_conflict = false, ?array $query = null ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bound into the action-specific nonce verified immediately below.
		$query  ??= $_GET;
		$empty    = array(
			'outcome'           => null,
			'replayed'          => false,
			'replayed_at'       => null,
			'confirm'           => null,
			'lock_owner_holder' => null,
		);
		$verified = $this->verified_check_nonce(
			$query,
			'ran_booster_repository_branch_check',
			'_ran_booster_repository_branch_nonce',
			'/^[a-f0-9]{1,16}$/D',
			static fn (): string => PackageAdminController::repository_branch_check_action( $package, $type )
		);
		if ( null === $verified ) {
			return $empty;
		}
		// The request's one-time value keys the result, so a reload reuses it and a new request asks again.
		$marker         = $this->check_cache_key( 'ran_booster_branch_check_', $verified['action'], $verified['nonce'], $package, $verified['token'] );
		$completed      = get_transient( $marker );
		$raw_outcome    = is_array( $completed ) ? ( $completed['outcome'] ?? null ) : $completed;
		$cached_outcome = is_string( $raw_outcome ) && ( 'subdirectory_deferred' === $raw_outcome || in_array( $raw_outcome, RepositoryBranchCheckEvidenceStore::OUTCOMES, true ) )
			? $raw_outcome
			: null;
		if ( null !== $cached_outcome
			&& ( ! in_array( $cached_outcome, array( 'verified', 'subdirectory_deferred' ), true ) || 'verified' === ( $this->branch_checks->evidence( $type, $package )['outcome'] ?? null ) ) ) {
			$raw_at = is_array( $completed ) && is_string( $completed['checked_at'] ?? null ) ? $completed['checked_at'] : null;

			return array(
				'outcome'           => $cached_outcome,
				'replayed'          => true,
				'replayed_at'       => null !== $raw_at && null !== RepositoryBranchCheckEvidenceStore::utc_timestamp( $raw_at ) ? $raw_at : null,
				'confirm'           => is_array( $completed ) ? self::validated_confirm_result( $completed['confirm'] ?? null ) : null,
				'lock_owner_holder' => null,
			);
		}

		// A ran_booster_activity_recorded listener runs once the one-time result is saved and logged.
		return ActivityStore::announce_after(
			function () use ( $type, $package, $marker, $has_identity_conflict ): array {
				WordPressUpdaterLock::take_refusal();
				$checked_at        = null;
				$outcome           = $this->branch_checks->check( $type, $package, $checked_at );
				$lock_owner_holder = 'unable_to_check' === $outcome ? WordPressUpdaterLock::take_refusal() : null;
				// Run the read-only identity lookup only when identity looks wrong, skipping auth/rate-limit/unreachable/404 failures.
				$confirm = null;
				if ( '' !== AdminRoutes::repository_id( $package->get_provider_repository_id() )
					&& ( 'repository_changed' === $outcome
						|| ( $has_identity_conflict && ! in_array( $outcome, self::CONFIRM_SKIP_OUTCOMES, true ) ) ) ) {
					$confirm = $this->branch_checks->confirm_repository( $package );
				}
				$cached_payload = array(
					'outcome'    => $outcome,
					'checked_at' => $checked_at ?? gmdate( 'Y-m-d\\TH:i:s\\Z' ),
				) + ( null !== $confirm ? array( 'confirm' => $confirm ) : array() );
				set_transient( $marker, $cached_payload, 3600 );
				$this->log_check_completed( 'repository branch check completed', 'repository_branch_checked', 'repository_branch_check', $outcome, $package, 'package_branch_check' );

				return array(
					'outcome'           => $outcome,
					'replayed'          => false,
					'replayed_at'       => null,
					'confirm'           => $confirm,
					'lock_owner_holder' => $lock_owner_holder,
				);
			}
		);
	}

	/**
	 * Conditional read-only identity confirmation on the GET landing after a Releases Check now POST-Redirect-GET.
	 *
	 * @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET.
	 * @return array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null
	 */
	public function release_identity_check( Package $package, string $type, bool $has_identity_conflict, ?array $query = null ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bound into the action-specific nonce verified immediately below.
		$query ??= $_GET;
		if ( ! $has_identity_conflict
			|| PackageSource::RELEASE_ASSET !== $package->get_source()
			|| '' === AdminRoutes::repository_id( $package->get_provider_repository_id() ) ) {
			return null;
		}
		$verified = $this->verified_check_nonce(
			$query,
			'ran_booster_release_identity_check',
			'_ran_booster_release_identity_nonce',
			'/^[a-f0-9]{1,16}$/D',
			static fn ( string $token ): string => ReleaseManagementControls::release_identity_check_nonce_action(
				$type,
				(string) $package->get_identifier(),
				$package->get_source_revision(),
				$token
			)
		);
		if ( null === $verified ) {
			return null;
		}

		$marker = $this->check_cache_key( 'ran_booster_release_confirm_', $verified['action'], $verified['nonce'], $package );
		$cached = self::validated_confirm_result( get_transient( $marker ) );
		if ( null !== $cached ) {
			return $cached;
		}

		$result = $this->branch_checks->confirm_repository( $package );
		set_transient( $marker, $result, 3600 );

		return $result;
	}

	/**
	 * Execute or replay the nonce-verified post-save release refresh check for one Releases-managed package.
	 *
	 * @param array<string, mixed>|null $query Optional query parameters; falls back to $_GET.
	 * @return array{
	 *   code: ?string,
	 *   confirm: array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null
	 * }
	 */
	public function release_save_check( Package $package, string $type, bool $has_identity_conflict = false, ?array $query = null ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bound into the action-specific nonce verified immediately below.
		$query ??= $_GET;
		$empty   = array(
			'code'    => null,
			'confirm' => null,
		);
		if ( PackageSource::RELEASE_ASSET !== $package->get_source() ) {
			return $empty;
		}
		$verified = $this->verified_check_nonce(
			$query,
			'ran_booster_release_save_check',
			'_ran_booster_release_save_nonce',
			'/^(?:failed|[a-f0-9]{16})$/D',
			static fn ( string $token ): string => PackageAdminController::release_check_action( $package, $type, $token ),
			'plugin' === $type ? 'update_plugins' : 'update_themes'
		);
		if ( null === $verified ) {
			return $empty;
		}
		if ( 'failed' === $verified['token'] ) {
			return array(
				'code'    => 'refresh_failed',
				'confirm' => null,
			);
		}
		$user_id     = get_current_user_id();
		$marker      = $this->check_cache_key( 'ran_booster_rsc_r_', $verified['action'], $verified['nonce'], $package );
		$completed   = get_transient( $marker );
		$cached_code = is_array( $completed ) ? ( $completed['code'] ?? null ) : $completed;
		$is_code     = static fn ( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $value );
		if ( $is_code( $cached_code ) ) {
			return array(
				'code'    => $cached_code,
				'confirm' => is_array( $completed ) ? self::validated_confirm_result( $completed['confirm'] ?? null ) : null,
			);
		}

		// Claim the issued save ticket atomically before invoking the provider so concurrent
		// loads and reloads after the result cache expires cannot repeat the refresh.
		$ticket = PackageAdminController::release_check_ticket_key( $user_id, $verified['action'] );
		if ( 'pending' !== get_transient( $ticket ) || ! delete_transient( $ticket ) ) {
			return array(
				'code'    => 'refresh_unchecked',
				'confirm' => null,
			);
		}

		// A ran_booster_activity_recorded listener runs once the one-time result is saved and logged.
		return ActivityStore::announce_after(
			function () use ( $type, $package, $marker, $has_identity_conflict, $empty, $is_code ): array {
				$outcome = $this->release_management?->post_save_release_check(
					$type,
					(string) $package->get_identifier(),
					$package->get_source_revision()
				);
				if ( ! is_array( $outcome ) || ! $is_code( $outcome['code'] ) ) {
					return $empty;
				}

				$code    = $outcome['code'];
				$confirm = null;
				if ( $has_identity_conflict
					&& '' !== AdminRoutes::repository_id( $package->get_provider_repository_id() )
					&& ReleaseManagementControls::is_identity_checkable_refresh_code( $code ) ) {
					$confirm = $this->branch_checks->confirm_repository( $package );
				}
				set_transient(
					$marker,
					null !== $confirm ? array(
						'code'    => $code,
						'confirm' => $confirm,
					) : $code,
					3600
				);
				$this->log_check_completed( 'release save check completed', 'release_save_checked', 'release_save_check', $code, $package, 'package_release_check' );

				return array(
					'code'    => $code,
					'confirm' => $confirm,
				);
			}
		);
	}

	/**
	 * Resolve the screened credential labels, credential-use flags, and provider availability for a package's branch check.
	 *
	 * @param PackageProviderSettings $package_provider_settings
	 * @return array{update_label: ?string, branch_check_label: ?string, update_uses_credential: bool, branch_check_uses_credential: bool, provider_unavailable: bool}
	 */
	public function branch_check_credential_context( Package $package, array $package_provider_settings ): array {
		$provider_code            = (string) ( $package->get_provider_code() ?? '' );
		$selected_provider_option = null;
		foreach ( $package_provider_settings['providers'] as $provider_option ) {
			if ( $provider_option['code'] === $provider_code ) {
				$selected_provider_option = $provider_option;
				break;
			}
		}

		return PackageStatusProjection::branch_check_credential_context( $package, $selected_provider_option, false );
	}

	/**
	 * Build the post-save failed branch-check notice payload, or null when no warning should be emitted.
	 *
	 * @param PackageProviderSettings                                                                                        $package_provider_settings
	 * @param array{update_label: ?string, branch_check_label: ?string, update_uses_credential: bool, branch_check_uses_credential: bool, provider_unavailable: bool} $branch_check_context
	 * @param array<string, string>                                                                                          $return_context
	 * @param array<string, mixed>|null                                                                                      $query
	 * @return array{type: string, code: string, feedback: string, message: string, summary_only?: bool, action_url?: string, action_label?: string}|null
	 */
	public function branch_check_save_notice( PackagePagePresenter $package_view, Package $package, string $identifier, ?string $outcome, array $package_provider_settings, array $branch_check_context, bool $superseded, array $return_context, ?array $query = null ): ?array {
		if ( $superseded ) {
			return null;
		}
		$save_check_sentences = PackageAdminController::repository_branch_check_sentences(
			$outcome,
			$branch_check_context['branch_check_label'],
			$branch_check_context['branch_check_uses_credential']
		);
		if ( null === $save_check_sentences ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified with its nonce by branch_check() above.
		$query           ??= $_GET;
		$card_url          = $this->advanced_card_url(
			$package_view,
			$identifier,
			'branch',
			$return_context,
			array(
				'ran_booster_repository_branch_check'  => sanitize_key( wp_unslash( is_string( $query['ran_booster_repository_branch_check'] ?? null ) ? $query['ran_booster_repository_branch_check'] : '' ) ),
				'_ran_booster_repository_branch_nonce' => sanitize_key( wp_unslash( is_string( $query['_ran_booster_repository_branch_nonce'] ?? null ) ? $query['_ran_booster_repository_branch_nonce'] : '' ) ),
			)
		);
		$save_check_lead   = (string) array_shift( $save_check_sentences );
		$save_check_tail   = implode( ' ', $save_check_sentences );
		$subject           = 'theme' === $package_view->get_type() ? __( 'Theme', 'ran-booster' ) : __( 'Plugin', 'ran-booster' );
		$save_check_follow = $this->branch_check_tail_html( $outcome, $save_check_tail, $package, $package_provider_settings );
		$combined_plain    = sprintf(
			/* translators: 1: Plugin or Theme, 2: post-save check warning or error sentence. */
			__( '%1$s saved, but %2$s', 'ran-booster' ),
			$subject,
			'' !== $save_check_tail ? $save_check_lead . ' ' . $save_check_tail : $save_check_lead
		);
		if ( str_contains( $save_check_follow, '<a ' ) ) {
			$save_check_html = esc_html(
				sprintf(
					/* translators: 1: Plugin or Theme, 2: post-save check warning or error sentence. */
					__( '%1$s saved, but %2$s', 'ran-booster' ),
					$subject,
					$save_check_lead
				)
			) . ' ' . $save_check_follow;

			return array(
				'type'     => 'warning',
				'code'     => 'ran_booster_package_branch_check',
				'feedback' => 'package_branch_check',
				'message'  => $save_check_html,
			);
		}

		return array(
			'type'         => 'warning',
			'code'         => 'ran_booster_package_branch_check',
			'feedback'     => 'package_branch_check',
			'message'      => $combined_plain,
			'summary_only' => true,
			'action_url'   => $card_url . '#ran-booster-branch-readiness',
			'action_label' => __( 'Branch readiness', 'ran-booster' ),
		);
	}

	/**
	 * Build the post-save release-check warning notice payload, or null when no warning should be emitted.
	 *
	 * @param array<string, string> $return_context
	 * @return array{type: string, code: string, feedback: string, message: string, title?: string, summary_only?: bool, action_url?: string, action_label?: string}|null
	 */
	public function release_save_check_notice( PackagePagePresenter $package_view, Package $package, string $identifier, string $release_save_check_code, array $return_context ): ?array {
		$type                 = $package_view->get_type();
		$release_check_notice = FeedbackFlash::check_result( $release_save_check_code );
		$release_notice_type  = null;
		$release_notice_lead  = '';
		$release_notice_tail  = '';
		if ( is_array( $release_check_notice )
			&& ( in_array( $release_check_notice[0], array( 'warning', 'error' ), true )
				|| in_array( $release_save_check_code, array( 'refresh_skipped_disabled', 'refresh_skipped_forced_off' ), true ) ) ) {
			$release_notice_type = $release_check_notice[0];
			$release_notice_lead = $release_check_notice[1];
			$release_notice_tail = $release_check_notice[2];
		} elseif ( null === $release_check_notice && ! in_array( $release_save_check_code, array( 'release_current', 'release_update_available' ), true ) ) {
			$release_notice_type = 'warning';
			$release_notice_lead = __( 'Published release status needs attention.', 'ran-booster' );
		}
		if ( null === $release_notice_type ) {
			return null;
		}
		$subject        = 'theme' === $type ? __( 'Theme', 'ran-booster' ) : __( 'Plugin', 'ran-booster' );
		$qualified_lead = sprintf(
			/* translators: 1: Plugin or Theme, 2: post-save check warning or error sentence. */
			__( '%1$s saved, but %2$s', 'ran-booster' ),
			$subject,
			$release_notice_lead
		);
		$card_url          = $this->advanced_card_url( $package_view, $identifier, 'release_asset', $return_context );
		$release_tail_html = '' !== $release_notice_tail
			? FeedbackFlash::check_result_detail_html(
				$release_save_check_code,
				(string) ( $package->get_provider_code() ?? '' ),
				$type,
				$identifier
			)
			: '';
		if ( 'warning' === $release_notice_type && '' === $release_tail_html ) {
			return array(
				'type'         => 'warning',
				'code'         => 'ran_booster_package_release_check',
				'feedback'     => 'package_release_check',
				'message'      => $qualified_lead,
				'summary_only' => true,
				'action_url'   => $card_url . '#ran-booster-advanced-source-settings',
				'action_label' => __( 'Release readiness', 'ran-booster' ),
			);
		}
		$release_lead_link = '<a href="' . esc_url( $card_url . '#ran-booster-advanced-source-settings' ) . '">' . esc_html( $qualified_lead ) . '</a>';
		$release_message   = array(
			'type'     => $release_notice_type,
			'code'     => 'ran_booster_package_release_check',
			'feedback' => 'package_release_check',
			'message'  => '' === $release_tail_html ? $release_lead_link : $release_tail_html,
		);
		if ( '' !== $release_tail_html ) {
			$release_message['title'] = $release_lead_link;
		}

		return $release_message;
	}

	/**
	 * Read verified signed push timestamps per repository from deployment attempts.
	 *
	 * @param list<string> $repository_ids
	 * @return array<string, string>|null Null when delivery history is unavailable.
	 */
	public function verified_repository_pushes( ProviderCode $provider, array $repository_ids ): ?array {
		if ( null === $this->deployment_attempts ) {
			return null;
		}
		$ids = array();
		foreach ( $repository_ids as $repository_id ) {
			$id = AdminRoutes::repository_id( $repository_id );
			if ( '' !== $id ) {
				$ids[ $id ] = $id;
			}
		}
		$ids = array_values( $ids );
		if ( array() === $ids ) {
			return array();
		}

		try {
			$deliveries = array();
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				$deliveries += $this->deployment_attempts->latest_verified_repository_deliveries( $provider, $chunk );
			}

			return $deliveries;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'verified repository push deliveries unavailable',
				$failure,
				array(
					'source'   => 'admin',
					'step'     => 'verified_repository_pushes',
					'provider' => $provider->value,
				)
			);

			return null;
		}
	}

	/** @return list<string> */
	public function repository_ids_from_inventory( mixed $inventory ): array {
		if ( ! is_array( $inventory ) || ! is_array( $inventory['repositories'] ?? null ) ) {
			return array();
		}
		$ids = array();
		foreach ( $inventory['repositories'] as $repository ) {
			if ( ! is_array( $repository ) || PackageSource::RELEASE_ASSET->value === ( $repository['source'] ?? null ) ) {
				continue;
			}
			$id = AdminRoutes::repository_id( $repository['repository_id'] ?? null );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * @param array<string, mixed> $branch_readiness
	 * @return array{available: bool, received_at: ?string}
	 */
	public function package_verified_push_delivery( Package $package, array $branch_readiness ): array {
		$unavailable = array(
			'available'   => false,
			'received_at' => null,
		);
		if ( null === $this->deployment_attempts
			|| ! is_array( $branch_readiness['site'] ?? null )
			|| 'ready' !== ( $branch_readiness['site']['status'] ?? null ) ) {
			return $unavailable;
		}
		try {
			$provider = ProviderCode::parse( (string) ( $package->get_provider_code() ?? '' ) );
		} catch ( Throwable ) {
			return $unavailable;
		}
		$repository    = is_array( $branch_readiness['repository'] ?? null ) ? $branch_readiness['repository'] : array();
		$reasons       = is_array( $repository['reason_codes'] ?? null ) ? $repository['reason_codes'] : array();
		$readiness_id  = AdminRoutes::repository_id( $repository['repository_id'] ?? null );
		$repository_id = '' !== $readiness_id
			? $readiness_id
			: ( ! in_array( 'repository_identity_conflict', $reasons, true )
				? AdminRoutes::repository_id( $package->get_provider_repository_id() )
				: '' );
		$deliveries    = $this->verified_repository_pushes( $provider, '' === $repository_id ? array() : array( $repository_id ) );
		if ( null === $deliveries ) {
			return $unavailable;
		}

		return array(
			'available'   => true,
			'received_at' => '' !== $repository_id && is_string( $deliveries[ $repository_id ] ?? null ) ? $deliveries[ $repository_id ] : null,
		);
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @param list<array<string, mixed>>           $providers
	 * @return array<string, array{receiver_ready: bool, available: bool, deliveries: array<string, string>}>
	 */
	public function package_push_delivery_evidence( array $packages, array $providers ): array {
		if ( null === $this->deployment_attempts ) {
			return array();
		}
		$providers_by_code = array_column( $providers, null, 'code' );
		$representatives   = array();
		$repository_ids    = array();
		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package
				|| PackageSource::BRANCH !== $package->get_source()
				|| DeploymentPolicy::AUTOMATIC !== $package->get_deployment_policy() ) {
				continue;
			}
			$code = (string) ( $package->get_provider_code() ?? '' );
			if ( '' === $code || true !== ( $providers_by_code[ $code ]['webhooks'] ?? false ) ) {
				continue;
			}
			$representatives[ $code ] ??= $package;
			$repository_ids[ $code ]  ??= array();
			$repository_id              = AdminRoutes::repository_id( $package->get_provider_repository_id() );
			if ( '' !== $repository_id ) {
				$repository_ids[ $code ][] = $repository_id;
			}
		}

		$evidence = array();
		foreach ( $representatives as $code => $representative ) {
			$readiness      = $this->inventory->build_package_branch_readiness( $representative );
			$receiver_ready = is_array( $readiness )
				&& is_array( $readiness['site'] ?? null )
				&& 'ready' === ( $readiness['site']['status'] ?? null );
			if ( ! $receiver_ready ) {
				$evidence[ $code ] = array(
					'receiver_ready' => false,
					'available'      => false,
					'deliveries'     => array(),
				);
				continue;
			}
			try {
				$deliveries = $this->verified_repository_pushes( ProviderCode::parse( $code ), $repository_ids[ $code ] );
			} catch ( Throwable ) {
				$deliveries = null;
			}
			$evidence[ $code ] = array(
				'receiver_ready' => true,
				'available'      => null !== $deliveries,
				'deliveries'     => $deliveries ?? array(),
			);
		}

		return $evidence;
	}

	/**
	 * Evaluate recovery state, explanation, blocker, and confirmation payload for one damaged or unregistered package.
	 *
	 * @return array{
	 *   package_view: PackagePagePresenter,
	 *   recovery_identifier: string,
	 *   recovery_name: string,
	 *   recovery_state: string,
	 *   recovery_reason: string,
	 *   recovery_blocker: ?string,
	 *   recovery_confirmation: array<string, mixed>|null
	 * }
	 */
	public function recovery_view_data( PackagePagePresenter $package_view, string $identifier, ?Throwable $failure = null, bool $unregistered = false ): array {
		$type         = $package_view->get_type();
		$name         = $identifier;
		$state        = 'unknown';
		$confirmation = null;
		$reason       = __( 'Open the package from Managed Plugins or Managed Themes. If its saved settings cannot be opened, Booster will explain the problem for that package.', 'ran-booster' );
		$blocker      = null;

		if ( '' !== $identifier ) {
			$state = 'blocked';
			try {
				new PackageModel( array( 'package' => $identifier ) );
				$package = null;
				if ( null === $failure && ! $unregistered ) {
					try {
						$package = 'plugin' === $type
							? $this->plugins->booster_plugin_from_file( $identifier )
							: $this->themes->booster_theme_from_stylesheet( $identifier );
					} catch ( PluginNotFound | ThemeNotFound $missing ) {
						if ( ( 'plugin' === $type ? $this->plugins : $this->themes )->has_management_record( $identifier ) ) {
							$unregistered = true;
						} else {
							throw $missing;
						}
					} catch ( PackageStorageFailure | InvalidArgumentException $read_failure ) {
						$failure = $read_failure;
					}
				}
				if ( $unregistered && null === $failure ) {
					$slug     = PackageDirectory::installed_slug( $type, $identifier );
					$name     = '' !== $slug ? $slug : $identifier;
					$reason   = 'plugin' === $type
						? __( 'WordPress can’t load this managed plugin because its files are missing or damaged. Booster still holds its management record, which blocks reinstalling it.', 'ran-booster' )
						: __( 'WordPress can’t load this managed theme because its files are missing or damaged. Booster still holds its management record, which blocks reinstalling it.', 'ran-booster' );
					$removals = $this->removals ?? throw new LogicException( 'Recovery is unavailable.' );
					try {
						$confirmation = $removals->unregistered_recovery_confirmation( $type, $identifier );
						$state        = 'unregistered';
					} catch ( Throwable $unsafe ) {
						$blocker = $this->recovery_blocker_message( $unsafe, false );
					}
				} elseif ( null === $failure && $package instanceof Package ) {
					$state  = 'healthy';
					$name   = (string) $package->name;
					$reason = __( 'Booster can open this package’s saved management settings. Use its settings page to review its status or stop managing it.', 'ran-booster' );
				} elseif ( null !== $failure ) {
					$reason   = $this->package_settings_failure_reason( $failure );
					$removals = $this->removals ?? throw new LogicException( 'Recovery is unavailable.' );
					$targets  = $removals->recovery_targets( $type );
					if ( ! isset( $targets[ $identifier ] ) ) {
						throw new LogicException( 'The installed package is unavailable.' );
					}
					$name = $targets[ $identifier ];
					if ( $failure instanceof InvalidArgumentException ) {
						try {
							$confirmation = $removals->recovery_confirmation( $type, $identifier );
							$state        = 'damaged';
						} catch ( Throwable $unsafe ) {
							$blocker = $this->recovery_blocker_message( $unsafe, true );
						}
					}
				}
			} catch ( Throwable ) {
				$blocker = __( 'Booster cannot verify this installed package and its management record. No management changes have been made.', 'ran-booster' );
				if ( null === $failure ) {
					$reason = $blocker;
				}
			}
		}

		return array(
			'package_view'          => $package_view,
			'recovery_identifier'   => $identifier,
			'recovery_name'         => $name,
			'recovery_state'        => $state,
			'recovery_reason'       => $reason,
			'recovery_blocker'      => $blocker,
			'recovery_confirmation' => $confirmation,
		);
	}

	/**
	 * Format the follow-up text on a failed post-save branch check, appending a translation-safe
	 * Credentials link only when the current user holds credential authority.
	 *
	 * @param array{providers: list<array<string, mixed>>} $package_provider_settings
	 */
	private function branch_check_tail_html( ?string $outcome, string $tail, Package $package, array $package_provider_settings ): string {
		$tail_html = esc_html( $tail );
		if ( ! in_array( $outcome, array( 'credential_rejected', 'credential_expired', 'credential_unavailable', 'provider_credential_unavailable', 'access_denied' ), true ) ) {
			return $tail_html;
		}
		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		$credential_id = trim( $package->get_credential_id() );
		if ( '' === $credential_id && ! $package->is_private() ) {
			foreach ( $package_provider_settings['providers'] as $provider_option ) {
				if ( ( $provider_option['code'] ?? null ) === $provider_code && is_string( $provider_option['public_lookup']['profile_id'] ?? null ) ) {
					$credential_id = $provider_option['public_lookup']['profile_id'];
					break;
				}
			}
		}
		$credential_link = null === $this->tab_links ? null : ProviderTabLinks::credential_link( $this->tab_links, $provider_code, $credential_id );
		if ( null === $credential_link ) {
			return $tail_html;
		}
		$link_html = '<a href="' . esc_url( $credential_link['url'] ) . '">' . esc_html( $credential_link['label'] ) . '</a>';

		return '' === $tail_html ? $link_html : $tail_html . ' ' . $link_html;
	}

	private function recovery_blocker_message( Throwable $unsafe, bool $include_installed_files ): string {
		if ( 'Unresolved deployment work prevents recovery.' === $unsafe->getMessage() ) {
			return __( 'Queued, running or unresolved deployment work prevents disconnection. Review the package’s deployment activity before trying again.', 'ran-booster' );
		}

		return $include_installed_files
			? __( 'Booster cannot verify the exact management record, installed files or operation state needed for safe disconnection. Resolve this uncertainty before trying again.', 'ran-booster' )
			: __( 'Booster cannot verify the exact management record or operation state needed for safe disconnection. Resolve this uncertainty before trying again.', 'ran-booster' );
	}

	private function package_settings_failure_reason( Throwable $failure ): string {
		if ( $failure instanceof PackageStorageFailure ) {
			return $failure->getMessage();
		}

		return match ( $failure->getMessage() ) {
			'The managed package source revision is invalid.' => __( 'Booster’s saved update revision is invalid. It cannot safely use this package’s management settings.', 'ran-booster' ),
			'The managed package source is invalid.' => __( 'Booster’s saved update source is invalid.', 'ran-booster' ),
			'The deployment policy is not recognised.', 'A deployment policy must be a string.' => __( 'Booster’s saved deployment policy is invalid.', 'ran-booster' ),
			'The repository credential identity is invalid.' => __( 'Booster’s saved repository credential reference is invalid.', 'ran-booster' ),
			'The repository privacy setting is invalid.' => __( 'Booster’s saved repository privacy setting is invalid.', 'ran-booster' ),
			default => __( 'Booster’s saved management configuration for this package is invalid and cannot be opened safely.', 'ran-booster' ),
		};
	}

	/**
	 * @param array<string, mixed>      $query
	 * @param callable(string): string  $action_for
	 * @return array{token: string, action: string, nonce: string}|null
	 */
	private function verified_check_nonce( array $query, string $token_key, string $nonce_key, string $pattern, callable $action_for, ?string $extra_capability = null ): ?array {
		$token = $query[ $token_key ] ?? null;
		$raw   = $query[ $nonce_key ] ?? null;
		if ( ! is_string( $token ) || 1 !== preg_match( $pattern, $token ) || ! is_string( $raw )
			|| ! current_user_can( 'manage_options' )
			|| ( null !== $extra_capability && ! current_user_can( $extra_capability ) ) ) {
			return null;
		}
		$action = $action_for( $token );
		$nonce  = wp_unslash( $raw );
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			return null;
		}

		return array(
			'token'  => $token,
			'action' => $action,
			'nonce'  => $nonce,
		);
	}

	private function check_cache_key( string $prefix, string $action, string $nonce, Package $package, ?string $token = null ): string {
		$parts = array_filter(
			array( (string) get_current_user_id(), $action, $nonce, $token, $this->branch_checks->access_fingerprint( $package ) ),
			static fn ( ?string $part ): bool => null !== $part
		);

		return $prefix . hash( 'sha256', implode( "\0", $parts ) );
	}

	private function log_check_completed( string $message, string $event, string $operation, string $outcome_code, Package $package, string $step ): void {
		BoosterLogger::log(
			$message,
			array(
				'event'        => $event,
				'operation'    => $operation,
				'outcome_code' => $outcome_code,
				'package_slug' => (string) $package->get_slug(),
				'provider'     => (string) $package->get_provider_code(),
				'source'       => $package->get_source()->value,
				'step'         => $step,
			)
		);
	}

	/**
	 * @param array<string, string> $return_context
	 * @param array<string, string> $extra
	 */
	private function advanced_card_url( PackagePagePresenter $package_view, string $identifier, string $source_view, array $return_context, array $extra = array() ): string {
		return add_query_arg(
			array_map(
				'rawurlencode',
				array(
					'page'                      => $package_view->get_page_slug(),
					'package'                   => $identifier,
					'source_view'               => $source_view,
					'ran_booster_open_advanced' => '1',
				) + $extra + self::prefix_return_args( $package_view->get_type(), $return_context )
			),
			$package_view->get_admin_url()
		);
	}
}
