<?php

declare(strict_types=1);

namespace RAN\Admin;

use DateTimeImmutable;
use DateTimeZone;
use RAN\Admin\Component\StatusBadge;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentState;
use RAN\Package;
use RAN\PackageSource;

/**
 * Single Core projection for package readiness, status, source indicators, and
 * list/edit display facts (#1203).
 *
 * @internal Shared by Managed Plugins/Themes lists, package edit screens,
 *           provider repository rows, release display, progress polling, and
 *           BulkPackageActionService.
 * @phpstan-import-type BranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 */
final class PackageStatusProjection {

	/** @var array<string, 'pending'|'ok'|'error'|'neutral'> */
	public const ACTIVITY_BADGE_TONES = array(
		'queued'          => 'pending',
		'running'         => 'pending',
		'succeeded'       => 'ok',
		'failed'          => 'error',
		'skipped'         => 'neutral',
		'needs_attention' => 'error',
	);

	/** Display label for a deployment policy. */
	public static function policy_label( DeploymentPolicy|string $policy, bool $unavailable = false ): string {
		$value = $policy instanceof DeploymentPolicy ? $policy->value : $policy;

		return match ( $value ) {
			DeploymentPolicy::AUTOMATIC->value => $unavailable
				? __( 'Automatic — unavailable', 'ran-booster' )
				: __( 'Automatic', 'ran-booster' ),
			DeploymentPolicy::DISABLED->value  => __( 'Disabled', 'ran-booster' ),
			default                            => __( 'Manual', 'ran-booster' ),
		};
	}

	/** Public StatusBadge intent for a deployment policy. */
	public static function policy_intent( DeploymentPolicy|string $policy ): string {
		$value = $policy instanceof DeploymentPolicy ? $policy->value : $policy;

		return match ( $value ) {
			DeploymentPolicy::AUTOMATIC->value => 'stable',
			DeploymentPolicy::DISABLED->value  => 'none',
			default                            => 'informational',
		};
	}

	/** Tone vocabulary entry for a deployment policy. */
	public static function policy_tone( DeploymentPolicy|string $policy, bool $unavailable = false ): string {
		$value = $policy instanceof DeploymentPolicy ? $policy->value : $policy;

		return match ( $value ) {
			DeploymentPolicy::AUTOMATIC->value => $unavailable ? 'neutral' : 'ok',
			DeploymentPolicy::DISABLED->value  => 'neutral',
			default                            => 'pending',
		};
	}

	/** Display label for a package or repository update source. */
	public static function source_label( PackageSource|string $source ): string {
		$value = $source instanceof PackageSource ? $source->value : $source;

		return match ( $value ) {
			'mixed'                            => __( 'Conflicting sources', 'ran-booster' ),
			PackageSource::RELEASE_ASSET->value => __( 'Releases', 'ran-booster' ),
			default                            => __( 'Branch', 'ran-booster' ),
		};
	}

	/** Display label for a release track (`Stable` / `Preview`, or `Stable track` / `Preview track`). */
	public static function release_track_label( ?string $channel, bool $with_suffix = false ): string {
		$preview = 'prerelease' === $channel;
		if ( $with_suffix ) {
			return $preview
				? __( 'Preview track', 'ran-booster' )
				: __( 'Stable track', 'ran-booster' );
		}

		return $preview
			? __( 'Preview', 'ran-booster' )
			: __( 'Stable', 'ran-booster' );
	}

	/** Source summary line for a Branch package (`Branch · <branch>`). */
	public static function branch_source_summary( string $branch ): string {
		$trimmed = trim( $branch );

		return sprintf(
			/* translators: %s is the repository branch name. */
			__( 'Branch · %s', 'ran-booster' ),
			'' !== $trimmed ? $trimmed : __( 'repository default', 'ran-booster' )
		);
	}

	/** Source summary line for a Releases list row (`Releases · Stable track` / `Preview track`, or `Releases` when channel is unknown). */
	public static function release_source_summary( ?string $channel ): string {
		if ( ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return __( 'Releases', 'ran-booster' );
		}

		return sprintf(
			/* translators: %s: selected release track. */
			__( 'Releases · %s', 'ran-booster' ),
			self::release_track_label( $channel, true )
		);
	}

	/** The single paused sentence, optionally linked to the matching General Setting. */
	public static function paused_sentence_html( bool $release_managed, bool $settings_linked ): string {
		return sprintf(
			/* translators: 1: opening link tag to the setting, or nothing; 2: closing link tag, or nothing. */
			esc_html( __( 'Updates are paused by a %1$ssite setting%2$s.', 'ran-booster' ) ),
			$settings_linked
				? '<a href="' . esc_url( admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-' . ( $release_managed ? 'prerelease_sources' : 'branch_sources' ) ) ) . '">'
				: '',
			$settings_linked ? '</a>' : ''
		);
	}

	/** Display label for a deployment activity state. */
	public static function activity_state_label( string $state ): string {
		return match ( $state ) {
			'queued'          => __( 'Queued', 'ran-booster' ),
			'running'         => __( 'Running', 'ran-booster' ),
			'succeeded'       => __( 'Succeeded', 'ran-booster' ),
			'failed'          => __( 'Failed', 'ran-booster' ),
			'skipped'         => __( 'Skipped', 'ran-booster' ),
			'needs_attention' => __( 'Needs attention', 'ran-booster' ),
			default           => $state,
		};
	}

	/**
	 * Whether a package requires a valid repository credential to run.
	 *
	 * Anonymous public repositories (`false === get_private()` with no selected credential)
	 * require none. Public repositories that explicitly select a credential, private
	 * repositories, and packages with unknown privacy all require a valid credential (#1192, #1203).
	 */
	public static function requires_credential( Package $package ): bool {
		return false !== $package->get_private() || '' !== $package->get_credential_id();
	}

	/**
	 * Unified provider and credential readiness verdict shared across list, edit,
	 * progress polling, and BulkPackageActionService (#1176, #1192, #1203).
	 *
	 * @param array<string, mixed>|null $provider                      Provider presentation row, or null when unavailable.
	 * @param bool                      $webhook_required              Whether Automatic branch webhooks are required.
	 * @param bool|null                 $provider_available_override   Authoritative provider check when caller queries ProviderRegistry directly.
	 * @param bool|null                 $credential_available_override Authoritative credential check when caller queries SecretsFile directly.
	 * @param bool|null                 $webhooks_available_override   Authoritative webhook capability check when caller queries ProviderRegistry directly.
	 * @return array{
	 *   provider_code: string,
	 *   provider_available: bool,
	 *   provider_can_deploy: bool,
	 *   provider_has_webhooks: bool,
	 *   is_public: bool,
	 *   is_private: bool,
	 *   privacy_unknown: bool,
	 *   selected_credential_id: string,
	 *   effective_credential_id: string,
	 *   requires_credential: bool,
	 *   credential: array<string, mixed>|null,
	 *   credential_available: bool,
	 *   blocking_reason: 'provider_unavailable'|'integration_unavailable'|'webhook_unavailable'|'credential_unavailable'|null
	 * }
	 */
	public static function readiness(
		Package $package,
		?array $provider,
		bool $webhook_required = false,
		?bool $provider_available_override = null,
		?bool $credential_available_override = null,
		?bool $webhooks_available_override = null
	): array {
		$provider_code       = (string) ( $package->get_provider_code() ?? '' );
		$provider_available  = $provider_available_override
			?? ( null !== $provider && ( ! array_key_exists( 'available', $provider ) || true === $provider['available'] ) );
		$provider_can_deploy = $provider_available
			&& ( null === $provider ? true : true === ( $provider['deploy'] ?? false ) );
		$provider_webhooks   = $webhooks_available_override
			?? ( $provider_available && null !== $provider && true === ( $provider['webhooks'] ?? false ) );

		$privacy                 = $package->get_private();
		$is_public               = false === $privacy;
		$is_private              = true === $privacy;
		$privacy_unknown         = ! $is_public && ! $is_private;
		$selected_credential_id  = $package->get_credential_id();
		$requires_credential     = ! $is_public || '' !== $selected_credential_id;
		$profiles                = is_array( $provider['credential_profiles'] ?? null ) ? $provider['credential_profiles'] : array();
		$default_credential_id   = is_string( $provider['default_credential_id'] ?? null ) ? $provider['default_credential_id'] : '';
		$effective_credential_id = '' !== $selected_credential_id
			? $selected_credential_id
			: ( ! $is_public ? $default_credential_id : '' );
		$credential              = '' !== $effective_credential_id
			? ( array_column( $profiles, null, 'id' )[ $effective_credential_id ] ?? null )
			: null;
		$credential              = is_array( $credential ) ? $credential : null;

		$credential_available = ! $requires_credential
			|| ( null !== $credential_available_override ? $credential_available_override : null !== $credential );

		$blocking_reason = match ( true ) {
			! $provider_available                      => 'provider_unavailable',
			! $provider_can_deploy                     => 'integration_unavailable',
			$webhook_required && ! $provider_webhooks  => 'webhook_unavailable',
			! $credential_available                    => 'credential_unavailable',
			default                                    => null,
		};

		return array(
			'provider_code'           => $provider_code,
			'provider_available'      => $provider_available,
			'provider_can_deploy'     => $provider_can_deploy,
			'provider_has_webhooks'   => $provider_webhooks,
			'is_public'               => $is_public,
			'is_private'              => $is_private,
			'privacy_unknown'         => $privacy_unknown,
			'selected_credential_id'  => $selected_credential_id,
			'effective_credential_id' => $effective_credential_id,
			'requires_credential'     => $requires_credential,
			'credential'              => $credential,
			'credential_available'    => $credential_available,
			'blocking_reason'         => $blocking_reason,
		);
	}

	/**
	 * The list's one Reinstall rule, shared by its rows and the progress poll that settles them.
	 *
	 * @param array<string, mixed>|null $provider The package's provider-list row; null when it is not registered.
	 * @param DeploymentAttempt|null    $latest   The newest attempt for this package lifetime.
	 * @return array{
	 *   credential: array<string, mixed>|null,
	 *   provider_can_deploy: bool,
	 *   credential_available: bool,
	 *   can_run: bool,
	 *   in_progress: bool,
	 *   needs_attention: bool,
	 *   disabled_reason: string,
	 *   settled_reason: string
	 * }
	 */
	public static function reinstall_eligibility( Package $package, ?array $provider, ?DeploymentAttempt $latest ): array {
		$readiness       = self::readiness( $package, $provider );
		$policy_disabled = DeploymentPolicy::DISABLED === $package->get_deployment_policy();
		$can_run         = $readiness['provider_can_deploy'] && $readiness['credential_available'] && ! $policy_disabled;
		$branch_attempt  = PackageSource::BRANCH === $package->get_source() ? $latest : null;
		$in_progress     = in_array( $branch_attempt?->get_state(), array( DeploymentState::QUEUED, DeploymentState::RUNNING ), true );
		$needs_attention = true === $branch_attempt?->requires_operator_resolution();

		// The reason the button gives if it is disabled with no reinstall in progress.
		$settled_reason = match ( true ) {
			! $readiness['provider_available']   => __( 'Restore the Git provider before reinstalling.', 'ran-booster' ),
			! $readiness['provider_can_deploy']  => __( 'This Git provider cannot deploy packages.', 'ran-booster' ),
			! $readiness['credential_available'] => __( 'Restore the repository credential before reinstalling.', 'ran-booster' ),
			$policy_disabled                     => __( 'Set Updates to Manual or Automatic before reinstalling.', 'ran-booster' ),
			default                              => __( 'Review the prior deployment in Activity before reinstalling.', 'ran-booster' ),
		};

		return array(
			'credential'           => $readiness['credential'],
			'provider_can_deploy'  => $readiness['provider_can_deploy'],
			'credential_available' => $readiness['credential_available'],
			'can_run'              => $can_run,
			'in_progress'          => $in_progress,
			'needs_attention'      => $needs_attention,
			'disabled_reason'      => match ( true ) {
				$in_progress                   => __( 'A reinstall is already in progress.', 'ran-booster' ),
				! $can_run || $needs_attention => $settled_reason,
				default                        => '',
			},
			'settled_reason'       => $settled_reason,
		);
	}

	/**
	 * Resolve screened credential labels and credential-use flags for branch-check
	 * and update-attempt messages (#1329, #1350, #1474).
	 *
	 * Without CredentialAuthority, only the package's exact own saved credential
	 * label may be disclosed; provider default and public-lookup labels stay hidden.
	 *
	 * @param array<string, mixed>|null $provider
	 * @return array{
	 *   update_label: ?string,
	 *   update_uses_credential: bool,
	 *   branch_check_label: ?string,
	 *   branch_check_uses_credential: bool,
	 *   provider_unavailable: bool
	 * }
	 */
	public static function branch_check_credential_context( Package $package, ?array $provider, bool $screen_unowned = true ): array {
		$provider_unavailable = null === $provider || ( array_key_exists( 'available', $provider ) && false === $provider['available'] );
		$saved_credential_id  = $package->get_credential_id();
		$has_authority        = ! $screen_unowned || CredentialAuthority::held();
		$is_private           = true === $package->get_private();
		$default_id           = $has_authority && is_string( $provider['default_credential_id'] ?? null )
			? $provider['default_credential_id']
			: '';
		$effective_update_id  = '' !== $saved_credential_id
			? $saved_credential_id
			: ( $is_private ? $default_id : '' );
		$profiles             = is_array( $provider['credential_profiles'] ?? null ) ? $provider['credential_profiles'] : array();
		$labels_by_id         = array();
		foreach ( $profiles as $profile ) {
			if ( ! is_array( $profile ) || ! is_string( $profile['id'] ?? null ) || ! is_string( $profile['label'] ?? null ) ) {
				continue;
			}
			if ( $has_authority || ( '' !== $saved_credential_id && $profile['id'] === $saved_credential_id ) ) {
				$labels_by_id[ $profile['id'] ] = trim( $profile['label'] );
			}
		}

		$update_label       = '' !== $effective_update_id && isset( $labels_by_id[ $effective_update_id ] ) && '' !== $labels_by_id[ $effective_update_id ]
			? $labels_by_id[ $effective_update_id ]
			: null;
		$branch_check_label = $update_label;

		$public_lookup      = $has_authority && is_array( $provider['public_lookup'] ?? null ) ? $provider['public_lookup'] : null;
		$uses_public_lookup = '' === $saved_credential_id
			&& ! $is_private
			&& null !== $public_lookup
			&& true === ( $public_lookup['supports_default'] ?? false )
			&& false === ( $public_lookup['stale'] ?? true )
			&& is_string( $public_lookup['configured_id'] ?? null )
			&& '' !== $public_lookup['configured_id'];

		if ( null === $branch_check_label
			&& $uses_public_lookup
			&& is_string( $public_lookup['configured_label'] ?? null )
			&& '' !== trim( $public_lookup['configured_label'] ) ) {
			$branch_check_label = trim( $public_lookup['configured_label'] );
		}

		$update_uses_credential       = '' !== $saved_credential_id || $is_private;
		$branch_check_uses_credential = $update_uses_credential || $uses_public_lookup || null !== $branch_check_label;

		return array(
			'update_label'                 => $update_label,
			'update_uses_credential'       => $update_uses_credential,
			'branch_check_label'           => $branch_check_label,
			'branch_check_uses_credential' => $branch_check_uses_credential,
			'provider_unavailable'         => $provider_unavailable,
		);
	}

	/**
	 * Resolve stored branch-check and update-attempt evidence into one shared
	 * projection for both the package edit repository row and Branch list rows (#1474, #1203).
	 *
	 * @param array<string, mixed>|null $evidence
	 * @return array{
	 *   stored_outcome: ?string,
	 *   stored_at: ?string,
	 *   stored_ts: ?int,
	 *   update_outcome: ?string,
	 *   update_at: ?string,
	 *   update_ts: ?int,
	 *   effective_outcome: ?string,
	 *   effective_at: ?string,
	 *   effective_ts: ?int,
	 *   replay_superseded: bool,
	 *   branch_check_now: bool,
	 *   update_evidence_wins: bool,
	 *   result_outcome: ?string,
	 *   verified: bool,
	 *   row_credential_label: ?string,
	 *   row_uses_credential: bool,
	 *   known_message: string,
	 *   list_message: ?string,
	 *   checked_at: ?string,
	 *   evidence_date_line: ?string,
	 *   notice_outcome: ?string
	 * }
	 */
	public static function branch_check_evidence(
		?array $evidence,
		bool $provider_unavailable,
		?string $branch_check_credential_label,
		bool $branch_check_uses_credential,
		?string $update_credential_label = null,
		bool $update_uses_credential = true,
		?string $request_outcome = null,
		bool $replayed = false,
		?string $replayed_at = null
	): array {
		$request_outcome = is_string( $request_outcome )
			&& ( 'subdirectory_deferred' === $request_outcome || in_array( $request_outcome, RepositoryBranchCheckEvidenceStore::OUTCOMES, true ) )
			? $request_outcome
			: null;

		$stored_outcome = is_string( $evidence['outcome'] ?? null )
			&& in_array( $evidence['outcome'], RepositoryBranchCheckEvidenceStore::OUTCOMES, true )
			? $evidence['outcome']
			: null;
		$stored_at      = null !== $stored_outcome
			&& is_string( $evidence['checked_at'] ?? null )
			&& '' !== $evidence['checked_at']
			? $evidence['checked_at']
			: null;
		// A stored "provider unavailable" result is stale once the provider is registered again.
		if ( 'provider_unavailable' === $stored_outcome && ! $provider_unavailable ) {
			$stored_outcome = null;
			$stored_at      = null;
		}

		$update_evidence = is_array( $evidence['update_attempt'] ?? null ) ? $evidence['update_attempt'] : null;
		$update_outcome  = is_string( $update_evidence['outcome'] ?? null )
			&& in_array( $update_evidence['outcome'], RepositoryBranchCheckEvidenceStore::OUTCOMES, true )
			? $update_evidence['outcome']
			: null;
		$update_at       = null !== $update_outcome
			&& is_string( $update_evidence['at'] ?? null )
			&& '' !== $update_evidence['at']
			? $update_evidence['at']
			: null;
		if ( null === $update_at ) {
			$update_outcome = null;
		}

		$replayed_at_valid = $replayed
			&& is_string( $replayed_at )
			&& null !== RepositoryBranchCheckEvidenceStore::utc_timestamp( $replayed_at )
			? $replayed_at
			: null;
		$replayed_ts       = RepositoryBranchCheckEvidenceStore::utc_timestamp( $replayed_at_valid );
		$branch_check_now  = null !== $request_outcome && ! $replayed;
		$stored_ts         = RepositoryBranchCheckEvidenceStore::utc_timestamp( $stored_at );
		$update_ts         = RepositoryBranchCheckEvidenceStore::utc_timestamp(
			is_string( $update_evidence['earliest_at'] ?? null ) ? $update_evidence['earliest_at'] : $update_at
		);
		$replay_superseded = $replayed
			&& RepositoryBranchCheckEvidenceStore::is_replayed_check_superseded(
				$request_outcome,
				$replayed_at_valid,
				$evidence,
				$provider_unavailable
			);
		$use_replayed_row  = $replayed
			&& ! $replay_superseded
			&& null !== $request_outcome
			&& (
				( null !== $replayed_ts && ( null === $stored_ts || $replayed_ts > $stored_ts ) )
				|| ( null === $replayed_ts && null === $stored_outcome )
			);
		$effective_outcome = $use_replayed_row ? $request_outcome : $stored_outcome;
		$effective_at      = $use_replayed_row ? $replayed_at_valid : $stored_at;
		$effective_ts      = $use_replayed_row ? $replayed_ts : $stored_ts;

		$update_evidence_wins = ! $branch_check_now
			&& null !== $update_outcome
			&& null !== $update_ts
			&& ( null === $effective_outcome || null === $effective_ts || $update_ts > $effective_ts );

		$result_outcome = match ( true ) {
			$branch_check_now     => $request_outcome,
			$update_evidence_wins => $update_outcome,
			default               => $effective_outcome,
		};
		$result_outcome = 'subdirectory_deferred' === $result_outcome ? 'verified' : $result_outcome;
		$verified       = in_array( $result_outcome, array( 'verified', 'subdirectory_unavailable', 'subdirectory_unverified' ), true );

		$clean_check_label    = is_string( $branch_check_credential_label ) && '' !== trim( $branch_check_credential_label )
			? trim( $branch_check_credential_label )
			: null;
		$clean_update_label   = is_string( $update_credential_label ) && '' !== trim( $update_credential_label )
			? trim( $update_credential_label )
			: null;
		$row_credential_label = $update_evidence_wins ? $clean_update_label : $clean_check_label;
		$row_uses_credential  = $update_evidence_wins ? $update_uses_credential : $branch_check_uses_credential;

		// What Booster knows about the branch; passing rows never name a credential.
		$known_message = match ( true ) {
			$verified && $branch_check_now          => __( 'Booster can reach it.', 'ran-booster' ),
			$verified && $update_evidence_wins      => __( 'Booster reached it during the last update.', 'ran-booster' ),
			$verified                               => __( 'Booster reached it at the last check.', 'ran-booster' ),
			'branch_unavailable' === $result_outcome => __( 'Booster couldn\'t find it on the provider.', 'ran-booster' ),
			'branch_redirected' === $result_outcome  => __( 'Booster was redirected when it looked for it.', 'ran-booster' ),
			'unable_to_check' === $result_outcome    => __( 'Booster couldn\'t reach it.', 'ran-booster' ),
			'provider_unavailable' === $result_outcome => __( 'The Git provider is unavailable, so Booster couldn\'t check.', 'ran-booster' ),
			null !== $result_outcome                 => implode(
				' ',
				PackageAdminController::repository_branch_check_sentences( $result_outcome, $row_credential_label, $row_uses_credential )
					?? array( __( 'Booster couldn\'t reach it.', 'ran-booster' ) )
			),
			default                                  => __( 'Booster hasn\'t checked it yet.', 'ran-booster' ),
		};

		// On a list row (which has no separate subdirectory row), subdirectory failures also explain why.
		$list_message = match ( true ) {
			null === $result_outcome => null,
			in_array( $result_outcome, array( 'subdirectory_unavailable', 'subdirectory_unverified' ), true ) => implode(
				' ',
				PackageAdminController::repository_branch_check_sentences( $result_outcome, $row_credential_label, $row_uses_credential )
					?? array( $known_message )
			),
			default => $known_message,
		};

		$checked_at = match ( true ) {
			$update_evidence_wins => $update_at,
			$branch_check_now && null !== $stored_ts && null !== $stored_at && $result_outcome === $stored_outcome => $stored_at,
			default => $effective_at,
		};

		$evidence_date_line = match ( true ) {
			$update_evidence_wins && $verified && null !== $update_at => sprintf(
				/* translators: %s: UTC timestamp of the last matching package update. */
				__( 'Last update: %s.', 'ran-booster' ),
				$update_at
			),
			$update_evidence_wins && null !== $update_at => sprintf(
				/* translators: %s: UTC timestamp of the last failed package update attempt. */
				__( 'Last update attempt: %s.', 'ran-booster' ),
				$update_at
			),
			$branch_check_now && null !== $stored_ts && null !== $stored_at && $result_outcome === $stored_outcome => sprintf(
				/* translators: %s: UTC timestamp of the last repository branch check. */
				__( 'Last checked: %s.', 'ran-booster' ),
				$stored_at
			),
			! $branch_check_now && null !== $effective_ts && null !== $effective_at => sprintf(
				/* translators: %s: UTC timestamp of the last repository branch check. */
				__( 'Last checked: %s.', 'ran-booster' ),
				$effective_at
			),
			default => null,
		};

		return array(
			'stored_outcome'       => $stored_outcome,
			'stored_at'            => $stored_at,
			'stored_ts'            => $stored_ts,
			'update_outcome'       => $update_outcome,
			'update_at'            => $update_at,
			'update_ts'            => $update_ts,
			'effective_outcome'    => $effective_outcome,
			'effective_at'         => $effective_at,
			'effective_ts'         => $effective_ts,
			'replay_superseded'    => $replay_superseded,
			'branch_check_now'     => $branch_check_now,
			'update_evidence_wins' => $update_evidence_wins,
			'result_outcome'       => $result_outcome,
			'verified'             => $verified,
			'row_credential_label' => $row_credential_label,
			'row_uses_credential'  => $row_uses_credential,
			'known_message'        => $known_message,
			'list_message'         => $list_message,
			'checked_at'           => $checked_at,
			'evidence_date_line'   => $evidence_date_line,
			'notice_outcome'       => ( $update_evidence_wins || $replay_superseded ) ? null : $request_outcome,
		);
	}

	/**
	 * Build one Managed Plugins or Managed Themes list row projection.
	 *
	 * @param array<string, mixed>|null                    $package_provider
	 * @param array<string, array<string, string>>         $provider_restore_args
	 * @param array<string, mixed>                         $package_activity_summary
	 * @param array<string, mixed>                         $package_extension_row
	 * @param array<string, array<string, mixed>>          $package_actions
	 * @param array<string, mixed>|null                    $branch_check_evidence
	 * @param array{stylesheet: string, template: string}|null $active_theme_state
	 * @param array<string, string>                        $package_return_args
	 * @return array<string, mixed>
	 */
	public static function list_row(
		Package $package,
		PackagePagePresenter $package_view,
		?array $package_provider,
		array $provider_restore_args,
		array $package_activity_summary,
		array $package_extension_row,
		array $package_actions,
		bool $package_is_paused,
		bool $package_is_awaiting_first_push,
		bool $package_is_working_copy,
		?array $branch_check_evidence,
		?array $active_theme_state,
		array $package_return_args,
		bool $settings_linked
	): array {
		$package_admin_url    = $package_view->get_admin_url();
		$activity_detail_base = add_query_arg(
			array(
				'page'  => 'ran-booster',
				'tab'   => 'troubleshooting',
				'panel' => 'activity',
			),
			$package_admin_url
		);
		$status_link_tags     = static fn ( string $url ): array => $settings_linked ? array( '<a href="' . esc_url( $url ) . '">', '</a>' ) : array( '', '' );
		$provider_code        = (string) ( $package->get_provider_code() ?? '' );
		$deployment_policy    = $package->get_deployment_policy();
		$policy_disabled      = DeploymentPolicy::DISABLED === $deployment_policy;
		$package_identifier   = (string) $package->get_identifier();
		$release_managed      = PackageSource::RELEASE_ASSET === $package->get_source();
		$package_activity_url = $activity_detail_base . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( $provider_code, $package_view->get_type(), $package_identifier ) ) );

		$word_press_state         = PackagePagePresenter::wordpress_state( $package_view->get_type(), $package_identifier, $active_theme_state );
		$latest_attempt           = $package_activity_summary['latest'] ?? null;
		$last_successful_attempt  = $package_activity_summary['last_successful'] ?? null;
		$latest_activity          = $latest_attempt instanceof DeploymentAttempt ? $latest_attempt->safe_data() : null;
		$last_successful_activity = $last_successful_attempt instanceof DeploymentAttempt ? $last_successful_attempt->safe_data() : null;
		$latest_activity_state    = is_array( $latest_activity ) && is_string( $latest_activity['state'] ?? null )
			? DeploymentOutcomeMessage::display_state(
				$latest_activity['state'],
				is_string( $latest_activity['outcome_code'] ?? null ) ? $latest_activity['outcome_code'] : null
			)
			: '';
		$latest_activity_id       = is_array( $latest_activity ) && is_int( $latest_activity['id'] ?? null )
			? $latest_activity['id']
			: 0;
		$latest_activity_ref      = is_array( $latest_activity ) && is_string( $latest_activity['correlation_id'] ?? null )
			? $latest_activity['correlation_id']
			: '';
		$latest_activity_at       = is_array( $latest_activity )
			? ( is_string( $latest_activity['finished_at'] ?? null ) && '' !== $latest_activity['finished_at']
				? $latest_activity['finished_at']
				: ( is_string( $latest_activity['created_at'] ?? null ) ? $latest_activity['created_at'] : '' ) )
			: '';
		$last_successful_at       = is_array( $last_successful_activity ) && is_string( $last_successful_activity['finished_at'] ?? null )
			? $last_successful_activity['finished_at']
			: '';

		$readiness              = self::readiness( $package, $package_provider );
		$provider_unavailable   = ! $readiness['provider_available'];
		$reinstall              = self::reinstall_eligibility(
			$package,
			$package_provider,
			$latest_attempt instanceof DeploymentAttempt ? $latest_attempt : null
		);
		$configured_credential  = $readiness['credential'];
		$provider_can_deploy    = $readiness['provider_can_deploy'];
		$credential_available   = $readiness['credential_available'];
		$update_needs_attention = $reinstall['needs_attention'];

		$provider_label = ! $provider_unavailable && is_array( $package_provider ) && is_string( $package_provider['label'] ?? null )
			? $package_provider['label']
			: $provider_code;

		$access_label = self::access_label( $readiness, $configured_credential );

		$prominent_status          = null;
		$prominent_status_activity = false;
		$extension_badges          = is_array( $package_extension_row['badges'] ?? null ) ? $package_extension_row['badges'] : array();
		if ( $provider_unavailable ) {
			$prominent_status = array(
				'label' => __( 'Git provider unavailable', 'ran-booster' ),
				'tone'  => 'error',
			);
		} elseif ( ! $provider_can_deploy ) {
			$prominent_status = array(
				'label' => __( 'Integration unavailable', 'ran-booster' ),
				'tone'  => 'error',
			);
		} elseif ( ! $credential_available ) {
			$prominent_status = array(
				'label' => __( 'Credential unavailable', 'ran-booster' ),
				'tone'  => 'error',
			);
		} elseif ( ! $release_managed
			&& ! $policy_disabled
			&& ( in_array( $latest_activity_state, array( 'queued', 'running', 'failed' ), true ) || $update_needs_attention )
		) {
			$prominent_status          = array(
				'label' => self::activity_state_label( $latest_activity_state ),
				'tone'  => self::ACTIVITY_BADGE_TONES[ $latest_activity_state ] ?? 'error',
			);
			$prominent_status_activity = true;
		} else {
			foreach ( $extension_badges as $extension_badge ) {
				if ( is_array( $extension_badge )
					&& is_string( $extension_badge['label'] ?? null )
					&& is_string( $extension_badge['tone'] ?? null )
				) {
					$prominent_status = $extension_badge;
					break;
				}
			}
		}

		$edit_url = add_query_arg(
			array(
				'page'    => $package_view->get_page_slug(),
				'package' => $package_identifier,
			) + array_map( 'rawurlencode', $package_return_args ),
			$package_admin_url
		);

		$release_channel = is_string( $package_extension_row['channel'] ?? null )
			&& in_array( $package_extension_row['channel'], array( 'stable', 'prerelease' ), true )
			? $package_extension_row['channel']
			: null;
		$subdirectory    = ! $release_managed && is_string( $package->get_subdirectory() )
			? trim( $package->get_subdirectory() )
			: '';
		$management_line = $release_managed
			? self::release_source_summary( $release_channel )
			: self::branch_source_summary( (string) $package->get_branch() );

		$paused_status_line  = $package_is_paused ? self::paused_sentence_html( $release_managed, $settings_linked ) : '';
		$extension_has_error = in_array( 'error', array_column( array_filter( $extension_badges, 'is_array' ), 'tone' ), true );
		$status_line_html    = false;
		$extension_status    = is_string( $package_extension_row['status'] ?? null ) ? $package_extension_row['status'] : '';
		if ( $release_managed && '' === $extension_status && null === $prominent_status && ! $policy_disabled && ! $package_is_paused ) {
			$prominent_status = array(
				'label' => __( 'Release status unavailable', 'ran-booster' ),
				'tone'  => 'warning',
			);
		}

		if ( $provider_unavailable ) {
			[ $link_open, $link_close ] = $status_link_tags(
				add_query_arg( $provider_restore_args[ $provider_code ] ?? array( 'page' => 'ran-booster-extensions' ), $package_admin_url )
			);
			$status_line                = sprintf(
				/* translators: 1: opening link tag to where the provider is restored, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( 'The saved Git provider is unavailable. %1$sRestore it%2$s before deploying this package.', 'ran-booster' ) ),
				$link_open,
				$link_close
			);
			$status_line_html = true;
		} elseif ( ! $credential_available ) {
			[ $link_open, $link_close ] = $status_link_tags(
				add_query_arg(
					array(
						'page' => 'ran-booster',
						'tab'  => $provider_code,
						'view' => 'credentials',
					),
					$package_admin_url
				)
			);
			$status_line                = sprintf(
				$readiness['is_private']
					/* translators: 1: opening link tag to the provider's credentials, or nothing; 2: closing link tag, or nothing. */
					? esc_html( __( 'The saved repository %1$scredential%2$s is unavailable; this private repository cannot be updated.', 'ran-booster' ) )
					/* translators: 1: opening link tag to the provider's credentials, or nothing; 2: closing link tag, or nothing. */
					: esc_html( __( 'The saved repository %1$scredential%2$s is unavailable; this repository cannot be updated.', 'ran-booster' ) ),
				$link_open,
				$link_close
			);
			$status_line_html = true;
		} elseif ( $package_is_paused
			&& ! ( $prominent_status_activity && ( $update_needs_attention || 'failed' === $latest_activity_state ) )
			&& ! $extension_has_error
		) {
			// A failed or review-needed deployment, or a release failure, keeps its own guidance.
			$status_line      = $paused_status_line;
			$status_line_html = true;
		} elseif ( '' !== $extension_status ) {
			$status_line = $extension_status;
			// A release failure sentence is linked whole to the package page's open Advanced settings, where its explanation sits; informational status stays plain.
			if ( $extension_has_error && $settings_linked ) {
				$status_line      = '<a href="' . esc_url( add_query_arg( 'ran_booster_open_advanced', '1', $edit_url ) . '#ran-booster-advanced-source-settings' ) . '">' . esc_html( $status_line ) . '</a>';
				$status_line_html = true;
			}
		} elseif ( $policy_disabled ) {
			$status_line = __( 'Booster will not overwrite this package or respond to repository pushes.', 'ran-booster' );
		} elseif ( $release_managed ) {
			// When release management could not populate status, never claim the package is current (#1203).
			$status_line = __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' );
		} elseif ( $update_needs_attention ) {
			[ $link_open, $link_close ] = $status_link_tags(
				$latest_activity_id > 0 && '' !== $latest_activity_ref
					? $activity_detail_base . '&attempt=' . rawurlencode( (string) $latest_activity_id ) . '&reference=' . rawurlencode( $latest_activity_ref )
					: $package_activity_url
			);
			$status_line                = sprintf(
				/* translators: 1: opening link tag to the deployment's Activity record, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( 'A prior branch deployment is awaiting operator review. It is not running. Open %1$sdeployment activity%2$s and record the review before retrying.', 'ran-booster' ) ),
				$link_open,
				$link_close
			);
			$status_line_html = true;
		} elseif ( 'failed' === $latest_activity_state ) {
			[ $link_open, $link_close ] = $status_link_tags( $package_activity_url );
			$status_line                = sprintf(
				/* translators: 1: opening link tag to this package's Activity, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( 'The latest branch deployment failed. Open %1$sdeployment activity%2$s for details before retrying.', 'ran-booster' ) ),
				$link_open,
				$link_close
			);
			$status_line_html = true;
		} elseif ( DeploymentPolicy::AUTOMATIC === $deployment_policy ) {
			$status_line = __( 'Signed repository pushes deploy automatically. Review setup if pushes are not arriving.', 'ran-booster' );
		} else {
			$status_line = __( 'Ready.', 'ran-booster' );
		}

		$check_summary = is_array( $package_activity_summary['check'] ?? null ) ? $package_activity_summary['check'] : null;
		$installed_ver = $package->get_version();
		$past_release  = null;
		$branch_check  = null;
		if ( ! $release_managed ) {
			$cred_context = self::branch_check_credential_context( $package, $package_provider );
			$resolved     = self::branch_check_evidence(
				$branch_check_evidence,
				$provider_unavailable,
				$cred_context['branch_check_label'],
				$cred_context['branch_check_uses_credential'],
				$cred_context['update_label'],
				$cred_context['update_uses_credential']
			);
			if ( null !== $resolved['list_message'] ) {
				$formatted    = self::format_list_timestamp( $resolved['checked_at'] );
				$branch_check = array(
					'checked_at'          => $formatted['display'],
					'checked_at_datetime' => $formatted['datetime'],
					'message'             => $resolved['list_message'],
				);
			}
		} elseif ( null !== $check_summary && $policy_disabled ) {
			$observed    = is_array( $check_summary['observation'] ?? null ) ? $check_summary['observation'] : null;
			$past_source = $observed ?? ( is_array( $check_summary['earlier_observation'] ?? null ) ? $check_summary['earlier_observation'] : null );
			if ( null !== $past_source ) {
				$past_release = PastReleaseObservation::from_record( $past_source, $installed_ver );
			}
		}

		$row_deployed_commit = PackagePagePresenter::deployed_commit_from_attempt(
			$package,
			$last_successful_attempt instanceof DeploymentAttempt ? $last_successful_attempt : null
		);
		$reinstall_reason    = $release_managed ? '' : $reinstall['disabled_reason'];

		return array(
			'identifier'                 => $package_identifier,
			'provider_code'              => $provider_code,
			'provider_unavailable'       => $provider_unavailable,
			'provider_label'             => $provider_label,
			'release_managed'            => $release_managed,
			'policy_disabled'            => $policy_disabled,
			'installed_version'          => $installed_ver,
			'access_label'               => $access_label,
			'wordpress_active'           => $word_press_state['active'],
			'wordpress_label'            => $word_press_state['label'],
			'wordpress_intent'           => $word_press_state['intent'],
			'automation_label'           => self::policy_label( $deployment_policy ),
			'automation_intent'          => self::policy_intent( $deployment_policy ),
			'awaiting_first_push'        => $package_is_awaiting_first_push,
			'push_setup_url'             => $package_is_awaiting_first_push
				? PackagePagePresenter::push_to_deploy_url(
					$package_admin_url,
					$provider_code,
					(string) ( $package->get_provider_repository_id() ?? '' ),
					! $provider_unavailable
				)
				: null,
			'paused'                     => $package_is_paused,
			'working_copy'               => $package_is_working_copy,
			'prominent_status'           => $prominent_status,
			'prominent_status_activity'  => $prominent_status_activity,
			'management_line'            => $management_line,
			'subdirectory_pill'          => $subdirectory,
			'status_line'                => $status_line,
			'status_line_html'           => $status_line_html,
			'paused_status_line'         => $paused_status_line,
			'details_label'              => $release_managed
				? __( 'Release details', 'ran-booster' )
				: ( $policy_disabled ? __( 'Package details', 'ran-booster' ) : __( 'Deployment activity', 'ran-booster' ) ),
			'edit_url'                   => $edit_url,
			'activity_url'               => $package_activity_url,
			'extension_actions'          => $package_actions,
			'reinstall_can_run'          => $reinstall['can_run'],
			'reinstall_in_progress'      => $reinstall['in_progress'],
			'reinstall_needs_attention'  => $update_needs_attention,
			'reinstall_reason'           => $reinstall_reason,
			'reinstall_disabled'         => '' !== $reinstall_reason,
			'reinstall_settled_reason'   => $reinstall['settled_reason'],
			'reinstall_confirm_title'    => sprintf(
				/* translators: %s: package name. */
				__( 'Reinstall %s?', 'ran-booster' ),
				$package->get_display_name()
			),
			'reinstall_confirm_context'  => PackagePagePresenter::reinstall_confirm_context(
				(string) $package->get_branch(),
				$row_deployed_commit
			),
			'latest_activity'            => $latest_activity,
			'latest_activity_id'         => $latest_activity_id,
			'latest_activity_reference'  => $latest_activity_ref,
			'latest_activity_state'      => $latest_activity_state,
			'latest_activity_label'      => '' !== $latest_activity_state ? self::activity_state_label( $latest_activity_state ) : '',
			'latest_activity_intent'     => '' !== $latest_activity_state
				? StatusBadge::intent_for( self::ACTIVITY_BADGE_TONES[ $latest_activity_state ] ?? 'neutral' )
				: 'none',
			'latest_activity_at'         => $latest_activity_at,
			'latest_activity_detail_url' => is_array( $latest_activity )
				? $activity_detail_base . '&attempt=' . rawurlencode( (string) $latest_activity['id'] ) . '&reference=' . rawurlencode( (string) $latest_activity['correlation_id'] )
				: '',
			'last_successful_at'         => $last_successful_at,
			'branch_check'               => $branch_check,
			'check_summary'              => $check_summary,
			'past_release'               => $past_release,
		);
	}

	/**
	 * Build the package edit screen projection, keeping views/packages/edit.php
	 * strictly presentational and free of raw $_POST parsing (#1203).
	 *
	 * @param array<string, mixed>      $package_provider_settings
	 * @param array<string, mixed>|null $package_branch_readiness
	 * @param array<string, mixed>      $package_source
	 * @param array<string, string>     $package_return_args
	 * @param array<string, mixed>|null $submitted_package Sanitized or raw submitted `ran_booster` form map passed by controller.
	 * @return array<string, mixed>
	 */
	public static function edit(
		Package $package,
		PackagePagePresenter $package_view,
		array $package_provider_settings,
		?array $package_branch_readiness,
		array $package_source,
		bool $package_paused,
		array $package_return_args = array(),
		?array $submitted_package = null,
		?string $repository_branch_check_outcome = null
	): array {
		$provider_options      = is_array( $package_provider_settings['providers'] ?? null ) ? $package_provider_settings['providers'] : array();
		$default_provider_code = is_string( $package_provider_settings['default_provider'] ?? null ) ? $package_provider_settings['default_provider'] : '';
		$has_submission        = is_array( $submitted_package );
		$submitted             = $has_submission ? $submitted_package : array();

		$submitted_action       = isset( $submitted['action'] ) && is_scalar( $submitted['action'] )
			? sanitize_key( wp_unslash( (string) $submitted['action'] ) )
			: '';
		$selected_credential_id = isset( $submitted['credential_id'] ) && is_scalar( $submitted['credential_id'] )
			? sanitize_text_field( wp_unslash( (string) $submitted['credential_id'] ) )
			: $package->get_credential_id();
		$repository_value       = (string) $package->get_repository();
		$branch_value           = isset( $submitted['branch'] ) && is_scalar( $submitted['branch'] )
			? sanitize_text_field( wp_unslash( (string) $submitted['branch'] ) )
			: (string) $package->get_branch();
		$subdirectory_value     = isset( $submitted['subdirectory'] ) && is_scalar( $submitted['subdirectory'] )
			? sanitize_text_field( wp_unslash( (string) $submitted['subdirectory'] ) )
			: (string) $package->get_subdirectory();
		$saved_subdirectory     = (string) $package->get_subdirectory();
		$saved_branch           = (string) $package->get_branch();
		$deployed_commit        = is_string( $package_source['deployed_commit'] ?? null ) && '' !== $package_source['deployed_commit']
			? $package_source['deployed_commit']
			: null;
		$submitted_policy       = isset( $submitted['deployment_policy'] ) && is_scalar( $submitted['deployment_policy'] )
			? DeploymentPolicy::tryFrom( sanitize_key( wp_unslash( (string) $submitted['deployment_policy'] ) ) )
			: null;
		$deployment_policy      = ( $submitted_policy ?? $package->get_deployment_policy() )->value;
		$identifier_value       = (string) $package->get_identifier();
		$stored_provider_code   = (string) ( $package->get_provider_code() ?? '' );
		// The Git provider and repository are fixed once installed, so a failed save never repopulates them.
		$provider_code          = $stored_provider_code;
		$provider_repository_id = isset( $submitted['provider_repository_id'] ) && is_scalar( $submitted['provider_repository_id'] )
			? wp_strip_all_tags( wp_unslash( (string) $submitted['provider_repository_id'] ), true )
			: (string) ( $package->get_provider_repository_id() ?? '' );
		$identity_source        = isset( $submitted['provider_repository_identity_source'] ) && is_scalar( $submitted['provider_repository_identity_source'] )
			? sanitize_key( wp_unslash( (string) $submitted['provider_repository_identity_source'] ) )
			: 'stored';
		$public_lookup_id       = isset( $submitted['public_lookup_profile_id'] ) && is_scalar( $submitted['public_lookup_profile_id'] )
			? sanitize_text_field( wp_unslash( (string) $submitted['public_lookup_profile_id'] ) )
			: '';
		if ( '' !== $public_lookup_id && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $public_lookup_id ) ) {
			$public_lookup_id = '';
		}
		if ( ! in_array( $identity_source, array( 'stored', 'picker', 'manual' ), true ) ) {
			$identity_source = '';
		}

		$selected_provider_option = null;
		foreach ( $provider_options as $provider_option ) {
			if ( is_array( $provider_option ) && ( $provider_option['code'] ?? null ) === $provider_code ) {
				$selected_provider_option = $provider_option;
				break;
			}
		}
		if ( null === $selected_provider_option ) {
			$selected_provider_option = array(
				'code'                  => $stored_provider_code,
				'label'                 => $stored_provider_code,
				'owner_label'           => '',
				'repository_url_base'   => '',
				'available'             => false,
				'browse'                => false,
				'deploy'                => false,
				'webhooks'              => false,
				'default_credential_id' => '',
				'credential_profiles'   => array(),
			);
		}

		// A lookup profile the user cannot choose is not carried over from a refused save (#1350).
		if ( null === ( $selected_provider_option['public_lookup'] ?? null ) ) {
			$public_lookup_id = '';
		}

		$readiness            = self::readiness( $package, $selected_provider_option );
		$provider_unavailable = ! $readiness['provider_available'];
		$release_managed      = PackageSource::RELEASE_ASSET === $package->get_source();
		$mutation_available   = $readiness['provider_can_deploy'];

		$branch_check_outcome = is_string( $repository_branch_check_outcome )
			&& ( 'subdirectory_deferred' === $repository_branch_check_outcome || in_array( $repository_branch_check_outcome, RepositoryBranchCheckEvidenceStore::OUTCOMES, true ) )
			? $repository_branch_check_outcome
			: null;

		$cred_context = self::branch_check_credential_context( $package, $selected_provider_option, false );

		$package_source_choices     = is_array( $package_source['choices'] ?? null ) ? $package_source['choices'] : array();
		$package_advanced_sections  = is_array( $package_source['advanced_sections'] ?? null ) ? $package_source['advanced_sections'] : array();
		$package_advanced_summary   = is_string( $package_source['advanced_summary'] ?? null )
			? $package_source['advanced_summary']
			: __( 'Branch · repository default', 'ran-booster' );
		$package_source_view        = is_string( $package_source['selected'] ?? null ) ? $package_source['selected'] : $package->get_source()->value;
		$package_current_source     = is_string( $package_source['current'] ?? null ) ? $package_source['current'] : $package->get_source()->value;
		$package_source_unavailable = array_key_exists( 'unavailable', $package_source )
			? true === $package_source['unavailable']
			: PackageSource::BRANCH !== $package->get_source();

		$package_advanced_open = $has_submission || true === ( $package_source['advanced_open'] ?? false );
		$package_danger_open   = in_array(
			$submitted_action,
			array( $package_view->get_action( 'unlink' ), $package_view->get_action( 'unlink-delete' ) ),
			true
		);

		if ( $provider_unavailable ) {
			$selected_credential_id = $package->get_credential_id();
			$repository_value       = (string) $package->get_repository();
			$branch_value           = (string) $package->get_branch();
			$subdirectory_value     = (string) $package->get_subdirectory();
			$deployment_policy      = $package->get_deployment_policy()->value;
			$provider_repository_id = (string) ( $package->get_provider_repository_id() ?? '' );
			$public_lookup_id       = '';
		} elseif ( $release_managed ) {
			$repository_value   = (string) $package->get_repository();
			$branch_value       = (string) $package->get_branch();
			$subdirectory_value = (string) $package->get_subdirectory();
		}

		if ( '' === $selected_credential_id && $package->is_private() && ! $provider_unavailable ) {
			$selected_credential_id = (string) ( $selected_provider_option['default_credential_id'] ?? '' );
		}

		$provider_browse_available  = true === ( $selected_provider_option['browse'] ?? false );
		$provider_webhook_available = $readiness['provider_has_webhooks'];
		$stored_repository_url_base = is_string( $selected_provider_option['repository_url_base'] ?? null )
			? $selected_provider_option['repository_url_base']
			: '';
		$repository_url             = $stored_repository_url_base . ltrim( (string) $package->get_repository(), '/' );
		$admin_url                  = $package_view->get_admin_url();
		$encoded_return_args        = array_map( 'rawurlencode', $package_return_args );
		$install_another_url        = add_query_arg(
			array(
				'page'        => $package_view->get_create_page_slug(),
				'provider'    => $stored_provider_code,
				'open_picker' => '1',
			) + $encoded_return_args,
			$admin_url
		);
		$settings_url               = add_query_arg(
			array(
				'page'    => $package_view->get_page_slug(),
				'package' => $identifier_value,
			) + $encoded_return_args,
			$admin_url
		);
		$settings_save_url          = $package_source_view !== $package_current_source
			? add_query_arg( 'source_view', $package_source_view, $settings_url )
			: $settings_url;
		$show_branch_settings       = 'branch' === $package_source_view;
		$show_branch_operations     = $show_branch_settings && ! $release_managed;
		$branch_read_only           = $release_managed || $provider_unavailable;
		$mutation_available         = $mutation_available && ! $package_source_unavailable;
		$can_disable_updates_only   = $provider_unavailable
			&& ! $package_source_unavailable
			&& DeploymentPolicy::DISABLED !== $package->get_deployment_policy();
		$can_save_package_settings  = $mutation_available || $can_disable_updates_only;

		$word_press_status       = PackagePagePresenter::wordpress_state( $package_view->get_type(), $identifier_value );
		$word_press_enabled      = $word_press_status['active'];
		$word_press_action_url   = null;
		$word_press_action_label = null;
		if ( ! $word_press_enabled && 'plugin' === $package_view->get_type() && current_user_can( 'activate_plugins' ) ) {
			$word_press_action_url   = add_query_arg(
				array(
					'action'   => 'activate',
					'plugin'   => $identifier_value,
					'_wpnonce' => wp_create_nonce( 'activate-plugin_' . $identifier_value ),
				),
				admin_url( 'plugins.php' )
			);
			$word_press_action_label = __( 'Activate plugin', 'ran-booster' );
		} elseif ( ! $word_press_enabled && 'theme' === $package_view->get_type() && current_user_can( is_multisite() ? 'manage_network_themes' : 'switch_themes' ) ) {
			$word_press_action_url   = add_query_arg(
				array(
					'action'     => is_multisite() ? 'enable' : 'activate',
					'stylesheet' => $identifier_value,
					'_wpnonce'   => wp_create_nonce( ( is_multisite() ? 'enable-theme_' : 'switch-theme_' ) . $identifier_value ),
				),
				is_multisite() ? network_admin_url( 'themes.php' ) : admin_url( 'themes.php' )
			);
			$word_press_action_label = is_multisite() ? __( 'Enable theme', 'ran-booster' ) : __( 'Activate theme', 'ran-booster' );
		}

		$source_summary = 'branch' === $package_current_source
			? self::branch_source_summary( (string) $package->get_branch() )
			: (string) ( $package_source_choices[ $package_current_source ]['heading'] ?? __( 'Unavailable update source', 'ran-booster' ) );

		$package_receiver_ready          = ! $provider_unavailable
			&& $provider_webhook_available
			&& is_array( $package_branch_readiness )
			&& is_array( $package_branch_readiness['site'] ?? null )
			&& 'ready' === ( $package_branch_readiness['site']['status'] ?? null );
		$package_verified_push_available = is_array( $package_branch_readiness )
			&& true === ( $package_branch_readiness['verified_push_available'] ?? false );
		$package_verified_push_at        = $package_verified_push_available
			&& is_string( $package_branch_readiness['verified_push_at'] ?? null )
			? $package_branch_readiness['verified_push_at']
			: null;
		$stored_deployment_policy        = $package->get_deployment_policy()->value;
		$package_awaiting_first_push     = PackagePagePresenter::awaiting_first_push(
			$package->get_source()->value,
			$stored_deployment_policy,
			$package_receiver_ready,
			$package_verified_push_available,
			$package_verified_push_at
		);
		$edit_readiness_repository       = is_array( $package_branch_readiness['repository'] ?? null )
			? $package_branch_readiness['repository']
			: null;
		$edit_readiness_reasons          = is_array( $edit_readiness_repository['reason_codes'] ?? null )
			? $edit_readiness_repository['reason_codes']
			: array();
		$edit_readiness_repository_id    = AdminRoutes::repository_id( $edit_readiness_repository['repository_id'] ?? null );
		$edit_push_repository_id         = '' !== $edit_readiness_repository_id
			? $edit_readiness_repository_id
			: ( ! in_array( 'repository_identity_conflict', $edit_readiness_reasons, true )
				? (string) ( $package->get_provider_repository_id() ?? '' )
				: '' );
		$package_push_setup_url          = $package_awaiting_first_push
			? PackagePagePresenter::push_to_deploy_url( $admin_url, $stored_provider_code, $edit_push_repository_id, ! $provider_unavailable )
			: null;

		$word_press_screen_url = 'plugin' === $package_view->get_type()
			? ( current_user_can( is_multisite() ? 'manage_network_plugins' : 'activate_plugins' ) ? ( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ) : '' )
			: ( current_user_can( is_multisite() ? 'manage_network_themes' : 'switch_themes' ) ? ( is_multisite() ? network_admin_url( 'themes.php' ) : admin_url( 'themes.php' ) ) : '' );

		return array(
			'provider_options'                    => $provider_options,
			'default_provider_code'               => $default_provider_code,
			'submitted_action'                    => $submitted_action,
			'selected_credential_id'              => $selected_credential_id,
			'repository_value'                    => $repository_value,
			'branch_value'                        => $branch_value,
			'subdirectory_value'                  => $subdirectory_value,
			'saved_subdirectory_value'            => $saved_subdirectory,
			'saved_branch_value'                  => $saved_branch,
			'package_deployed_commit'             => $deployed_commit,
			'deployment_policy'                   => $deployment_policy,
			'stored_deployment_policy'            => $stored_deployment_policy,
			'identifier_value'                    => $identifier_value,
			'stored_provider_code'                => $stored_provider_code,
			'provider_code'                       => $provider_code,
			'provider_repository_id'              => $provider_repository_id,
			'provider_repository_identity_source' => $identity_source,
			'public_lookup_profile_id'            => $public_lookup_id,
			'selected_provider_option'            => $selected_provider_option,
			'provider_unavailable'                => $provider_unavailable,
			'release_managed'                     => $release_managed,
			'package_mutation_available'          => $mutation_available,
			'repository_branch_check_outcome'     => $branch_check_outcome,
			'saved_update_credential_label'       => $cred_context['update_label'],
			'saved_branch_check_credential_label' => $cred_context['branch_check_label'],
			'saved_update_uses_credential'        => $cred_context['update_uses_credential'],
			'saved_branch_check_uses_credential'  => $cred_context['branch_check_uses_credential'],
			'package_source_choices'              => $package_source_choices,
			'package_advanced_sections'           => $package_advanced_sections,
			'package_advanced_summary'            => $package_advanced_summary,
			'package_source_view'                 => $package_source_view,
			'package_current_source'              => $package_current_source,
			'package_source_unavailable'          => $package_source_unavailable,
			'package_source_mode'                 => 'edit',
			'package_repository_ready'            => true,
			'package_advanced_open'               => $package_advanced_open,
			'package_danger_open'                 => $package_danger_open,
			'provider_browse_available'           => $provider_browse_available,
			'provider_webhook_available'          => $provider_webhook_available,
			'stored_repository_url_base'          => $stored_repository_url_base,
			'repository_url'                      => $repository_url,
			'admin_url'                           => $admin_url,
			'install_another_url'                 => $install_another_url,
			'settings_url'                        => $settings_url,
			'settings_save_url'                   => $settings_save_url,
			'show_branch_settings'                => $show_branch_settings,
			'show_branch_operations'              => $show_branch_operations,
			'repository_read_only'                => true,
			'branch_read_only'                    => $branch_read_only,
			'can_disable_updates_only'            => $can_disable_updates_only,
			'can_save_package_settings'           => $can_save_package_settings,
			'word_press_enabled'                  => $word_press_enabled,
			'word_press_state'                    => $word_press_status['label'],
			'word_press_action_url'               => $word_press_action_url,
			'word_press_action_label'             => $word_press_action_label,
			'word_press_screen_url'               => $word_press_screen_url,
			'show_package_operation_actions'      => $show_branch_operations || ( is_string( $word_press_action_url ) && is_string( $word_press_action_label ) ),
			'package_settings_save_label'         => 'plugin' === $package_view->get_type()
				? __( 'Save plugin settings', 'ran-booster' )
				: __( 'Save theme settings', 'ran-booster' ),
			'source_summary'                      => $source_summary,
			'package_paused'                      => $package_paused,
			'package_paused_text'                 => self::paused_sentence_html( 'branch' !== $package_current_source, current_user_can( 'manage_options' ) ),
			'automation_summary'                  => self::policy_label( $package->get_deployment_policy() ),
			'package_awaiting_first_push'         => $package_awaiting_first_push,
			'package_push_setup_url'              => $package_push_setup_url,
			'readiness'                           => $readiness,
		);
	}

	/**
	 * @param array{
	 *   provider_available: bool,
	 *   is_public: bool,
	 *   is_private: bool,
	 *   selected_credential_id: string
	 * } $readiness
	 * @param array<string, mixed>|null $configured_credential
	 */
	private static function access_label( array $readiness, ?array $configured_credential ): string {
		$provider_unavailable = ! $readiness['provider_available'];
		$credential_label     = is_array( $configured_credential ) && is_string( $configured_credential['label'] ?? null )
			? $configured_credential['label']
			: null;

		if ( $readiness['is_private'] ) {
			if ( $provider_unavailable ) {
				return __( 'Private; Git provider unavailable', 'ran-booster' );
			}
			if ( null !== $credential_label ) {
				return sprintf(
					/* translators: %s is the saved credential label. */
					__( 'Private via %s', 'ran-booster' ),
					$credential_label
				);
			}

			return __( 'Private; credential missing', 'ran-booster' );
		}

		if ( $readiness['is_public'] ) {
			if ( '' === $readiness['selected_credential_id'] ) {
				return __( 'Public repository', 'ran-booster' );
			}
			if ( $provider_unavailable ) {
				return __( 'Public; Git provider unavailable', 'ran-booster' );
			}
			if ( null !== $credential_label ) {
				return sprintf(
					/* translators: %s is the saved credential label. */
					__( 'Public via %s', 'ran-booster' ),
					$credential_label
				);
			}

			return __( 'Public; credential missing', 'ran-booster' );
		}

		if ( $provider_unavailable ) {
			return __( 'Git provider unavailable', 'ran-booster' );
		}
		if ( null !== $credential_label ) {
			return sprintf(
				/* translators: %s is the saved credential label. */
				__( 'Credential: %s', 'ran-booster' ),
				$credential_label
			);
		}

		return __( 'Credential missing', 'ran-booster' );
	}

	/**
	 * Format a stored UTC branch-check timestamp for list display so it matches
	 * Activity times (`Y-m-d H:i:s`, UTC) while keeping ISO-8601 in `<time datetime>`.
	 *
	 * @return array{display: string, datetime: string}
	 */
	private static function format_list_timestamp( ?string $value ): array {
		if ( null === $value || '' === trim( $value ) ) {
			return array(
				'display'  => '',
				'datetime' => '',
			);
		}
		$trimmed   = trim( $value );
		$timestamp = RepositoryBranchCheckEvidenceStore::utc_timestamp( $trimmed );
		if ( null === $timestamp ) {
			$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $trimmed, new DateTimeZone( 'UTC' ) );
			if ( $parsed instanceof DateTimeImmutable && $parsed->format( 'Y-m-d H:i:s' ) === $trimmed ) {
				$timestamp = $parsed->getTimestamp();
			}
		}
		if ( null === $timestamp ) {
			return array(
				'display'  => '',
				'datetime' => '',
			);
		}

		return array(
			'display'  => gmdate( 'Y-m-d H:i:s', $timestamp ),
			'datetime' => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
		);
	}
}
