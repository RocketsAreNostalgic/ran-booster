<?php
/**
 * Single Core projection for package readiness, status, source indicators, and list/edit display facts.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Secrets\CredentialAuthority;
use DateTimeImmutable;
use DateTimeZone;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\Component\StatusBadge;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentState;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WPReleaseUpdater\V1\Contract\AutomaticEligibility;

/**
 * Single Core projection for package readiness, status, source indicators, and
 * list/edit display facts.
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

	/** GitHub documentation for immutable releases (#890, #1434). */
	public const IMMUTABLE_RELEASES_DOCS_URL = 'https://docs.github.com/en/code-security/supply-chain-security/understanding-your-software-supply-chain/immutable-releases';

	/** Local-only release eligibility/header failure codes that never imply a remote check ran. */
	private const array LOCAL_ONLY_RELEASE_FAILURES = array(
		'subdirectory_not_supported',
		'missing_update_uri',
		'mismatched_update_uri',
		'invalid_package_identity',
		'target_already_uses_ran_updater',
		'github_updater_installed_header_missing',
		'github_updater_installed_header_invalid',
		'github_updater_installed_header_ambiguous',
		'github_updater_installed_update_uri_mismatch',
		'github_updater_installed_requirement_incompatible',
	);

	/**
	 * Evaluate tri-state release immutability facts for Automatic release updates (#890, #1434, #2176).
	 *
	 * Delegates to the selected updater runtime's AutomaticEligibility contract when loaded
	 * and mirrors its exact rule before runtime activation. Keeps `publication_immutable` and
	 * `provenance_verified` separate, preserving `eligible: null` when facts are unknown so
	 * unknown (`null`) facts never claim a release isn't immutable.
	 *
	 * @return array{eligible: ?bool, reason: 'eligible'|'not_immutable'|'unknown'}
	 */
	public static function release_automatic_eligibility(
		?bool $publication_immutable,
		?bool $provenance_verified
	): array {
		if ( class_exists( AutomaticEligibility::class, false ) ) {
			$verdict = AutomaticEligibility::evaluate( $publication_immutable, $provenance_verified );

			return array(
				'eligible' => 'unknown' === $verdict['reason'] ? null : $verdict['eligible'],
				'reason'   => $verdict['reason'],
			);
		}
		if ( false === $publication_immutable ) {
			return array(
				'eligible' => false,
				'reason'   => 'not_immutable',
			);
		}
		if ( true === $publication_immutable && is_bool( $provenance_verified ) ) {
			return array(
				'eligible' => true,
				'reason'   => 'eligible',
			);
		}

		return array(
			'eligible' => null,
			'reason'   => 'unknown',
		);
	}

	/**
	 * Project the non-immutable release warning shown under the Updates select (#890, #1434, #2176).
	 *
	 * Returns null unless the package uses Releases, Automatic is selected, and the
	 * tri-state immutability facts yield `not_immutable`.
	 *
	 * @return array{
	 *   reason: 'not_immutable',
	 *   version: string,
	 *   message: string,
	 *   docs_url: string,
	 *   docs_label: string,
	 *   docs_external: bool
	 * }|null
	 */
	public static function release_not_immutable_warning(
		PackageSource|string $source,
		DeploymentPolicy|string $policy,
		?bool $publication_immutable,
		?bool $provenance_verified,
		?string $release_version = null,
		?string $provider_code = null
	): ?array {
		$source_value = $source instanceof PackageSource ? $source->value : $source;
		$policy_value = $policy instanceof DeploymentPolicy ? $policy->value : $policy;
		if ( PackageSource::RELEASE_ASSET->value !== $source_value || DeploymentPolicy::AUTOMATIC->value !== $policy_value ) {
			return null;
		}
		if ( ( new GeneralPreferenceStore() )->allows_mutable_release_auto_updates() ) {
			return null;
		}
		$verdict = self::release_automatic_eligibility( $publication_immutable, $provenance_verified );
		if ( 'not_immutable' !== $verdict['reason'] ) {
			return null;
		}
		$version = is_string( $release_version ) ? trim( $release_version ) : '';
		$message = '' !== $version
			? sprintf(
				/* translators: %s: release version or tag, for example 1.2.3 or v1.2.3. */
				__( 'Automatic won\'t install %s: the release isn\'t immutable.', 'ran-booster' ),
				$version
			)
			: __( 'Automatic won\'t install this release: the release isn\'t immutable.', 'ran-booster' );

		$is_github  = null === $provider_code || '' === $provider_code || 'gh' === $provider_code;
		$docs_url   = $is_github ? self::IMMUTABLE_RELEASES_DOCS_URL : ( current_user_can( 'manage_options' ) ? self::mutable_release_auto_updates_settings_url() : '' );
		$docs_label = $is_github ? __( 'Immutable releases documentation', 'ran-booster' ) : ( '' !== $docs_url ? __( 'Mutable release auto-update setting', 'ran-booster' ) : '' );

		return array(
			'reason'        => 'not_immutable',
			'version'       => $version,
			'message'       => $message,
			'docs_url'      => $docs_url,
			'docs_label'    => $docs_label,
			'docs_external' => $is_github,
		);
	}

	private static function mutable_release_auto_updates_settings_url(): string {
		return AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates' );
	}

	/** Display label for a deployment policy. */
	public static function policy_label( DeploymentPolicy|string $policy, bool $unavailable = false ): string {
		$value = $policy instanceof DeploymentPolicy ? $policy->value : $policy;

		return match ( $value ) {
			DeploymentPolicy::AUTOMATIC->value => $unavailable
				? __( 'Automatic — unavailable', 'ran-booster' )
				: __( 'Automatic', 'ran-booster' ),
			DeploymentPolicy::DISABLED->value  => _x( 'Disabled', 'updates policy', 'ran-booster' ),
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
	public static function paused_sentence_html( bool $settings_linked ): string {
		return sprintf(
			/* translators: 1: opening link tag to the setting, or nothing; 2: closing link tag, or nothing. */
			esc_html( __( 'Updates are paused by a %1$ssite setting%2$s.', 'ran-booster' ) ),
			$settings_linked
				? '<a href="' . esc_url( admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources' ) ) . '">'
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
	public static function reinstall_eligibility( Package $package, ?array $provider, ?DeploymentAttempt $latest, bool $working_copy = false ): array {
		return self::reinstall_eligibility_from_readiness( $package, self::readiness( $package, $provider ), $latest, $working_copy );
	}

	/**
	 * Compute reinstall eligibility from an already-projected readiness array so callers do not evaluate readiness twice.
	 *
	 * @param array{
	 *   provider_available: bool,
	 *   provider_can_deploy: bool,
	 *   credential: array<string, mixed>|null,
	 *   credential_available: bool
	 * } $readiness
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
	private static function reinstall_eligibility_from_readiness( Package $package, array $readiness, ?DeploymentAttempt $latest, bool $working_copy = false ): array {
		$policy_disabled = DeploymentPolicy::DISABLED === $package->get_deployment_policy();
		$can_run         = $readiness['provider_can_deploy'] && $readiness['credential_available'] && ! $policy_disabled && ! $working_copy;
		$branch_attempt  = PackageSource::BRANCH === $package->get_source() ? $latest : null;
		$in_progress     = in_array( $branch_attempt?->get_state(), array( DeploymentState::QUEUED, DeploymentState::RUNNING ), true );
		$needs_attention = true === $branch_attempt?->requires_operator_resolution();

		// The reason the button gives if it is disabled with no reinstall in progress.
		$settled_reason = match ( true ) {
			$working_copy                        => PackagePagePresenter::working_copy_disabled_reason(),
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
	 * projection for both the package edit repository row and Branch list rows.
	 *
	 * @param array<string, mixed>|null $evidence
	 * @return array{
	 *   stored_outcome: ?string,
	 *   replay_superseded: bool,
	 *   result_outcome: ?string,
	 *   verified: bool,
	 *   known_message: string,
	 *   list_message: ?string,
	 *   checked_at: ?string,
	 *   branch_checked_ts: ?int,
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

		$branch_checked_ts = match ( true ) {
			$branch_check_now && null !== $stored_ts && null !== $stored_at && $result_outcome === $stored_outcome => $stored_ts,
			! $branch_check_now && null !== $effective_ts && null !== $effective_at => $effective_ts,
			default => null,
		};

		$update_display_at  = null !== $update_at ? self::format_site_datetime( $update_at ) : null;
		$evidence_date_line = match ( true ) {
			$update_evidence_wins && $verified && null !== $update_display_at => sprintf(
				/* translators: %s: site-formatted date and time of the last matching package update. */
				__( 'Last update: %s.', 'ran-booster' ),
				$update_display_at
			),
			$update_evidence_wins && null !== $update_display_at => sprintf(
				/* translators: %s: site-formatted date and time of the last failed package update attempt. */
				__( 'Last update attempt: %s.', 'ran-booster' ),
				$update_display_at
			),
			default => null,
		};

		return array(
			'stored_outcome'     => $stored_outcome,
			'replay_superseded'  => $replay_superseded,
			'result_outcome'     => $result_outcome,
			'verified'           => $verified,
			'known_message'      => $known_message,
			'list_message'       => $list_message,
			'checked_at'         => $checked_at,
			'branch_checked_ts'  => $branch_checked_ts,
			'evidence_date_line' => $evidence_date_line,
			'notice_outcome'     => ( $update_evidence_wins || $replay_superseded ) ? null : $request_outcome,
		);
	}

	/**
	 * Build the escaped HTML notice for a repository identity confirmation result.
	 * Shared by Branch readiness and Release readiness (#1521).
	 *
	 * @param array<string, mixed>|null $result
	 * @return array{outcome: string, intent: 'success'|'info'|'warning'|'error', html: string}|null
	 */
	public static function repository_confirm_notice(
		?array $result,
		string $persisted_repository_id,
		?string $stored_deployment_policy = null
	): ?array {
		if ( ! is_array( $result ) || ! is_string( $result['outcome'] ?? null ) ) {
			return null;
		}
		$outcome = $result['outcome'];
		$intent  = match ( $outcome ) {
			'current'   => 'success',
			'renamed'   => 'info',
			'different' => 'warning',
			default     => 'error',
		};
		$html = match ( $outcome ) {
			'current'   => \esc_html__( 'The Git provider confirms this package\'s repository ID is current.', 'ran-booster' ),
			'renamed'   => sprintf(
				// A Disabled save keeps the stored name without asking the provider, so only a Manual or Automatic save records the new one.
				DeploymentPolicy::DISABLED->value === $stored_deployment_policy
					/* translators: %s: the repository's current name on the Git provider. */
					? \esc_html__( 'The Git provider confirms this package\'s repository ID. The repository is now named %s. To record the new name, set Updates to Manual or Automatic and save the package settings.', 'ran-booster' )
					/* translators: %s: the repository's current name on the Git provider. */
					: \esc_html__( 'The Git provider confirms this package\'s repository ID. The repository is now named %s; save the package settings to record the new name.', 'ran-booster' ),
				'<code>' . \esc_html( is_string( $result['repository'] ?? null ) ? $result['repository'] : '' ) . '</code>'
			),
			'different' => sprintf(
				/* translators: 1: repository name, 2: repository ID the provider reports, 3: repository ID this package records. */
				\esc_html__( 'The Git provider has a different repository at %1$s (ID %2$s) than the one this package records (ID %3$s). A repository created again under an old name may belong to someone else. To use it, stop managing this package and connect it again.', 'ran-booster' ),
				'<code>' . \esc_html( is_string( $result['repository'] ?? null ) ? $result['repository'] : '' ) . '</code>',
				'<code>' . \esc_html( is_string( $result['repository_id'] ?? null ) ? $result['repository_id'] : '' ) . '</code>',
				'<code>' . \esc_html( $persisted_repository_id ) . '</code>'
			),
			default     => \esc_html__( 'Booster couldn\'t look the repository up on the Git provider. Try again later.', 'ran-booster' ),
		};

		return array(
			'outcome' => $outcome,
			'intent'  => $intent,
			'html'    => $html,
		);
	}

	/**
	 * Determine whether a package is in the changed/different-repository state
	 * and which visible element ID disabled actions reference via aria-describedby (#1521).
	 *
	 * @param array<string, mixed>|null $confirm_result
	 * @return array{blocked: bool, notice_id: string, suppress_generic_error: bool}
	 */
	public static function repository_changed_state(
		?array $confirm_result,
		?string $branch_check_result = null,
		?string $notice_outcome = null
	): array {
		$confirm_outcome        = is_array( $confirm_result ) && is_string( $confirm_result['outcome'] ?? null )
			? $confirm_result['outcome']
			: null;
		$blocked                = 'different' === $confirm_outcome
			|| ( 'repository_changed' === $branch_check_result && ! in_array( $confirm_outcome, array( 'current', 'renamed' ), true ) );
		$suppress_generic_error = 'repository_changed' === $notice_outcome && 'different' === $confirm_outcome;
		$notice_id              = match ( true ) {
			! $blocked                               => '',
			'different' === $confirm_outcome         => 'ran-booster-repository-confirm-result',
			'repository_changed' === $notice_outcome => 'ran-booster-repository-branch-check-error',
			default                                  => 'ran-booster-branch-saved-repository-status',
		};

		return array(
			'blocked'                => $blocked,
			'notice_id'              => $notice_id,
			'suppress_generic_error' => $suppress_generic_error,
		);
	}

	/**
	 * Whether the current user holds every capability needed to both stop managing
	 * and adopt a package again (#1515).
	 */
	public static function can_readopt( string $type ): bool {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return false;
		}

		return current_user_can( 'manage_options' )
			&& current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' )
			&& current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' );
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
		bool $settings_linked,
		bool $provider_conflicted = false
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
			? DeploymentOutcome::display_state(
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
		$reinstall              = self::reinstall_eligibility_from_readiness(
			$package,
			$readiness,
			$latest_attempt instanceof DeploymentAttempt ? $latest_attempt : null,
			$package_is_working_copy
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
		$release_update            = $release_managed && is_array( $package_activity_summary['release_update'] ?? null ) ? $package_activity_summary['release_update'] : null;
		$release_update_state      = is_array( $release_update ) && in_array( $release_update['state'] ?? null, array( 'failed', 'needs_review' ), true ) ? $release_update['state'] : '';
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
		} elseif ( '' !== $release_update_state ) {
			$prominent_status = array(
				'label' => 'needs_review' === $release_update_state ? __( 'Needs review', 'ran-booster' ) : __( 'Update failed', 'ran-booster' ),
				'tone'  => 'error',
			);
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
				'package' => rawurlencode( $package_identifier ),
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

		$paused_status_line     = $package_is_paused ? self::paused_sentence_html( $settings_linked ) : '';
		$extension_has_error    = in_array( 'error', array_column( array_filter( $extension_badges, 'is_array' ), 'tone' ), true );
		$has_core_error_flag    = array_key_exists( 'core_release_error', $package_extension_row ) && is_bool( $package_extension_row['core_release_error'] );
		$core_release_has_error = $release_managed && ( $has_core_error_flag ? $package_extension_row['core_release_error'] : $extension_has_error );
		$status_line_html       = false;
		$extension_status       = is_string( $package_extension_row['status'] ?? null ) ? $package_extension_row['status'] : '';
		if ( $release_managed && '' === $extension_status && null === $prominent_status && ! $policy_disabled && ! $package_is_paused ) {
			$prominent_status = array(
				'label' => __( 'Release status unavailable', 'ran-booster' ),
				'tone'  => 'warning',
			);
		}

		if ( $provider_unavailable ) {
			$restore_target   = self::unavailable_provider_restore_target(
				$provider_code,
				array_key_exists( $provider_code, $provider_restore_args ) ? $provider_restore_args[ $provider_code ] : null,
				$package_admin_url,
				$settings_linked
			);
			$status_line_html = 'none' !== $restore_target['kind'];
			$link_open        = '' !== $restore_target['url'] ? '<a href="' . esc_url( $restore_target['url'] ) . '">' : '';
			$link_close       = '' !== $restore_target['url'] ? '</a>' : '';
			$status_line      = match ( $restore_target['kind'] ) {
				'booster' => sprintf(
					/* translators: 1: opening link tag to where the provider is restored, or nothing; 2: closing link tag, or nothing. */
					esc_html__( 'The saved Git provider is unavailable. %1$sRestore it%2$s before deploying this package.', 'ran-booster' ),
					$link_open,
					$link_close
				),
				'plugins' => sprintf(
					$provider_conflicted
						/* translators: 1: opening link tag to WordPress Plugins; 2: closing link tag. */
						? esc_html__( 'The saved Git provider is unavailable because more than one plugin provides it. Deactivate one of the conflicting plugins in %1$sPlugins%2$s before deploying this package.', 'ran-booster' )
						/* translators: 1: opening link tag to WordPress Plugins; 2: closing link tag. */
						: esc_html__( 'The saved Git provider is unavailable. Reinstall or reactivate its supplying plugin in %1$sPlugins%2$s before deploying this package.', 'ran-booster' ),
					$link_open,
					$link_close
				),
				'none' => $provider_conflicted
					? __( 'The saved Git provider is unavailable because more than one plugin provides it. Deactivate one of the conflicting plugins before deploying this package.', 'ran-booster' )
					: __( 'The saved Git provider is unavailable. Reinstall or reactivate its supplying plugin before deploying this package.', 'ran-booster' ),
			};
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
		} elseif ( $package_is_working_copy
			&& ! ( $prominent_status_activity && ( $update_needs_attention || 'failed' === $latest_activity_state ) )
			&& ! $core_release_has_error
			&& '' === $release_update_state
		) {
			// Decision 5 (#890): working copies state explicitly that Booster never overwrites their files.
			$status_line = __( 'Working copy: Booster never overwrites these files. Updates are off.', 'ran-booster' );
		} elseif ( $package_is_paused
			&& ! ( $prominent_status_activity && ( $update_needs_attention || 'failed' === $latest_activity_state ) )
			&& ! $core_release_has_error
			&& '' === $release_update_state
		) {
			// A failed or review-needed deployment, or a Core release failure, keeps its own guidance.
			$status_line      = $paused_status_line;
			$status_line_html = true;
		} elseif ( ! $release_managed && ! $policy_disabled && $update_needs_attention ) {
			[ $link_open, $link_close ] = $status_link_tags( self::attempt_or_package_activity_url( $package_admin_url, $provider_code, $package_view->get_type(), $package_identifier, $latest_attempt instanceof DeploymentAttempt ? $latest_attempt : null ) );
			$status_line                = sprintf(
				/* translators: 1: opening link tag to the deployment's Activity record, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( 'A prior branch deployment is awaiting operator review. It is not running. Open %1$sdeployment activity%2$s and record the review before retrying.', 'ran-booster' ) ),
				$link_open,
				$link_close
			);
			$status_line_html = true;
		} elseif ( ! $release_managed && ! $policy_disabled && 'failed' === $latest_activity_state ) {
			[ $link_open, $link_close ] = $status_link_tags( $package_activity_url );
			$status_line                = sprintf(
				/* translators: 1: opening link tag to this package's Activity, or nothing; 2: closing link tag, or nothing. */
				esc_html( __( 'The latest branch deployment failed. Open %1$sdeployment activity%2$s for details before retrying.', 'ran-booster' ) ),
				$link_open,
				$link_close
			);
			$status_line_html = true;
		} elseif ( '' !== $release_update_state ) {
			$release_record             = is_array( $release_update['record'] ?? null ) ? $release_update['record'] : array();
			$outcome_copy               = DeploymentOutcomeMessage::for_activity( 'needs_review' === $release_update_state ? 'incomplete' : 'failed', 'needs_review' === $release_update_state ? 'release_update.unconfirmed' : 'install_failed', '', $release_record['facts'] ?? null );
			[ $link_open, $link_close ] = $status_link_tags( $package_activity_url );
			/* translators: 1: release update outcome summary, 2: opening link tag to this package's Activity or empty string, 3: closing link tag or empty string. */
			$status_line      = sprintf( esc_html__( '%1$s Open %2$sactivity%3$s for details.', 'ran-booster' ), esc_html( $outcome_copy ), $link_open, $link_close );
			$status_line_html = true;
		} elseif ( '' !== $extension_status ) {
			$status_line = $extension_status;
			// A release failure sentence is linked whole to the package page's open Advanced settings, where its explanation sits; informational status stays plain.
			if ( ( $has_core_error_flag ? $core_release_has_error : $extension_has_error ) && $settings_linked ) {
				$status_line      = '<a href="' . esc_url( add_query_arg( 'ran_booster_open_advanced', '1', $edit_url ) . '#ran-booster-advanced-source-settings' ) . '">' . esc_html( $status_line ) . '</a>';
				$status_line_html = true;
			}
		} elseif ( $policy_disabled ) {
			$status_line = 'theme' === $package_view->get_type()
				? __( 'Updates are off for this theme.', 'ran-booster' )
				: __( 'Updates are off for this plugin.', 'ran-booster' );
		} elseif ( $release_managed ) {
			// When release management could not populate status, never claim the package is current (#1203).
			$status_line = __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' );
		} elseif ( DeploymentPolicy::AUTOMATIC === $deployment_policy ) {
			$status_line = __( 'Signed repository pushes deploy automatically. Review setup if pushes are not arriving.', 'ran-booster' );
		} else {
			$status_line = __( 'Manual: use Reinstall when you\'re ready.', 'ran-booster' );
		}

		$row_immutability_facts        = $release_managed && ! $core_release_has_error && ! $package_is_working_copy && ! $package_is_paused
			? self::extract_release_immutability_facts( $package_extension_row )
			: array(
				'publication_immutable' => null,
				'provenance_verified'   => null,
				'version'               => null,
			);
		$release_not_immutable_warning = $release_managed
			? self::release_not_immutable_warning(
				PackageSource::RELEASE_ASSET,
				$deployment_policy,
				$row_immutability_facts['publication_immutable'],
				$row_immutability_facts['provenance_verified'],
				$row_immutability_facts['version'],
				$package->get_provider_code()
			)
			: null;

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
			'identifier'                    => $package_identifier,
			'provider_code'                 => $provider_code,
			'provider_unavailable'          => $provider_unavailable,
			'provider_label'                => $provider_label,
			'release_managed'               => $release_managed,
			'policy_disabled'               => $policy_disabled,
			'installed_version'             => $installed_ver,
			'access_label'                  => $access_label,
			'wordpress_active'              => $word_press_state['active'],
			'wordpress_label'               => $word_press_state['label'],
			'wordpress_intent'              => $word_press_state['intent'],
			'automation_label'              => self::policy_label( $deployment_policy ),
			'automation_intent'             => self::policy_intent( $deployment_policy ),
			'awaiting_first_push'           => $package_is_awaiting_first_push,
			'push_setup_url'                => $package_is_awaiting_first_push
				? PackagePagePresenter::push_to_deploy_url(
					$package_admin_url,
					$provider_code,
					(string) ( $package->get_provider_repository_id() ?? '' ),
					! $provider_unavailable
				)
				: null,
			'paused'                        => $package_is_paused,
			'working_copy'                  => $package_is_working_copy,
			'prominent_status'              => $prominent_status,
			'prominent_status_activity'     => $prominent_status_activity,
			'management_line'               => $management_line,
			'subdirectory_pill'             => $subdirectory,
			'status_line'                   => $status_line,
			'status_line_html'              => $status_line_html,
			'release_not_immutable_warning' => $release_not_immutable_warning,
			'paused_status_line'            => $paused_status_line,
			'details_label'                 => $release_managed
				? __( 'Release details', 'ran-booster' )
				: ( $policy_disabled ? __( 'Package details', 'ran-booster' ) : __( 'Deployment activity', 'ran-booster' ) ),
			'edit_url'                      => $edit_url,
			'activity_url'                  => $package_activity_url,
			'extension_actions'             => $package_actions,
			'reinstall_can_run'             => $reinstall['can_run'],
			'reinstall_in_progress'         => $reinstall['in_progress'],
			'reinstall_needs_attention'     => $update_needs_attention,
			'reinstall_reason'              => $reinstall_reason,
			'reinstall_disabled'            => '' !== $reinstall_reason,
			'reinstall_settled_reason'      => $reinstall['settled_reason'],
			'reinstall_confirm_title'       => sprintf(
				/* translators: %s: package name. */
				__( 'Reinstall %s?', 'ran-booster' ),
				$package->get_display_name()
			),
			'reinstall_confirm_context'     => PackagePagePresenter::reinstall_confirm_context(
				(string) $package->get_branch(),
				$row_deployed_commit
			),
			'latest_activity'               => $latest_activity,
			'latest_activity_id'            => $latest_activity_id,
			'latest_activity_reference'     => $latest_activity_ref,
			'latest_activity_state'         => $latest_activity_state,
			'latest_activity_label'         => '' !== $latest_activity_state ? self::activity_state_label( $latest_activity_state ) : '',
			'latest_activity_intent'        => '' !== $latest_activity_state
				? StatusBadge::intent_for( self::ACTIVITY_BADGE_TONES[ $latest_activity_state ] ?? 'neutral' )
				: 'none',
			'latest_activity_at'            => $latest_activity_at,
			'latest_activity_detail_url'    => is_array( $latest_activity )
				? $activity_detail_base . '&attempt=' . rawurlencode( (string) $latest_activity['id'] ) . '&reference=' . rawurlencode( (string) $latest_activity['correlation_id'] )
				: '',
			'last_successful_at'            => $last_successful_at,
			'branch_check'                  => $branch_check,
			'check_summary'                 => $check_summary,
			'past_release'                  => $past_release,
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
		?string $repository_branch_check_outcome = null,
		bool $repository_identity_conflict = false,
		?DeploymentAttempt $latest_attempt = null,
		bool $package_working_copy = false,
		?ProviderRegistry $providers = null
	): array {
		$provider_options = is_array( $package_provider_settings['providers'] ?? null ) ? $package_provider_settings['providers'] : array();
		$has_submission   = is_array( $submitted_package );
		$submitted        = $has_submission ? $submitted_package : array();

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
		$deployed_at            = is_string( $package_source['deployed_at'] ?? null ) && '' !== trim( $package_source['deployed_at'] )
			? trim( $package_source['deployed_at'] )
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
			? (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', wp_unslash( (string) $submitted['provider_repository_id'] ) )
			: (string) ( $package->get_provider_repository_id() ?? '' );
		$identity_source        = isset( $submitted['provider_repository_identity_source'] ) && is_scalar( $submitted['provider_repository_identity_source'] )
			? sanitize_key( wp_unslash( (string) $submitted['provider_repository_identity_source'] ) )
			: 'stored';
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

		$readiness            = self::readiness( $package, $selected_provider_option );
		$provider_unavailable = ! $readiness['provider_available'];
		$provider_label       = ! $provider_unavailable
			&& is_string( $selected_provider_option['label'] ?? null )
			&& '' !== trim( $selected_provider_option['label'] )
			? trim( $selected_provider_option['label'] )
			: trim( $stored_provider_code );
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
			$branch_value           = (string) $package->get_branch();
			$subdirectory_value     = (string) $package->get_subdirectory();
			$deployment_policy      = $package->get_deployment_policy()->value;
			$provider_repository_id = (string) ( $package->get_provider_repository_id() ?? '' );
		} elseif ( $release_managed ) {
			$branch_value       = (string) $package->get_branch();
			$subdirectory_value = (string) $package->get_subdirectory();
		}

		if ( '' === $selected_credential_id && $package->is_private() && ! $provider_unavailable ) {
			$selected_credential_id = (string) ( $selected_provider_option['default_credential_id'] ?? '' );
		}

		$provider_webhook_available = $readiness['provider_has_webhooks'];
		$stored_repository_url_base = is_string( $selected_provider_option['repository_url_base'] ?? null )
			? $selected_provider_option['repository_url_base']
			: '';
		if ( null !== $providers && ! $provider_unavailable && '' !== $provider_code ) {
			$saved_credential_id = trim( $package->get_credential_id() );
			if ( '' === $saved_credential_id && $package->is_private() ) {
				$saved_credential_id = trim( (string) ( $selected_provider_option['default_credential_id'] ?? '' ) );
			}
			$repository_url = $providers->resolve_repository_web_url(
				$provider_code,
				(string) $package->get_repository(),
				(string) ( $package->get_provider_repository_id() ?? '' ),
				'' !== $saved_credential_id ? $saved_credential_id : null
			) ?? '';
		} else {
			$repository_url = ! $provider_unavailable && '' !== trim( $stored_repository_url_base )
				? $stored_repository_url_base . ltrim( (string) $package->get_repository(), '/' )
				: '';
		}
		$admin_url                 = $package_view->get_admin_url();
		$encoded_return_args       = array_map( 'rawurlencode', $package_return_args );
		$install_another_url       = add_query_arg(
			array(
				'page'        => $package_view->get_create_page_slug(),
				'provider'    => $stored_provider_code,
				'open_picker' => '1',
			) + $encoded_return_args,
			$admin_url
		);
		$settings_url              = add_query_arg(
			array(
				'page'    => $package_view->get_page_slug(),
				'package' => rawurlencode( $identifier_value ),
			) + $encoded_return_args,
			$admin_url
		);
		$settings_save_url         = $package_source_view !== $package_current_source
			? add_query_arg( 'source_view', $package_source_view, $settings_url )
			: $settings_url;
		$show_branch_settings      = 'branch' === $package_source_view;
		$show_branch_operations    = $show_branch_settings && ! $release_managed;
		$branch_read_only          = $release_managed || $provider_unavailable;
		$mutation_available        = $mutation_available && ! $package_source_unavailable;
		$can_disable_updates_only  = $provider_unavailable
			&& ! $package_source_unavailable
			&& DeploymentPolicy::DISABLED !== $package->get_deployment_policy();
		$can_save_package_settings = $mutation_available || $can_disable_updates_only;

		$is_multisite            = is_multisite();
		$word_press_status       = PackagePagePresenter::wordpress_state( $package_view->get_type(), $identifier_value );
		$word_press_enabled      = $word_press_status['active'];
		$word_press_search       = trim( $package->get_display_name() );
		$word_press_search_arg   = '' !== $word_press_search ? array( 's' => rawurlencode( $word_press_search ) ) : array();
		$word_press_action_url   = null;
		$word_press_action_label = null;
		if ( 'plugin' === $package_view->get_type() && '' !== $identifier_value && ! $is_multisite ) {
			if ( ! $word_press_enabled && current_user_can( 'activate_plugins' ) && current_user_can( 'activate_plugin', $identifier_value ) ) {
				$word_press_action_url   = add_query_arg(
					array(
						'action'   => 'activate',
						'plugin'   => rawurlencode( $identifier_value ),
						'_wpnonce' => wp_create_nonce( 'activate-plugin_' . $identifier_value ),
					) + $word_press_search_arg,
					admin_url( 'plugins.php' )
				);
				$word_press_action_label = __( 'Activate in WordPress', 'ran-booster' );
			} elseif ( $word_press_enabled && current_user_can( 'activate_plugins' ) && current_user_can( 'deactivate_plugin', $identifier_value ) ) {
				$word_press_action_url   = add_query_arg(
					array(
						'action'   => 'deactivate',
						'plugin'   => rawurlencode( $identifier_value ),
						'_wpnonce' => wp_create_nonce( 'deactivate-plugin_' . $identifier_value ),
					) + $word_press_search_arg,
					admin_url( 'plugins.php' )
				);
				$word_press_action_label = __( 'Deactivate in WordPress', 'ran-booster' );
			}
		} elseif ( ! $word_press_enabled && 'theme' === $package_view->get_type() && '' !== $identifier_value && current_user_can( $is_multisite ? 'manage_network_themes' : 'switch_themes' ) ) {
			$word_press_action_url   = add_query_arg(
				array(
					'action'                               => $is_multisite ? 'enable' : 'activate',
					$is_multisite ? 'theme' : 'stylesheet' => rawurlencode( $identifier_value ),
					'_wpnonce'                             => wp_create_nonce( ( $is_multisite ? 'enable-theme_' : 'switch-theme_' ) . $identifier_value ),
				),
				AdminRoutes::admin_url( 'themes.php' )
			);
			$word_press_action_label = $is_multisite ? __( 'Enable theme', 'ran-booster' ) : __( 'Activate theme', 'ran-booster' );
		}

		$source_summary = 'branch' === $package_current_source
			? self::branch_source_summary( (string) $package->get_branch() )
			: (string) ( $package_source_choices[ $package_current_source ]['heading'] ?? __( 'Unavailable update source', 'ran-booster' ) );

		$release_summary                = is_array( $package_source['release_summary'] ?? null )
			? $package_source['release_summary']
			: null;
		$immutability_facts             = self::extract_release_immutability_facts( $release_summary );
		$release_not_immutable_warning  = self::release_not_immutable_warning(
			$package_current_source,
			$deployment_policy,
			$immutability_facts['publication_immutable'],
			$immutability_facts['provenance_verified'],
			$immutability_facts['version'],
			$package->get_provider_code()
		);
		$update_source_update_available = $release_managed
			&& is_array( $release_summary )
			&& true === ( $release_summary['update_available'] ?? false );
		$update_source_track_label      = '';
		if ( $release_managed ) {
			$installed_ver             = is_string( $release_summary['installed_version'] ?? null ) && '' !== trim( $release_summary['installed_version'] )
				? trim( $release_summary['installed_version'] )
				: trim( (string) $package->get_version() );
			$channel_candidate         = $release_summary['channel'] ?? ( $package_source['channel'] ?? null );
			$channel                   = is_string( $channel_candidate )
				&& in_array( $channel_candidate, array( 'stable', 'prerelease' ), true )
				? $channel_candidate
				: null;
			$track_label               = null !== $channel
				? self::release_track_label( $channel, true )
				: '';
			$update_source_track_label = $track_label;
			$bare_version              = ltrim( $installed_ver, 'vV' );
			if ( '' !== $bare_version && '' !== $track_label ) {
				$update_source_summary_detail = sprintf(
					/* translators: 1: installed package version without leading v, 2: release track label such as Stable track or Preview track. */
					esc_html__( 'v%1$s installed · %2$s', 'ran-booster' ),
					esc_html( $bare_version ),
					esc_html( $track_label )
				);
			} elseif ( '' !== $bare_version ) {
				$update_source_summary_detail = sprintf(
					/* translators: %s: installed package version without leading v. */
					esc_html__( 'v%s installed', 'ran-booster' ),
					esc_html( $bare_version )
				);
			} else {
				$update_source_summary_detail = esc_html( $track_label );
			}
		} else {
			$branch_label = '' !== trim( $saved_branch )
				? trim( $saved_branch )
				: __( 'repository default', 'ran-booster' );
			if ( null !== $deployed_commit ) {
				$deployed_ref = sprintf(
					'<code class="ran-booster-update-source__summary-ref">%s</code>',
					esc_html(
						sprintf(
							/* translators: 1: repository branch name, 2: short deployed commit hash. */
							__( '%1$s @ %2$s', 'ran-booster' ),
							$branch_label,
							$deployed_commit
						)
					)
				);
				$deployed_date                = self::format_site_date( $deployed_at );
				$update_source_summary_detail = '' !== $deployed_date
					? sprintf(
						/* translators: 1: monospace branch and short commit reference, 2: site-formatted date of the last deployment. */
						esc_html__( '%1$s · deployed %2$s', 'ran-booster' ),
						$deployed_ref,
						esc_html( $deployed_date )
					)
					: $deployed_ref;
			} else {
				$update_source_summary_detail = sprintf(
					/* translators: %s: repository branch name. */
					esc_html__( '%s · not deployed by Booster yet', 'ran-booster' ),
					esc_html( $branch_label )
				);
			}
		}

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
		$edit_identity_conflict          = $repository_identity_conflict
			|| in_array( 'repository_identity_conflict', $edit_readiness_reasons, true )
			|| ( is_array( $package_branch_readiness['identity_conflicts'] ?? null )
				&& array() !== $package_branch_readiness['identity_conflicts'] );
		$edit_readiness_repository_id    = $edit_identity_conflict
			? ''
			: AdminRoutes::repository_id( $edit_readiness_repository['repository_id'] ?? null );
		$edit_push_repository_id         = '' !== $edit_readiness_repository_id
			? $edit_readiness_repository_id
			: ( ! $edit_identity_conflict
				? (string) ( $package->get_provider_repository_id() ?? '' )
				: '' );
		$package_repository_detail_url   = PackagePagePresenter::repository_detail_url( $admin_url, $stored_provider_code, $edit_push_repository_id, ! $provider_unavailable );
		$package_provider_settings_url   = PackagePagePresenter::provider_settings_url( $admin_url, $stored_provider_code, ! $provider_unavailable );
		$package_push_setup_url          = $package_awaiting_first_push
			? PackagePagePresenter::push_to_deploy_url( $admin_url, $stored_provider_code, $edit_push_repository_id, ! $provider_unavailable )
			: null;

		$word_press_screen_url = 'plugin' === $package_view->get_type()
			? ( current_user_can( $is_multisite ? 'manage_network_plugins' : 'activate_plugins' ) ? AdminRoutes::admin_url( 'plugins.php' ) : '' )
			: ( current_user_can( $is_multisite ? 'manage_network_themes' : 'switch_themes' ) ? AdminRoutes::admin_url( 'themes.php' ) : '' );
		if ( '' !== $word_press_screen_url && '' !== $word_press_search ) {
			$word_press_search_key = 'theme' === $package_view->get_type() && ! $is_multisite ? 'search' : 's';
			$word_press_screen_url = add_query_arg( $word_press_search_key, rawurlencode( $word_press_search ), $word_press_screen_url );
		}

		$direct_filesystem_warning = ! $release_managed && ! $package_source_unavailable
			? self::direct_filesystem_warning( false )
			: null;
		$reinstall_eligibility     = self::reinstall_eligibility_from_readiness( $package, $readiness, $latest_attempt, $package_working_copy );
		if ( $reinstall_eligibility['needs_attention'] && current_user_can( 'manage_options' ) ) {
			$reinstall_eligibility['activity_url'] = self::attempt_or_package_activity_url( $admin_url, $stored_provider_code, $package_view->get_type(), $identifier_value, $latest_attempt );
		}

		return array(
			'provider_options'                    => $provider_options,
			'submitted_action'                    => $submitted_action,
			'selected_credential_id'              => $selected_credential_id,
			'repository_value'                    => $repository_value,
			'branch_value'                        => $branch_value,
			'subdirectory_value'                  => $subdirectory_value,
			'saved_subdirectory_value'            => $saved_subdirectory,
			'saved_branch_value'                  => $saved_branch,
			'package_deployed_commit'             => $deployed_commit,
			'update_source_summary_detail'        => $update_source_summary_detail,
			'update_source_track_label'           => $update_source_track_label,
			'update_source_update_available'      => $update_source_update_available,
			'release_not_immutable_warning'       => $release_not_immutable_warning,
			'deployment_policy'                   => $deployment_policy,
			'stored_deployment_policy'            => $stored_deployment_policy,
			'identifier_value'                    => $identifier_value,
			'stored_provider_code'                => $stored_provider_code,
			'provider_code'                       => $provider_code,
			'provider_repository_id'              => $provider_repository_id,
			'provider_repository_identity_source' => $identity_source,
			'selected_provider_option'            => $selected_provider_option,
			'provider_unavailable'                => $provider_unavailable,
			'provider_unavailable_lead_html'      => $provider_unavailable
				? self::unavailable_provider_edit_lead_html( $stored_provider_code, $selected_provider_option, $package_provider_settings, $admin_url )
				: '',
			'provider_label'                      => $provider_label,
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
			'word_press_state'                    => $word_press_status['label'],
			'word_press_action_url'               => $word_press_action_url,
			'word_press_action_label'             => $word_press_action_label,
			'word_press_screen_url'               => $word_press_screen_url,
			'package_settings_save_label'         => 'plugin' === $package_view->get_type()
				? __( 'Save plugin settings', 'ran-booster' )
				: __( 'Save theme settings', 'ran-booster' ),
			'source_summary'                      => $source_summary,
			'package_paused'                      => $package_paused,
			'package_paused_text'                 => self::paused_sentence_html( current_user_can( 'manage_options' ) ),
			'automation_summary'                  => self::policy_label( $package->get_deployment_policy() ),
			'package_awaiting_first_push'         => $package_awaiting_first_push,
			'package_push_setup_url'              => $package_push_setup_url,
			'package_repository_detail_url'       => $package_repository_detail_url,
			'package_provider_settings_url'       => $package_provider_settings_url,
			'readiness'                           => $readiness,
			'reinstall_eligibility'               => $reinstall_eligibility,
		) + ( null !== $direct_filesystem_warning ? array( 'direct_filesystem_warning' => $direct_filesystem_warning ) : array() );
	}

	/** Build the specific attempt review Activity URL when attempt/reference exist, falling back to package Activity. */
	private static function attempt_or_package_activity_url( string $admin_url, string $provider_code, string $package_type, string $identifier, ?DeploymentAttempt $latest_attempt ): string {
		$base = $admin_url . '?page=ran-booster&tab=troubleshooting&panel=activity';
		$safe = $latest_attempt instanceof DeploymentAttempt ? $latest_attempt->safe_data() : null;
		$id   = is_array( $safe ) && is_int( $safe['id'] ?? null ) ? $safe['id'] : 0;
		$ref  = is_array( $safe ) && is_string( $safe['correlation_id'] ?? null ) ? $safe['correlation_id'] : '';

		return $id > 0 && '' !== $ref
			? $base . '&attempt=' . rawurlencode( (string) $id ) . '&reference=' . rawurlencode( $ref )
			: $base . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( $provider_code, $package_type, $identifier ) ) );
	}

	/**
	 * Resolve where an operator restores an unavailable Git provider without sending third-party providers to Extensions.
	 *
	 * @param array<string, string>|null $restore_args Explicit Booster restore query args, empty when none apply, or null to infer.
	 * @return array{kind: 'booster'|'plugins'|'none', url: string}
	 */
	public static function unavailable_provider_restore_target(
		string $provider_code,
		?array $restore_args,
		string $admin_url,
		bool $can_manage_options
	): array {
		$effective_args = $restore_args ?? match ( true ) {
			'gh' === $provider_code => array(
				'page' => 'ran-booster',
				'tab'  => 'gh',
			),
			ProviderSettingsPresenter::is_catalogue_provider( $provider_code ) => array(
				'page' => 'ran-booster-extensions',
			),
			default => array(),
		};

		if ( array() !== $effective_args ) {
			return array(
				'kind' => 'booster',
				'url'  => $can_manage_options ? add_query_arg( $effective_args, $admin_url ) : '',
			);
		}

		$is_multisite = is_multisite();

		return current_user_can( $is_multisite ? 'manage_network_plugins' : 'activate_plugins' )
			? array(
				'kind' => 'plugins',
				'url'  => AdminRoutes::admin_url( 'plugins.php' ),
			)
			: array(
				'kind' => 'none',
				'url'  => '',
			);
	}

	/**
	 * Build the escaped lead HTML for the package edit screen's unavailable-provider notice.
	 *
	 * @param array<string, mixed> $selected_provider_option
	 * @param array<string, mixed> $package_provider_settings
	 */
	private static function unavailable_provider_edit_lead_html(
		string $provider_code,
		array $selected_provider_option,
		array $package_provider_settings,
		string $admin_url
	): string {
		if ( is_string( $selected_provider_option['unavailable_message'] ?? null ) ) {
			return esc_html( $selected_provider_option['unavailable_message'] );
		}

		$restore_args = null;
		if ( is_array( $package_provider_settings['restore_args'] ?? null ) ) {
			$restore_args = array();
			foreach ( $package_provider_settings['restore_args'] as $arg_key => $arg_value ) {
				if ( is_string( $arg_key ) && is_string( $arg_value ) ) {
					$restore_args[ $arg_key ] = $arg_value;
				}
			}
		}

		$target     = self::unavailable_provider_restore_target( $provider_code, $restore_args, $admin_url, current_user_can( 'manage_options' ) );
		$link_open  = '' !== $target['url'] ? '<a href="' . esc_url( $target['url'] ) . '">' : '';
		$link_close = '' !== $target['url'] ? '</a>' : '';

		return match ( $target['kind'] ) {
			'booster' => sprintf(
				/* translators: 1: opening link tag to where the provider is restored, or nothing; 2: closing link tag, or nothing. */
				esc_html__( 'This package remains linked, but it cannot be deployed or changed except to turn updates off until its Git provider is %1$sregistered again%2$s.', 'ran-booster' ),
				$link_open,
				$link_close
			),
			'plugins' => sprintf(
				/* translators: 1: opening link tag to WordPress Plugins; 2: closing link tag. */
				esc_html__( 'This package remains linked, but it cannot be deployed or changed except to turn updates off until its supplying plugin is reinstalled or reactivated in %1$sPlugins%2$s.', 'ran-booster' ),
				$link_open,
				$link_close
			),
			'none' => esc_html__( 'This package remains linked, but it cannot be deployed or changed except to turn updates off until its supplying plugin is reinstalled or reactivated.', 'ran-booster' ),
		};
	}

	/**
	 * Extract nullable immutability facts and version label from a display array without storing state (#890, #1434).
	 *
	 * @param array<string, mixed>|null $facts
	 * @return array{publication_immutable: ?bool, provenance_verified: ?bool, version: ?string}
	 */
	private static function extract_release_immutability_facts( ?array $facts ): array {
		if ( null === $facts ) {
			return array(
				'publication_immutable' => null,
				'provenance_verified'   => null,
				'version'               => null,
			);
		}
		$publication_immutable = is_bool( $facts['publication_immutable'] ?? null ) ? $facts['publication_immutable'] : null;
		$provenance_verified   = is_bool( $facts['provenance_verified'] ?? null ) ? $facts['provenance_verified'] : null;
		$version               = null;
		foreach ( array( 'release_version', 'latest_version', 'tag' ) as $version_key ) {
			if ( is_string( $facts[ $version_key ] ?? null ) && '' !== trim( $facts[ $version_key ] ) ) {
				$version = trim( $facts[ $version_key ] );
				break;
			}
		}

		return array(
			'publication_immutable' => $publication_immutable,
			'provenance_verified'   => $provenance_verified,
			'version'               => $version,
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
	 * Format a stored UTC timestamp (in the site's timezone) or a date-only
	 * `YYYY-MM-DD` calendar date (preserving calendar-date semantics without a
	 * UTC-to-local day shift) using WordPress's configured `date_format`.
	 *
	 * @param (callable(string, int, ?DateTimeZone): (string|false))|null $date_formatter Optional `wp_date` callback.
	 * @param (callable(string): mixed)|null                              $option_reader  Optional `get_option` callback.
	 */
	public static function format_site_date(
		?string $value,
		bool $preserve_unparseable = false,
		?callable $date_formatter = null,
		?callable $option_reader = null
	): string {
		if ( null === $value ) {
			return '';
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return $preserve_unparseable ? trim( $value ) : '';
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return '';
		}
		$date_format = null !== $option_reader
			? $option_reader( 'date_format' )
			: ( function_exists( 'get_option' ) ? \get_option( 'date_format' ) : '' );
		$format      = is_string( $date_format ) && '' !== trim( $date_format )
			? trim( $date_format )
			: 'F j, Y';

		$timestamp = RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( $trimmed );
		if ( null !== $timestamp ) {
			if ( null === $date_formatter && ! function_exists( 'wp_date' ) ) {
				return gmdate( $format, $timestamp );
			}
			$formatted = null !== $date_formatter ? $date_formatter( $format, $timestamp, null ) : \wp_date( $format, $timestamp );

			return is_string( $formatted ) && '' !== trim( $formatted ) ? trim( $formatted ) : '';
		}

		if ( 1 === preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $trimmed, $parts )
			&& (int) $parts[1] >= 1
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			$utc  = new DateTimeZone( 'UTC' );
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $trimmed, $utc );
			if ( $date instanceof DateTimeImmutable && $date->format( 'Y-m-d' ) === $trimmed ) {
				if ( null === $date_formatter && ! function_exists( 'wp_date' ) ) {
					return $date->format( $format );
				}
				$formatted = null !== $date_formatter ? $date_formatter( $format, $date->getTimestamp(), $utc ) : \wp_date( $format, $date->getTimestamp(), $utc );

				return is_string( $formatted ) && '' !== trim( $formatted ) ? trim( $formatted ) : $trimmed;
			}
		}

		return $preserve_unparseable ? $trimmed : '';
	}

	/**
	 * Format a Unix timestamp or UTC timestamp string in the site's configured
	 * date and time format and timezone.
	 *
	 * @param int|string                                   $value                   Unix timestamp, UTC ISO-8601, or UTC `Y-m-d H:i:s`.
	 * @param (callable(string, int): (string|false))|null $date_formatter          Optional `wp_date` callback.
	 * @param (callable(string): mixed)|null               $option_reader           Optional `get_option` callback.
	 * @param bool                                         $fallback_to_wp_defaults Whether empty format options fall back to WordPress defaults.
	 */
	public static function format_site_datetime(
		int|string $value,
		?callable $date_formatter = null,
		?callable $option_reader = null,
		bool $fallback_to_wp_defaults = true
	): string {
		$timestamp = RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( $value );
		if ( null === $timestamp ) {
			return is_string( $value ) ? $value : '';
		}
		if ( null === $date_formatter && ! function_exists( 'wp_date' ) ) {
			return is_string( $value ) ? $value : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
		}
		if ( null === $option_reader && ! function_exists( 'get_option' ) ) {
			return is_string( $value ) ? $value : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
		}
		$date_format = null !== $option_reader ? $option_reader( 'date_format' ) : \get_option( 'date_format' );
		$time_format = null !== $option_reader ? $option_reader( 'time_format' ) : \get_option( 'time_format' );
		$date_part   = is_string( $date_format ) ? trim( $date_format ) : '';
		$time_part   = is_string( $time_format ) ? trim( $time_format ) : '';
		if ( $fallback_to_wp_defaults ) {
			$date_part = '' !== $date_part ? $date_part : 'F j, Y';
			$time_part = '' !== $time_part ? $time_part : 'g:i a';
		}
		$format = trim( $date_part . ' ' . $time_part );
		if ( '' === $format ) {
			return is_string( $value ) ? $value : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
		}
		$formatted = null !== $date_formatter ? $date_formatter( $format, $timestamp ) : \wp_date( $format, $timestamp );

		return is_string( $formatted ) && '' !== trim( $formatted )
			? trim( $formatted )
			: ( is_string( $value ) ? $value : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) );
	}

	/**
	 * Render a past UTC timestamp in the site's date and time format inside
	 * `<time datetime="...Z">`, keeping the exact UTC instant in the attribute.
	 *
	 * @param int|string|null                              $value                   Unix timestamp, UTC ISO-8601, or UTC `Y-m-d H:i:s`.
	 * @param string                                       $css_class               Optional CSS class for `<time>`.
	 * @param (callable(string, int): (string|false))|null $date_formatter          Optional `wp_date` callback.
	 * @param (callable(string): mixed)|null               $option_reader           Optional `get_option` callback.
	 * @param bool                                         $fallback_to_wp_defaults Whether empty format options fall back to WordPress defaults.
	 */
	public static function site_time_html(
		int|string|null $value,
		string $css_class = '',
		?callable $date_formatter = null,
		?callable $option_reader = null,
		bool $fallback_to_wp_defaults = true
	): string {
		$escape_html = static fn ( string $text ): string => function_exists( 'esc_html' )
			? \esc_html( $text )
			: htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$escape_attr = static fn ( string $text ): string => function_exists( 'esc_attr' )
			? \esc_attr( $text )
			: htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$timestamp   = RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( $value );
		$class_attr  = '' !== trim( $css_class ) ? ' class="' . $escape_attr( trim( $css_class ) ) . '"' : '';
		if ( null === $timestamp ) {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				return '';
			}
			$escaped = $escape_html( trim( $value ) );

			return '' !== $class_attr ? '<span' . $class_attr . '>' . $escaped . '</span>' : $escaped;
		}
		$display = self::format_site_datetime( $timestamp, $date_formatter, $option_reader, $fallback_to_wp_defaults );
		if ( '' === $display ) {
			return '';
		}

		return '<time' . $class_attr . ' datetime="' . $escape_attr( gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) ) . '">' . $escape_html( $display ) . '</time>';
	}

	/**
	 * Format a stored UTC branch-check timestamp in the site's date and time
	 * format while keeping exact ISO-8601 UTC for `<time datetime>`.
	 *
	 * @return array{display: string, datetime: string}
	 */
	private static function format_list_timestamp( ?string $value ): array {
		$timestamp = RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( $value );
		if ( null === $timestamp ) {
			return array(
				'display'  => '',
				'datetime' => '',
			);
		}

		return array(
			'display'  => self::format_site_datetime( $timestamp ),
			'datetime' => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
		);
	}

	/**
	 * Build the canonical Release readiness rows, warnings, count and badge verdict (#965).
	 *
	 * Shared by the package page, the switch panel (#894 slice 3) and the install
	 * form (#894 slice 4) so one repository yields identical gates, order and
	 * wording everywhere they appear.
	 *
	 * @param 'package_page'|'switch_panel'|'install_form' $surface
	 * @param 'plugin'|'theme'                             $package_type
	 * @param array{id?:int,status:string,reason:string,checked_at?:int,rejections?:list<string>}|false|null $last_check
	 * @param array{
	 *   repository_blocker?: string,
	 *   updates_forced_off?: bool,
	 *   manage_credentials_url?: ?string,
	 *   provider_access_reason?: ?string,
	 *   published_releases_message?: ?string,
	 *   failure_code?: string,
	 *   failure_reason?: string,
	 *   failure_reasons?: list<string>,
	 *   failure_detail?: string,
	 *   requires_php?: ?string,
	 *   requires_wordpress?: ?string,
	 *   checked?: ?bool,
	 *   checked_through?: ?string,
	 *   layout_verified?: bool,
	 *   publication_immutable?: ?bool,
	 *   provenance_verified?: ?bool,
	 *   release_version?: ?string
	 * } $context
	 * @return array{
	 *   surface: 'package_page'|'switch_panel'|'install_form',
	 *   gates: list<array{
	 *     key: string,
	 *     label: string,
	 *     state: 'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',
	 *     passed: bool,
	 *     message: string,
	 *     fix_url: ?string,
	 *     fix_label: ?string
	 *   }>,
	 *   warnings: list<array{
	 *     key: string,
	 *     label: string,
	 *     state: 'is-warning',
	 *     message: string,
	 *     fix_url: ?string,
	 *     fix_label: ?string
	 *   }>,
	 *   passed_count: int,
	 *   total_count: int,
	 *   badge_label: string,
	 *   badge_intent: 'stable'|'medium'|'high',
	 *   is_ready: bool,
	 *   checked_at: ?int
	 * }
	 */
	public static function release_readiness(
		string $surface = 'package_page',
		string $package_type = 'plugin',
		?ReleaseTrackingEligibility $eligibility = null,
		?ReleaseTrackingStatus $status = null,
		array|false|null $last_check = null,
		DeploymentPolicy|string|null $deployment_policy = null,
		?bool $release_immutable = null,
		array $context = array()
	): array {
		$include_installed = 'install_form' !== $surface;
		$is_theme          = 'theme' === $package_type;

		$effective_eligibility  = $eligibility ?? $status?->eligibility();
		$eligibility_code       = $effective_eligibility?->code() ?? '';
		$policy                 = $deployment_policy instanceof DeploymentPolicy
			? $deployment_policy->value
			: ( is_string( $deployment_policy ) && '' !== $deployment_policy
				? $deployment_policy
				: ( $status?->deployment_policy() ?? DeploymentPolicy::MANUAL->value ) );
		$updates_off            = true === ( $context['updates_forced_off'] ?? false )
			|| DeploymentPolicy::DISABLED->value === $policy;
		$repository_blocker     = is_string( $context['repository_blocker'] ?? null )
			? $context['repository_blocker']
			: ( null !== $status ? ReleaseTrackingOperations::repository_blocker( $status ) : '' );
		$preflight              = $status?->preflight();
		$failure_code           = is_string( $context['failure_code'] ?? null ) && '' !== $context['failure_code']
			? $context['failure_code']
			: ( $status?->failure_code() ?? '' );
		$failure_reason         = is_string( $context['failure_reason'] ?? null ) && '' !== $context['failure_reason']
			? $context['failure_reason']
			: ( $preflight?->reason_code() ?? '' );
		$failure_detail         = is_string( $context['failure_detail'] ?? null ) && '' !== $context['failure_detail']
			? $context['failure_detail']
			: ( $preflight?->detail_text() ?? '' );
		$manage_credentials_url = is_string( $context['manage_credentials_url'] ?? null ) && '' !== trim( $context['manage_credentials_url'] )
			? trim( $context['manage_credentials_url'] )
			: null;
		$provider_access_reason = is_string( $context['provider_access_reason'] ?? null ) && '' !== trim( $context['provider_access_reason'] )
			? trim( $context['provider_access_reason'] )
			: null;

		$check_code      = is_array( $last_check ) ? ReleaseTrackingOperations::check_code( $last_check, $updates_off, true === $status?->update_available() ) : '';
		$check_status    = is_array( $last_check ) ? $last_check['status'] : '';
		$check_reason    = is_array( $last_check ) ? $last_check['reason'] : '';
		$check_no_result = in_array( $check_code, array( '', 'refresh_unchecked', 'refresh_skipped_disabled', 'refresh_skipped_forced_off' ), true );
		$checked_at      = is_array( $last_check ) && ! $check_no_result && is_int( $last_check['checked_at'] ?? null ) && $last_check['checked_at'] > 0
			? $last_check['checked_at']
			: null;

		$legacy_check_rejection = 'rejected' === $check_status && is_string( $check_reason ) && '' !== $check_reason && 'candidate_rejected' !== $check_reason
			? $check_reason
			: '';
		$failure_reasons        = self::collect_release_rejection_reasons(
			$context['failure_reasons'] ?? null,
			$preflight?->rejection_reasons() ?? array(),
			is_array( $last_check ) ? ( $last_check['rejections'] ?? null ) : null,
			'' !== $failure_reason ? $failure_reason : $legacy_check_rejection
		);

		$remote_checked             = is_bool( $context['checked'] ?? null )
			? $context['checked']
			: (
				( is_array( $last_check ) && ! $check_no_result )
				|| ( null === $last_check && ! $updates_off && true === $status?->update_available() )
				|| '' !== $failure_reason
				|| array() !== $failure_reasons
				|| ( '' !== $failure_code && ! in_array( $failure_code, self::LOCAL_ONLY_RELEASE_FAILURES, true ) )
			);
		$checked_through            = is_string( $context['checked_through'] ?? null ) && '' !== $context['checked_through']
			? $context['checked_through']
			: null;
		$published_releases_message = is_string( $context['published_releases_message'] ?? null ) && '' !== trim( $context['published_releases_message'] )
			? trim( $context['published_releases_message'] )
			: null;

		$definitions = self::release_readiness_gate_definitions( $is_theme, $include_installed, $published_releases_message );
		$order       = array_keys( $definitions );

		// Resolve every failed gate in dependency order (#1493):
		// 1. Repository access (blocks remote gates 3–8; independent of local Gate 2 unless repo/provider invalid)
		// 2. Installed identity & Update URI (local files; independent of remote checks)
		// 3. Published releases -> 4. Single ZIP -> 5. ZIP folder -> 6. Update URI + Version + Compatibility (reported together).
		$resolved = self::resolve_release_readiness_failures(
			$include_installed,
			$is_theme,
			$eligibility_code,
			$repository_blocker,
			$failure_code,
			$failure_reasons,
			$failure_detail,
			$check_code,
			$check_status,
			$check_reason,
			$last_check,
			$remote_checked,
			$manage_credentials_url,
			$provider_access_reason,
			$context['requires_php'] ?? null,
			$context['requires_wordpress'] ?? null,
			$status?->identifier() ?? ''
		);
		$failures = $resolved['failures'];
		if ( array() !== $failures && 'succeeded' === $check_status && 'no_candidates' !== $check_reason ) {
			$checked_at = null;
		}

		$through_index      = null !== $checked_through ? array_search( $checked_through, $order, true ) : false;
		$remote_blocker     = null;
		$group_six_keys     = array( 'update_uri_header', 'version_header', 'site_compatibility' );
		$group_six_failed   = isset( $failures['update_uri_header'] ) || isset( $failures['version_header'] ) || isset( $failures['site_compatibility'] );
		$layout_verified    = true === ( $context['layout_verified'] ?? false );
		$gates              = array();
		$passed_count       = 0;
		$has_error          = false;
		$header_unreadable  = $resolved['header_unreadable'];
		$update_uri_missing = $resolved['update_uri_missing'];

		foreach ( $order as $index => $key ) {
			$definition = $definitions[ $key ];

			if ( 'installed_identity' === $key ) {
				if ( $resolved['blocks_installed_identity'] ) {
					$row = self::release_readiness_row( $key, $definition['label'], 'is-pending', false, $definitions['repository_access']['blocked'] );
				} elseif ( isset( $failures[ $key ] ) ) {
					$row = self::release_readiness_row(
						$key,
						$definition['label'],
						$failures[ $key ]['state'],
						false,
						$failures[ $key ]['message'],
						$failures[ $key ]['fix_url'],
						$failures[ $key ]['fix_label']
					);
				} elseif ( null === $effective_eligibility ) {
					$row = self::release_readiness_row(
						$key,
						$definition['label'],
						'is-pending',
						false,
						__( 'Cannot be checked until release status is available.', 'ran-booster' )
					);
				} else {
					$row = self::release_readiness_row( $key, $definition['label'], 'is-ok', true, $definition['pass'] );
				}
			} elseif ( null !== $remote_blocker ) {
				$row = self::release_readiness_row( $key, $definition['label'], 'is-pending', false, $definitions[ $remote_blocker ]['blocked'] );
			} elseif ( isset( $failures[ $key ] ) ) {
				$row = self::release_readiness_row(
					$key,
					$definition['label'],
					$failures[ $key ]['state'],
					false,
					$failures[ $key ]['message'],
					$failures[ $key ]['fix_url'],
					$failures[ $key ]['fix_label']
				);
				if ( ! in_array( $key, $group_six_keys, true ) ) {
					$remote_blocker = $key;
				}
			} elseif ( ! $remote_checked ) {
				if ( 'repository_access' === $key ) {
					$row = self::release_readiness_row(
						$key,
						$definition['label'],
						'is-pending',
						false,
						__( 'Not checked yet.', 'ran-booster' )
					);
				} else {
					$row = self::release_readiness_row(
						$key,
						$definition['label'],
						'is-pending',
						false,
						$definitions['repository_access']['waiting']
					);
				}
			} elseif ( false !== $through_index && $index > $through_index ) {
				$row = self::release_readiness_row(
					$key,
					$definition['label'],
					'is-pending',
					false,
					__( 'Checked when the latest release ZIP is inspected.', 'ran-booster' )
				);
			} elseif ( 'zip_folder' === $key && $group_six_failed && ! $layout_verified ) {
				$row = self::release_readiness_row(
					$key,
					$definition['label'],
					'is-pending',
					false,
					__( 'Can\'t check until the package headers are valid.', 'ran-booster' )
				);
			} elseif ( $header_unreadable && in_array( $key, array( 'update_uri_header', 'site_compatibility' ), true ) ) {
				$row = self::release_readiness_row(
					$key,
					$definition['label'],
					'is-pending',
					false,
					__( 'Can\'t check until the package header can be read.', 'ran-booster' )
				);
			} elseif ( $update_uri_missing && in_array( $key, array( 'version_header', 'site_compatibility' ), true ) ) {
				$row = self::release_readiness_row(
					$key,
					$definition['label'],
					'is-pending',
					false,
					__( 'Can\'t check until the Update URI header is present.', 'ran-booster' )
				);
			} else {
				$row = self::release_readiness_row(
					$key,
					$definition['label'],
					'is-ok',
					true,
					$definition['pass']
				);
			}

			if ( $row['passed'] ) {
				++$passed_count;
			}
			if ( 'is-error' === $row['state'] ) {
				$has_error = true;
			}
			$gates[] = $row;
		}

		// Warnings sit in a separate list underneath and are never counted (#965).
		// Rendered on package_page (and install_form for immutability); switch_panel only renders gates.
		$warnings              = array();
		$publication_immutable = array_key_exists( 'publication_immutable', $context )
			? ( is_bool( $context['publication_immutable'] ) ? $context['publication_immutable'] : null )
			: $release_immutable;
		$provenance_verified   = array_key_exists( 'provenance_verified', $context )
			? ( is_bool( $context['provenance_verified'] ) ? $context['provenance_verified'] : null )
			: $release_immutable;
		$warning_version       = is_string( $context['release_version'] ?? null ) && '' !== trim( $context['release_version'] )
			? trim( $context['release_version'] )
			: ( is_string( $status?->latest_version() ) && '' !== trim( $status->latest_version() )
				? trim( $status->latest_version() )
				: null );
		$immutability_warning  = 'switch_panel' !== $surface
			? self::release_not_immutable_warning(
				PackageSource::RELEASE_ASSET,
				$policy,
				$publication_immutable,
				$provenance_verified,
				$warning_version,
				is_string( $context['provider_code'] ?? null ) ? $context['provider_code'] : null
			)
			: null;
		if ( null !== $immutability_warning ) {
			$warnings[] = array(
				'key'       => 'release_not_immutable',
				'label'     => __( 'Release not immutable', 'ran-booster' ),
				'state'     => 'is-warning',
				'message'   => $immutability_warning['message'],
				'fix_url'   => '' !== $immutability_warning['docs_url'] ? $immutability_warning['docs_url'] : null,
				'fix_label' => '' !== $immutability_warning['docs_label'] ? $immutability_warning['docs_label'] : null,
			);
		}
		// Passive constant-only check so opening package Edit settings never triggers filesystem write probes.
		$direct_fs_warning = 'package_page' === $surface ? self::direct_filesystem_warning( true ) : null;
		if ( null !== $direct_fs_warning ) {
			$warnings[] = $direct_fs_warning;
		}

		$total_count = count( $gates );
		$is_ready    = $passed_count === $total_count && array() === $warnings;
		$badge_label = sprintf(
			/* translators: 1: number of passing release readiness gates, 2: total number of shown gates (7 or 8). */
			__( '%1$d of %2$d ready', 'ran-booster' ),
			$passed_count,
			$total_count
		);
		$badge_intent = $is_ready ? 'stable' : ( $has_error ? 'high' : 'medium' );

		return array(
			'surface'      => $surface,
			'gates'        => $gates,
			'warnings'     => $warnings,
			'passed_count' => $passed_count,
			'total_count'  => $total_count,
			'badge_label'  => $badge_label,
			'badge_intent' => $badge_intent,
			'is_ready'     => $is_ready,
			'checked_at'   => $checked_at,
		);
	}

	/**
	 * Passive FS_METHOD warning shared by Release readiness and Branch readiness on package Edit screens.
	 *
	 * Reads only the configured FS_METHOD constant so routine Edit GET requests never trigger
	 * WordPress get_filesystem_method() temporary-file writes.
	 *
	 * @internal
	 * @return array{key:string, label:string, state:'is-warning', message:string, fix_url:?string, fix_label:?string}|null
	 */
	public static function direct_filesystem_warning( bool $release_managed = false ): ?array {
		$configured_fs_method = LocalTroubleshootingService::configured_non_direct_filesystem_method();
		if ( null === $configured_fs_method ) {
			return null;
		}
		$can_open_diagnostics = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );

		return array(
			'key'       => 'direct_filesystem_unavailable',
			'label'     => __( 'Direct filesystem writes unavailable', 'ran-booster' ),
			'state'     => 'is-warning',
			'message'   => sprintf(
				$release_managed
					/* translators: %s: WordPress filesystem method configured via FS_METHOD, such as ftpext or ssh2. */
					? __( 'FS_METHOD is set to %s in wp-config.php, so direct filesystem writes are unavailable for unattended release updates.', 'ran-booster' )
					/* translators: %s: WordPress filesystem method configured via FS_METHOD, such as ftpext or ssh2. */
					: __( 'FS_METHOD is set to %s in wp-config.php, so direct filesystem writes are unavailable for unattended package updates.', 'ran-booster' ),
				$configured_fs_method
			),
			'fix_url'   => $can_open_diagnostics ? AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics' ) : null,
			'fix_label' => $can_open_diagnostics ? __( 'Open Diagnostics', 'ran-booster' ) : null,
		);
	}

	/**
	 * Ordered gate definitions (8 gates on package page and switch panel; 7 on install form).
	 *
	 * @return array<string, array{label:string, pass:string, waiting:string, blocked:string}>
	 */
	private static function release_readiness_gate_definitions(
		bool $is_theme,
		bool $include_installed,
		?string $published_releases_message = null
	): array {
		$gates = array(
			'repository_access' => array(
				'label'   => __( 'Repository access', 'ran-booster' ),
				'pass'    => __( 'Booster reached the repository at the last check.', 'ran-booster' ),
				'waiting' => __( 'Checked once repository access is confirmed.', 'ran-booster' ),
				'blocked' => __( 'Can\'t check until repository access is confirmed.', 'ran-booster' ),
			),
		);

		if ( $include_installed ) {
			$gates['installed_identity'] = array(
				'label'   => __( 'Installed identity and Update URI', 'ran-booster' ),
				'pass'    => __( 'Package identity and Update URI match the repository.', 'ran-booster' ),
				'waiting' => __( 'Checked once installed identity and Update URI pass.', 'ran-booster' ),
				'blocked' => __( 'Can\'t check until installed identity and Update URI pass.', 'ran-booster' ),
			);
		}

		$gates['published_releases'] = array(
			'label'   => __( 'Repository has published releases', 'ran-booster' ),
			'pass'    => $published_releases_message ?? __( 'Published releases are available for the selected track.', 'ran-booster' ),
			'waiting' => __( 'Checked once the repository has published releases.', 'ran-booster' ),
			'blocked' => __( 'Can\'t check until the repository has published releases.', 'ran-booster' ),
		);
		$gates['single_zip']         = array(
			'label'   => __( 'Latest release has one ZIP', 'ran-booster' ),
			'pass'    => __( 'The latest release has one verifiable ZIP asset.', 'ran-booster' ),
			'waiting' => __( 'Checked once the release has one ZIP.', 'ran-booster' ),
			'blocked' => __( 'Can\'t check until the release has one ZIP.', 'ran-booster' ),
		);
		$gates['zip_folder']         = array(
			'label'   => $is_theme
				? __( 'ZIP folder matches this theme', 'ran-booster' )
				: __( 'ZIP folder matches this plugin', 'ran-booster' ),
			'pass'    => $is_theme
				? __( 'The ZIP folder matches this theme.', 'ran-booster' )
				: __( 'The ZIP folder matches this plugin.', 'ran-booster' ),
			'waiting' => $is_theme
				? __( 'Checked once the ZIP folder matches this theme.', 'ran-booster' )
				: __( 'Checked once the ZIP folder matches this plugin.', 'ran-booster' ),
			'blocked' => $is_theme
				? __( 'Can\'t check until the ZIP folder matches this theme.', 'ran-booster' )
				: __( 'Can\'t check until the ZIP folder matches this plugin.', 'ran-booster' ),
		);
		$gates['update_uri_header']  = array(
			'label'   => __( 'Update URI header', 'ran-booster' ),
			'pass'    => __( 'The release ZIP Update URI header matches this repository.', 'ran-booster' ),
			'waiting' => __( 'Checked once the Update URI header matches.', 'ran-booster' ),
			'blocked' => __( 'Can\'t check until the Update URI header matches.', 'ran-booster' ),
		);
		$gates['version_header']     = array(
			'label'   => __( 'Version header matches tag', 'ran-booster' ),
			'pass'    => __( 'The packaged Version header matches the release tag.', 'ran-booster' ),
			'waiting' => __( 'Checked once the Version header matches the tag.', 'ran-booster' ),
			'blocked' => __( 'Can\'t check until the Version header matches the tag.', 'ran-booster' ),
		);
		$gates['site_compatibility'] = array(
			'label'   => __( 'Compatible with this site', 'ran-booster' ),
			'pass'    => __( 'The release meets this site\'s WordPress and PHP requirements.', 'ran-booster' ),
			'waiting' => __( 'Checked once the release is compatible with this site.', 'ran-booster' ),
			'blocked' => __( 'Can\'t check until the release is compatible with this site.', 'ran-booster' ),
		);

		return $gates;
	}

	/**
	 * Build one readiness gate row.
	 *
	 * @param 'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral' $state
	 * @return array{
	 *   key: string,
	 *   label: string,
	 *   state: 'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',
	 *   passed: bool,
	 *   message: string,
	 *   fix_url: ?string,
	 *   fix_label: ?string
	 * }
	 */
	private static function release_readiness_row(
		string $key,
		string $label,
		string $state,
		bool $passed,
		string $message,
		?string $fix_url = null,
		?string $fix_label = null
	): array {
		return array(
			'key'       => $key,
			'label'     => $label,
			'state'     => $state,
			'passed'    => $passed,
			'message'   => $message,
			'fix_url'   => $fix_url,
			'fix_label' => $fix_label,
		);
	}

	/**
	 * Collect ordered, deduplicated rejection reasons from live context, preflight, and stored checks.
	 *
	 * @param list<string> $preflight_reasons
	 * @return list<string>
	 */
	private static function collect_release_rejection_reasons(
		mixed $context_reasons,
		array $preflight_reasons,
		mixed $last_check_reasons,
		string $single_reason
	): array {
		$sources = array(
			is_array( $context_reasons ) ? $context_reasons : array(),
			$preflight_reasons,
			is_array( $last_check_reasons ) ? $last_check_reasons : array(),
			'' !== $single_reason ? array( $single_reason ) : array(),
		);
		$reasons = array();
		foreach ( $sources as $source ) {
			foreach ( $source as $value ) {
				if ( is_string( $value ) && '' !== $value && ! in_array( $value, $reasons, true ) ) {
					$reasons[] = $value;
				}
			}
		}

		return $reasons;
	}

	/**
	 * Resolve every failing release readiness gate in dependency order (#1493).
	 *
	 * Gate 2 (local installed identity) is evaluated independently of remote gates 1 and 3–8.
	 * Group 6 (Update URI header, Version header, and site compatibility) reports all simultaneous failures together.
	 *
	 * @param list<string>                                                                                  $failure_reasons
	 * @param array{id?:int,status:string,reason:string,checked_at?:int,rejections?:list<string>}|false|null $last_check
	 * @return array{
	 *   failures: array<string, array{state:'is-warning'|'is-error', message:string, fix_url:?string, fix_label:?string}>,
	 *   blocks_installed_identity: bool,
	 *   header_unreadable: bool,
	 *   update_uri_missing: bool
	 * }
	 */
	private static function resolve_release_readiness_failures(
		bool $include_installed,
		bool $is_theme,
		string $eligibility_code,
		string $repository_blocker,
		string $failure_code,
		array $failure_reasons,
		string $failure_detail,
		string $check_code,
		string $check_status,
		string $check_reason,
		array|false|null $last_check,
		bool $remote_checked,
		?string $manage_credentials_url,
		?string $provider_access_reason,
		mixed $requires_php = null,
		mixed $requires_wordpress = null,
		string $package_identifier = ''
	): array {
		$make   = static fn ( string $state, string $message, ?string $fix_url = null, ?string $fix_label = null ): array => array(
			'state'     => 'is-warning' === $state ? 'is-warning' : 'is-error',
			'message'   => $message,
			'fix_url'   => $fix_url,
			'fix_label' => $fix_label,
		);
		$result = static fn ( array $gate_failures, bool $blocks_local = false, bool $unreadable_header = false, bool $missing_uri = false ): array => array(
			'failures'                  => $gate_failures,
			'blocks_installed_identity' => $blocks_local,
			'header_unreadable'         => $unreadable_header,
			'update_uri_missing'        => $missing_uri,
		);

		$failures                  = array();
		$blocks_installed_identity = false;
		$header_unreadable         = false;
		$update_uri_missing        = false;
		$all_reasons               = $failure_reasons;
		$has_any_reason            = static fn ( array $needles ): bool => array() !== array_intersect( $all_reasons, $needles );
		$first_reason              = static function ( array $needles ) use ( $all_reasons ): ?string {
			foreach ( $all_reasons as $candidate ) {
				if ( in_array( $candidate, $needles, true ) ) {
					return $candidate;
				}
			}
			return null;
		};

		// Gate 2: Installed identity and Update URI (local check; independent of remote checks, omitted on install form).
		if ( $include_installed ) {
			$installed_failure = match ( true ) {
				ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED === $eligibility_code || 'subdirectory_not_supported' === $failure_code
					=> __( 'This package uses a repository subdirectory. Published releases require the repository root.', 'ran-booster' ),
				ReleaseTrackingEligibility::MISSING_UPDATE_URI === $eligibility_code || 'github_updater_installed_header_missing' === $failure_code
					=> __( 'Missing from the installed package header.', 'ran-booster' ),
				'github_updater_installed_header_invalid' === $failure_code
					=> __( 'The installed package header is invalid or unreadable.', 'ran-booster' ),
				'github_updater_installed_header_ambiguous' === $failure_code
					=> __( 'The installed package contains more than one possible WordPress package header.', 'ran-booster' ),
				ReleaseTrackingEligibility::MISMATCHED_UPDATE_URI === $eligibility_code || 'github_updater_installed_update_uri_mismatch' === $failure_code
					=> __( 'Does not match the configured repository.', 'ran-booster' ),
				'github_updater_installed_requirement_incompatible' === $failure_code
					=> self::installed_compatibility_failure_message( $is_theme ? 'theme' : 'plugin', $package_identifier ),
				ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER === $eligibility_code
					=> __( 'Matches, but this package already registers its own updater.', 'ran-booster' ),
				ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY === $eligibility_code
					=> __( 'The installed package identity is not eligible for published release tracking.', 'ran-booster' ),
				default => null,
			};
			if ( null !== $installed_failure ) {
				$failures['installed_identity'] = $make( 'is-error', $installed_failure );
			}
		}

		// Gate 1: Repository access (remote chain root; blocks remote gates 3–8).
		$credential_rejection_codes = array(
			'credential_rejected',
			'provider_credential_rejected',
			'provider_access_denied',
			'provider_credential_unavailable',
			'access_denied',
			'unauthorized',
			'forbidden',
			'credential_unavailable',
			'not_found_or_no_access',
		);
		$access_failure_codes       = array(
			'release_list_failed',
			'repository_access_unavailable',
			'operation_failed',
			'preflight_unavailable',
			'unable_to_check',
			'provider_failed',
			'provider_repository_missing',
			'provider_repository_changed',
			'repository_identity_changed',
			'provider_unreachable',
			'operation_in_progress',
		);

		if ( 'release_repository_conflict' === $repository_blocker
			|| in_array( $failure_code, array( 'release_repository_conflict', 'repository_release_owner_exists' ), true ) ) {
			$failures['repository_access'] = $make(
				'is-error',
				__( 'Another managed package already uses this repository.', 'ran-booster' )
			);
		} elseif ( 'repository_source_unavailable' === $repository_blocker || 'repository_source_unavailable' === $failure_code ) {
			$failures['repository_access'] = $make(
				'is-error',
				__( 'Repository storage could not be read for this package.', 'ran-booster' )
			);
		} elseif ( ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER === $eligibility_code ) {
			$failures['repository_access'] = $make(
				'is-error',
				__( 'The Git provider does not support published release tracking.', 'ran-booster' )
			);
			$blocks_installed_identity     = true;
		} elseif ( ReleaseTrackingEligibility::INVALID_REPOSITORY === $eligibility_code ) {
			$failures['repository_access'] = $make(
				'is-error',
				__( 'The configured repository is invalid.', 'ran-booster' )
			);
			$blocks_installed_identity     = true;
		} elseif ( in_array( $failure_code, array( 'provider_unavailable', 'release_runtime_unavailable', 'release_configuration_invalid', 'target_registration_failed' ), true )
			|| $has_any_reason( array( 'provider_unavailable' ) ) ) {
			$message = match ( $failure_code ) {
				'release_runtime_unavailable' => __( 'This server cannot currently run the published-release validator.', 'ran-booster' ),
				'release_configuration_invalid', 'target_registration_failed' => __( 'Saved release tracking settings are invalid. Return to Branch, then switch back to Releases.', 'ran-booster' ),
				default => __( 'The Git provider is unavailable.', 'ran-booster' ),
			};
			$failures['repository_access'] = $make( 'is-error', $message );
		} elseif ( in_array( $failure_code, $credential_rejection_codes, true )
			|| $has_any_reason( $credential_rejection_codes )
			|| in_array( $check_reason, $credential_rejection_codes, true ) ) {
			$failures['repository_access'] = $make(
				'is-error',
				$provider_access_reason ?? __( 'The Git provider rejected access to this repository.', 'ran-booster' ),
				$manage_credentials_url,
				null !== $manage_credentials_url ? __( 'Manage credentials', 'ran-booster' ) : null
			);
		} elseif ( 'refresh_rate_limited' === $check_code
			|| $has_any_reason( array( 'rate_limited', 'rate_limited_secondary' ) )
			|| 'rate_limited' === $check_reason ) {
			$failures['repository_access'] = $make(
				'is-warning',
				$provider_access_reason ?? __( 'The Git provider rate-limited this lookup. Try again later.', 'ran-booster' )
			);
		} elseif ( ( 'refresh_check_failed' === $check_code && 'search_exhausted' !== $check_reason )
			|| in_array( $failure_code, $access_failure_codes, true )
			|| $has_any_reason( $access_failure_codes )
			|| in_array( $check_reason, $access_failure_codes, true ) ) {
			$identity_changed   = 'provider_repository_changed' === $failure_code
				|| 'repository_identity_changed' === $failure_code
				|| $has_any_reason( array( 'repository_identity_changed' ) )
				|| 'repository_identity_changed' === $check_reason;
			$access_unavailable = 'repository_access_unavailable' === $failure_code
				|| 'repository_access_unavailable' === $check_reason
				|| $has_any_reason( array( 'repository_access_unavailable' ) );
			$state              = $identity_changed || $access_unavailable || 'provider_repository_missing' === $failure_code
				? 'is-error'
				: 'is-warning';
			$message            = $provider_access_reason ?? match ( true ) {
				$has_any_reason( array( 'operation_in_progress' ) ) => __( 'Another deployment is still running or needs attention.', 'ran-booster' ),
				'provider_repository_missing' === $failure_code => __( 'The configured repository could not be found on the Git provider.', 'ran-booster' ),
				$access_unavailable => __( 'The Git provider could not access this repository. Check that the repository exists and the saved credential has access.', 'ran-booster' ),
				$identity_changed => __( 'The live repository no longer matches the saved repository identity.', 'ran-booster' ),
				default => __( 'Booster could not finish the repository check. Try again.', 'ran-booster' ),
			};
			$failures['repository_access'] = $make(
				$state,
				$message,
				$access_unavailable ? $manage_credentials_url : null,
				$access_unavailable && null !== $manage_credentials_url ? __( 'Manage credentials', 'ran-booster' ) : null
			);
		} elseif ( false === $last_check && ! $remote_checked ) {
			$failures['repository_access'] = $make(
				'is-warning',
				__( 'The last release check could not be read.', 'ran-booster' )
			);
		}

		if ( isset( $failures['repository_access'] ) ) {
			return $result( $failures, $blocks_installed_identity );
		}

		// Gate 3: Repository has published releases.
		$search_exhausted = 'search_exhausted' === $check_reason || $has_any_reason( array( 'search_exhausted' ) );
		if ( 'no_candidates' === $check_reason
			|| $search_exhausted
			|| $has_any_reason( array( 'no_releases' ) )
			|| ( 'release_unavailable' === $failure_code && array() === $all_reasons ) ) {
			$failures['published_releases'] = $make(
				$search_exhausted ? 'is-warning' : 'is-error',
				$search_exhausted
					? __( 'Booster reached its search limit before finding an eligible release for this track.', 'ran-booster' )
					: __( 'No eligible published releases were found for this track.', 'ran-booster' )
			);

			return $result( $failures );
		}

		// Gate 4 specific ZIP/archive/asset reasons (evaluated before Gate 5–8 so a missing/corrupt ZIP blocks Gates 5–8).
		$specific_zip_reasons = array(
			'package_asset_missing',
			'package_asset_ambiguous',
			'digest_missing',
			'download_digest_mismatch',
			'download_size_mismatch',
			'package_archive_unreadable',
			'package_zip_extension_unavailable',
			'package_archive_size_invalid',
			'package_archive_too_large',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
			'package_archive_entry_duplicate',
			'package_archive_entry_limit',
		);
		$specific_zip_codes   = array(
			'release_archive_unreadable',
			'download_digest_mismatch',
			'download_size_mismatch',
			'package_zip_extension_unavailable',
			'package_archive_size_invalid',
			'package_archive_too_large',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
			'package_archive_entry_duplicate',
			'package_archive_entry_limit',
		);
		$matched_zip_reason   = $first_reason( $specific_zip_reasons );
		if ( null !== $matched_zip_reason || in_array( $failure_code, $specific_zip_codes, true ) ) {
			$zip_reason             = $matched_zip_reason ?? $failure_code;
			$failures['single_zip'] = $make( 'is-error', self::single_zip_failure_message( $zip_reason, $failure_code, $failure_detail ) );

			return $result( $failures );
		}

		// Gate 5: ZIP folder matches this plugin / theme.
		$folder_codes = array( 'release_identity_mismatch', 'package_identity_mismatch', 'package_type_mismatch', 'connect_folder_mismatch' );
		if ( $has_any_reason( $folder_codes ) || in_array( $failure_code, $folder_codes, true ) ) {
			$folder_reason = $first_reason( $folder_codes ) ?? $failure_code;
			if ( 'package_type_mismatch' === $folder_reason ) {
				$message = $is_theme
					? __( 'The release ZIP contains a plugin instead of a theme.', 'ran-booster' )
					: __( 'The release ZIP contains a theme instead of a plugin.', 'ran-booster' );
			} elseif ( '' !== $failure_detail ) {
				$message = $is_theme
					/* translators: %s: theme folder found in the release ZIP. */
					? sprintf( __( 'The ZIP folder (%s) does not match this theme.', 'ran-booster' ), $failure_detail )
					/* translators: %s: plugin folder and main file found in the release ZIP. */
					: sprintf( __( 'The ZIP folder or main file (%s) does not match this plugin.', 'ran-booster' ), $failure_detail );
			} else {
				$message = $is_theme
					? __( 'The ZIP folder does not match this theme.', 'ran-booster' )
					: __( 'The ZIP folder or main file does not match this plugin.', 'ran-booster' );
			}
			$failures['zip_folder'] = $make( 'is-error', $message );

			return $result( $failures );
		}

		// Group 6: Update URI header, Version header matches tag, and Compatible with this site (reported together).
		$uri_codes     = array( 'package_update_uri_missing', 'package_update_uri_invalid' );
		$version_codes = array(
			'release_version_mismatch',
			'release_version_invalid',
			'release_header_missing',
			'release_header_invalid',
			'package_header_missing',
			'package_header_invalid',
			'package_header_ambiguous',
		);
		$compat_codes  = array(
			'package_compatibility_missing',
			'package_compatibility_invalid',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
		);

		$matched_uri = $first_reason( $uri_codes ) ?? ( in_array( $failure_code, $uri_codes, true ) ? $failure_code : null );
		if ( null !== $matched_uri ) {
			$missing                       = 'package_update_uri_missing' === $matched_uri;
			$failures['update_uri_header'] = $make(
				'is-error',
				$missing
					? __( 'The published ZIP is missing the required Update URI header.', 'ran-booster' )
					: __( 'The published ZIP Update URI header does not match its configured repository.', 'ran-booster' )
			);
			$update_uri_missing            = $missing;
		}

		$matched_version = $first_reason( $version_codes ) ?? ( in_array( $failure_code, $version_codes, true ) ? $failure_code : null );
		if ( null !== $matched_version ) {
			$message = match ( $matched_version ) {
				'release_header_missing', 'package_header_missing' => __( 'The published package is missing its WordPress Version header.', 'ran-booster' ),
				'release_header_invalid', 'package_header_invalid' => __( 'The published package has an invalid WordPress Version header.', 'ran-booster' ),
				'package_header_ambiguous' => __( 'The published ZIP contains more than one possible WordPress package header.', 'ran-booster' ),
				'release_version_invalid' => __( 'The published release tag does not contain a valid package version.', 'ran-booster' ),
				default => __( 'The packaged Version header does not match the release tag.', 'ran-booster' ),
			};
			$failures['version_header'] = $make( 'is-error', $message );
			if ( in_array( $matched_version, array( 'release_header_missing', 'package_header_missing', 'release_header_invalid', 'package_header_invalid', 'package_header_ambiguous' ), true ) ) {
				$header_unreadable = true;
			}
		}

		$php_unmet = $has_any_reason( array( 'archive_php_requirement_incompatible' ) ) || 'archive_php_requirement_incompatible' === $failure_code;
		$wp_unmet  = $has_any_reason( array( 'archive_wordpress_requirement_incompatible' ) ) || 'archive_wordpress_requirement_incompatible' === $failure_code;
		if ( $php_unmet || $wp_unmet || $has_any_reason( $compat_codes ) || in_array( $failure_code, $compat_codes, true ) ) {
			$decoded = ManagedReleaseSourceBridge::decode_compatibility_requirements( $failure_detail );
			$req_php = is_string( $requires_php ) && '' !== $requires_php ? $requires_php : $decoded['requires_php'];
			$req_wp  = is_string( $requires_wordpress ) && '' !== $requires_wordpress ? $requires_wordpress : $decoded['requires_wordpress'];
			$message = self::format_release_compatibility_message( $php_unmet, $wp_unmet, $req_php, $req_wp )
				?? match ( true ) {
					$php_unmet && $wp_unmet => __( 'The release ZIP requires a different WordPress and PHP version.', 'ran-booster' ),
					$php_unmet              => __( 'The release ZIP requires a different PHP version.', 'ran-booster' ),
					$wp_unmet               => __( 'The release ZIP requires a different WordPress version.', 'ran-booster' ),
					default                 => __( 'The published release is not compatible with this site.', 'ran-booster' ),
				};
			$failures['site_compatibility'] = $make( 'is-error', $message );
		}

		// When explicit Group 6 failures occurred, only mark siblings pending if header was unreadable or Update URI was missing without sibling failures.
		if ( isset( $failures['update_uri_header'] ) || isset( $failures['version_header'] ) || isset( $failures['site_compatibility'] ) ) {
			if ( isset( $failures['version_header'] ) || isset( $failures['site_compatibility'] ) ) {
				$update_uri_missing = false;
			}
			if ( isset( $failures['update_uri_header'] ) || isset( $failures['site_compatibility'] ) ) {
				$header_unreadable = false;
			}

			return $result( $failures, false, $header_unreadable, $update_uri_missing );
		}

		// Gate 4 generic wrapper fallbacks (when no specific Gate 5–8 reason was present).
		$generic_zip_reasons = array( 'invalid_release', 'release_incompatible', 'release_invalid' );
		$generic_zip_codes   = array( 'invalid_release_assets', 'release_unavailable' );
		if ( $has_any_reason( $generic_zip_reasons ) || in_array( $failure_code, $generic_zip_codes, true ) ) {
			$failures['single_zip'] = $make(
				'is-error',
				self::single_zip_failure_message( $first_reason( $generic_zip_reasons ) ?? $failure_code, $failure_code, $failure_detail )
			);

			return $result( $failures );
		}

		// Stored rejected check without a more specific gate code fails at ZIP/metadata validation (Gate 4).
		if ( 'rejected' === $check_status || 'refresh_rejected' === $check_code ) {
			$failures['single_zip'] = $make(
				'is-error',
				__( 'The newest release did not pass Booster\'s ZIP and metadata checks.', 'ran-booster' )
			);

			return $result( $failures );
		}

		// Fail closed on any remaining unrecognised non-local failure code or reason so Ready never sits above a warning or failure notice.
		if ( ( '' !== $failure_code && ! in_array( $failure_code, self::LOCAL_ONLY_RELEASE_FAILURES, true ) ) || array() !== $all_reasons ) {
			$state   = 'target_is_working_copy' === $failure_code ? 'is-error' : 'is-warning';
			$message = match ( $failure_code ) {
				'github_updater_status_unavailable' => __( 'Published release status is temporarily unavailable. Try again.', 'ran-booster' ),
				'target_is_working_copy'            => __( 'This installed package is a version-control working copy, so Booster will not overwrite it.', 'ran-booster' ),
				'outcome_uncertain'                 => __( 'Booster could not confirm the previous release operation. Review the installed package before trying again.', 'ran-booster' ),
				'remote_release_changed', 'release_changed' => __( 'The published release changed during validation. Use Check now and try again.', 'ran-booster' ),
				default                             => __( 'Published release readiness could not be confirmed. Use Check now and try again.', 'ran-booster' ),
			};
			$failures['repository_access'] = $make( $state, $message );
		}

		return $result( $failures );
	}

	/** @internal Format a concise release-ZIP or installed-package compatibility sentence showing required vs site PHP/WP versions. */
	public static function format_release_compatibility_message( bool $php_unmet, bool $wp_unmet, mixed $requires_php = null, mixed $requires_wordpress = null, bool $installed = false ): ?string {
		if ( ! $php_unmet && ! $wp_unmet ) {
			$php_unmet = '' !== ManagedReleaseSourceBridge::valid_compatibility_version( $requires_php );
			$wp_unmet  = '' !== ManagedReleaseSourceBridge::valid_compatibility_version( $requires_wordpress );
		}
		$req_php = $php_unmet ? ManagedReleaseSourceBridge::valid_compatibility_version( $requires_php ) : '';
		$req_wp  = $wp_unmet ? ManagedReleaseSourceBridge::valid_compatibility_version( $requires_wordpress ) : '';
		if ( '' === $req_php && '' === $req_wp ) {
			return null;
		}
		$site_php  = self::site_php_version();
		$site_wp   = self::site_wordpress_version();
		$sentences = array();
		if ( $wp_unmet ) {
			if ( $installed ) {
				$sentences[] = match ( true ) {
					/* translators: 1: required WordPress version, 2: current site WordPress version. */
					'' !== $req_wp && '' !== $site_wp => sprintf( __( 'The installed package requires WordPress %1$s (this site runs WordPress %2$s).', 'ran-booster' ), $req_wp, $site_wp ),
					/* translators: %s: required WordPress version. */
					'' !== $req_wp => sprintf( __( 'The installed package requires WordPress %s.', 'ran-booster' ), $req_wp ),
					default => __( 'The installed package requires a different WordPress version.', 'ran-booster' ),
				};
			} else {
				$sentences[] = match ( true ) {
					/* translators: 1: required WordPress version, 2: current site WordPress version. */
					'' !== $req_wp && '' !== $site_wp => sprintf( __( 'The release ZIP requires WordPress %1$s (this site runs WordPress %2$s).', 'ran-booster' ), $req_wp, $site_wp ),
					/* translators: %s: required WordPress version. */
					'' !== $req_wp => sprintf( __( 'The release ZIP requires WordPress %s.', 'ran-booster' ), $req_wp ),
					default => __( 'The release ZIP requires a different WordPress version.', 'ran-booster' ),
				};
			}
		}
		if ( $php_unmet ) {
			if ( $installed ) {
				/* translators: 1: required PHP version, 2: current site PHP version. */
				$sentences[] = '' !== $req_php ? sprintf( __( 'The installed package requires PHP %1$s (this site runs PHP %2$s).', 'ran-booster' ), $req_php, $site_php ) : __( 'The installed package requires a different PHP version.', 'ran-booster' );
			} else {
				/* translators: 1: required PHP version, 2: current site PHP version. */
				$sentences[] = '' !== $req_php ? sprintf( __( 'The release ZIP requires PHP %1$s (this site runs PHP %2$s).', 'ran-booster' ), $req_php, $site_php ) : __( 'The release ZIP requires a different PHP version.', 'ran-booster' );
			}
		}

		return implode( ' ', $sentences );
	}

	/** Read installed package compatibility headers safely and format unmet PHP/WordPress requirements against this site. */
	private static function installed_compatibility_failure_message( string $package_type, string $identifier ): string {
		$fallback = __( 'This site does not meet the PHP or WordPress version required by the installed package header.', 'ran-booster' );
		if ( '' === $identifier || ! function_exists( 'get_file_data' ) || str_contains( $identifier, '..' ) || str_contains( $identifier, '\\' ) || str_starts_with( $identifier, '/' ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $identifier ) ) {
			return $fallback;
		}
		$root = match ( $package_type ) {
			'plugin' => defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
			'theme'  => function_exists( 'get_theme_root' ) ? get_theme_root( $identifier ) : '',
			default  => '',
		};
		if ( '' === $root ) {
			return $fallback;
		}
		$path = 'plugin' === $package_type
			? $root . '/' . $identifier
			: $root . '/' . $identifier . '/style.css';
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return $fallback;
		}
		$real_root = realpath( $root );
		$real_path = realpath( $path );
		if ( false === $real_root || false === $real_path || ! str_starts_with( $real_path, rtrim( $real_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
			return $fallback;
		}
		$headers   = get_file_data(
			$real_path,
			array(
				'requires_php'       => 'Requires PHP',
				'requires_wordpress' => 'Requires at least',
			)
		);
		$req_php   = ManagedReleaseSourceBridge::valid_compatibility_version( $headers['requires_php'] ?? null );
		$req_wp    = ManagedReleaseSourceBridge::valid_compatibility_version( $headers['requires_wordpress'] ?? null );
		$site_php  = self::site_php_version();
		$site_wp   = self::site_wordpress_version();
		$php_unmet = '' !== $req_php && version_compare( $site_php, $req_php, '<' );
		$wp_unmet  = '' !== $req_wp && '' !== $site_wp && version_compare( explode( '-', $site_wp, 2 )[0], $req_wp, '<' );
		if ( ! $php_unmet && ! $wp_unmet ) {
			return $fallback;
		}

		return self::format_release_compatibility_message( $php_unmet, $wp_unmet, $req_php, $req_wp, true ) ?? $fallback;
	}

	private static function site_php_version(): string {
		return 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $match )
			? $match[1]
			: PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
	}

	private static function site_wordpress_version(): string {
		return ManagedReleaseSourceBridge::valid_compatibility_version( $GLOBALS['wp_version'] ?? ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : null ) );
	}

	private static function single_zip_failure_message( string $reason, string $failure_code, string $failure_detail ): string {
		return match ( true ) {
			'package_asset_missing' === $reason && '' !== $failure_detail => sprintf(
				/* translators: %s: release tag, for example v1.2.0. */
				__( 'Release %s has no .zip package asset.', 'ran-booster' ),
				$failure_detail
			),
			'package_asset_missing' === $reason => __( 'The latest release has no .zip package asset.', 'ran-booster' ),
			'package_asset_ambiguous' === $reason && '' !== $failure_detail => sprintf(
				/* translators: %s: release tag, for example v1.2.0. */
				__( 'Release %s has more than one .zip package asset.', 'ran-booster' ),
				$failure_detail
			),
			'package_asset_ambiguous' === $reason => __( 'The latest release has more than one .zip package asset.', 'ran-booster' ),
			'digest_missing' === $reason => __( 'The release ZIP has no published digest.', 'ran-booster' ),
			'download_digest_mismatch' === $reason || 'download_digest_mismatch' === $failure_code => __( 'The downloaded ZIP does not match the published digest.', 'ran-booster' ),
			'download_size_mismatch' === $reason || 'download_size_mismatch' === $failure_code => __( 'The downloaded ZIP does not match the published size.', 'ran-booster' ),
			'release_archive_unreadable' === $failure_code || 'package_archive_unreadable' === $reason => __( 'The published release archive could not be inspected.', 'ran-booster' ),
			default => __( 'The latest release does not have one valid package ZIP asset.', 'ran-booster' ),
		};
	}
}
