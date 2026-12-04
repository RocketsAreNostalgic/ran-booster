<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var string $branch_value
 * @var string $deployment_policy
 * @var string|null $stored_deployment_policy
 * @var string $identifier_value
 * @var array<string, mixed>|null $package_branch_readiness
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var string $provider_code
 * @var bool $provider_webhook_available
 * @var string|null $saved_branch_check_credential_label
 * @var string|null $saved_update_credential_label
 * @var bool|null $saved_branch_check_uses_credential
 * @var bool|null $saved_update_uses_credential
 * @var bool|null $repository_branch_check_replayed
 * @var string|null $repository_branch_check_replayed_at
 */

defined( 'WPINC' ) || die;

$is_package_edit                 = true === ( $is_package_edit ?? false );
$provider_base_url               = \RAN\Admin\WebhookManagement\WebhookManagementAdminUrl::for_path( 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code ) );
$repository_readiness            = is_array( $package_branch_readiness['repository'] ?? null )
	? $package_branch_readiness['repository']
	: null;
$repository_reasons              = is_array( $repository_readiness['reason_codes'] ?? null )
	? $repository_readiness['reason_codes']
	: array();
$readiness_repository_id         = \RAN\Admin\AdminRoutes::repository_id( $repository_readiness['repository_id'] ?? null );
$persisted_repository_id         = \RAN\Admin\AdminRoutes::repository_id( $provider_repository_id ?? null );
$identity_conflict               = in_array( 'repository_identity_conflict', $repository_reasons, true );
$repository_id                   = '' !== $readiness_repository_id
	? $readiness_repository_id
	: ( ! $identity_conflict ? $persisted_repository_id : '' );
$provider_settings_url           = add_query_arg(
	array_filter(
		array(
			'panel'           => 'repositories',
			'repository'      => rawurlencode( $repository_id ),
			'repository_view' => 'branch',
		),
		static fn ( string $value ): bool => '' !== $value
	),
	$provider_base_url
);
$site_readiness                  = is_array( $package_branch_readiness['site'] ?? null )
	? $package_branch_readiness['site']
	: null;
$site_reasons                    = is_array( $site_readiness['reason_codes'] ?? null )
	? $site_readiness['reason_codes']
	: array();
$receiver_ready                  = 'ready' === ( $site_readiness['status'] ?? null );
$repository_branch_check_outcome = isset( $repository_branch_check_outcome ) && is_string( $repository_branch_check_outcome )
	? $repository_branch_check_outcome
	: null;
$saved_identity_ready            = ! $identity_conflict
	&& '' !== $persisted_repository_id
	&& '' !== trim( (string) ( $repository_value ?? '' ) );
$identity_ready                  = $saved_identity_ready || ( null !== $repository_readiness
	&& array() === array_intersect(
		array( 'repository_identity_unavailable', 'repository_identity_conflict' ),
		$repository_reasons
	) );
// An unregistered provider has no admin tab to link to.
$repository_detail_available = '' !== $repository_id && $identity_ready && empty( $provider_unavailable );
$secret_coverage             = (string) ( $repository_readiness['local_secret_coverage'] ?? 'unknown' );
$secret_ready                = in_array( $secret_coverage, array( 'repository', 'shared' ), true );
$published_release_source    = true === ( $release_managed ?? false )
	|| 'release_asset' === ( $package_current_source ?? null )
	|| 'release_asset' === ( $package_source_view ?? null );
$retained_readiness          = true === ( $package_branch_readiness['retained'] ?? false );
// Labels are escaped HTML; only the signing-secret label carries a link, to the repository's webhook setup.
$secret_url   = true === ( $provider_webhook_available ?? false ) ? $provider_settings_url : null;
$secret_label = match ( $secret_coverage ) {
	'repository' => esc_html__( 'A repository-specific signing secret is saved.', 'ran-booster' ),
	'shared' => esc_html__( 'A shared owner signing secret covers this repository.', 'ran-booster' ),
	/* translators: 1: opening link tag to the repository's webhook setup; 2: closing link tag. */
	'none' => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'No matching local %1$ssigning secret%2$s is saved.', 'ran-booster' ), $secret_url, true ),
	/* translators: 1: opening link tag to the repository's webhook setup; 2: closing link tag. */
	default => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Local %1$ssigning-secret%2$s status is unavailable.', 'ran-booster' ), $secret_url, true ),
};
// The webhook screens' primary site reason; an unknown cause has no destination yet.
$receiver_reason = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::primary_site_reason( $site_reasons );
$receiver_label  = match ( true ) {
	$receiver_ready           => esc_html__( 'The site exposes a structurally valid HTTPS webhook endpoint.', 'ran-booster' ),
	null !== $receiver_reason => (string) \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::site_reason_message( $receiver_reason, true ),
	default                   => esc_html__( 'Webhook setup is unavailable until Booster can confirm this managed repository.', 'ran-booster' ),
};
$needs_attention                  = ! $published_release_source
	&& \RAN\Deployment\DeploymentPolicy::AUTOMATIC->value === $deployment_policy
	&& ( ! $receiver_ready || ! $identity_ready || ! $secret_ready );
$repository_branch_check_evidence = is_array( $repository_branch_check_evidence ?? null )
	? $repository_branch_check_evidence
	: null;
$stored_branch_check_outcome      = is_string( $repository_branch_check_evidence['outcome'] ?? null )
	&& in_array( $repository_branch_check_evidence['outcome'], \RAN\Admin\RepositoryBranchCheckEvidenceStore::OUTCOMES, true )
	? $repository_branch_check_evidence['outcome']
	: null;
$stored_branch_check_at           = null !== $stored_branch_check_outcome
	&& is_string( $repository_branch_check_evidence['checked_at'] ?? null )
	&& '' !== $repository_branch_check_evidence['checked_at']
	? $repository_branch_check_evidence['checked_at']
	: null;
// A stored "provider unavailable" result is stale once the provider is registered again.
if ( 'provider_unavailable' === $stored_branch_check_outcome && empty( $provider_unavailable ) ) {
	$stored_branch_check_outcome = null;
	$stored_branch_check_at      = null;
}
$update_attempt_evidence = is_array( $repository_branch_check_evidence['update_attempt'] ?? null )
	? $repository_branch_check_evidence['update_attempt']
	: null;
$update_attempt_outcome  = is_string( $update_attempt_evidence['outcome'] ?? null )
	&& in_array( $update_attempt_evidence['outcome'], \RAN\Admin\RepositoryBranchCheckEvidenceStore::OUTCOMES, true )
	? $update_attempt_evidence['outcome']
	: null;
$update_attempt_at       = null !== $update_attempt_outcome
	&& is_string( $update_attempt_evidence['at'] ?? null )
	&& '' !== $update_attempt_evidence['at']
	? $update_attempt_evidence['at']
	: null;
if ( null === $update_attempt_at ) {
	$update_attempt_outcome = null;
}
// The branch line reports a freshly executed check, else the newer of the last branch check (or un-superseded cached replay) and last matching update attempt; a check that left the subfolder for later passed the branch.
$branch_check_replayed    = true === ( $repository_branch_check_replayed ?? false );
$branch_check_replayed_at = $branch_check_replayed
	&& is_string( $repository_branch_check_replayed_at ?? null )
	&& null !== \RAN\Admin\RepositoryBranchCheckEvidenceStore::utc_timestamp( $repository_branch_check_replayed_at )
	? $repository_branch_check_replayed_at
	: null;
$branch_check_replayed_ts = \RAN\Admin\RepositoryBranchCheckEvidenceStore::utc_timestamp( $branch_check_replayed_at );
$branch_check_now         = null !== $repository_branch_check_outcome && ! $branch_check_replayed;
$stored_branch_check_ts   = \RAN\Admin\RepositoryBranchCheckEvidenceStore::utc_timestamp( $stored_branch_check_at );
$update_attempt_ts        = \RAN\Admin\RepositoryBranchCheckEvidenceStore::utc_timestamp(
	is_string( $update_attempt_evidence['earliest_at'] ?? null ) ? $update_attempt_evidence['earliest_at'] : $update_attempt_at
);
$replayed_normalized      = 'subdirectory_deferred' === $repository_branch_check_outcome ? 'verified' : $repository_branch_check_outcome;
$stored_supersedes_replay = $branch_check_replayed
	&& null !== $stored_branch_check_outcome
	&& (
		( null !== $branch_check_replayed_ts && null !== $stored_branch_check_ts
			&& ( $stored_branch_check_ts > $branch_check_replayed_ts
				|| ( $stored_branch_check_ts === $branch_check_replayed_ts && $stored_branch_check_outcome !== $replayed_normalized ) ) )
		|| ( null === $branch_check_replayed_ts && $stored_branch_check_outcome !== $replayed_normalized )
	);
$update_supersedes_replay = $branch_check_replayed
	&& null !== $update_attempt_outcome
	&& null !== $update_attempt_ts
	&& (
		( null !== $branch_check_replayed_ts && $update_attempt_ts > $branch_check_replayed_ts )
		|| ( null === $branch_check_replayed_ts && ( null === $stored_branch_check_ts || $update_attempt_ts > $stored_branch_check_ts ) )
	);
$replay_superseded        = $stored_supersedes_replay || $update_supersedes_replay;
$use_replayed_check_row   = $branch_check_replayed
	&& ! $replay_superseded
	&& null !== $repository_branch_check_outcome
	&& (
		( null !== $branch_check_replayed_ts && ( null === $stored_branch_check_ts || $branch_check_replayed_ts > $stored_branch_check_ts ) )
		|| ( null === $branch_check_replayed_ts && null === $stored_branch_check_outcome )
	);
$effective_check_outcome  = $use_replayed_check_row ? $repository_branch_check_outcome : $stored_branch_check_outcome;
$effective_check_at       = $use_replayed_check_row ? $branch_check_replayed_at : $stored_branch_check_at;
$effective_check_ts       = $use_replayed_check_row ? $branch_check_replayed_ts : $stored_branch_check_ts;
$update_evidence_wins     = ! $branch_check_now
	&& null !== $update_attempt_outcome
	&& null !== $update_attempt_ts
	&& ( null === $effective_check_outcome || null === $effective_check_ts || $update_attempt_ts > $effective_check_ts );
$branch_check_result      = match ( true ) {
	$branch_check_now     => $repository_branch_check_outcome,
	$update_evidence_wins => $update_attempt_outcome,
	default               => $effective_check_outcome,
};
$branch_check_result             = 'subdirectory_deferred' === $branch_check_result ? 'verified' : $branch_check_result;
$repository_branch_verified      = in_array( $branch_check_result, array( 'verified', 'subdirectory_unavailable', 'subdirectory_unverified' ), true );
$branch_check_credential_label   = isset( $saved_branch_check_credential_label ) && is_string( $saved_branch_check_credential_label ) && '' !== trim( $saved_branch_check_credential_label )
	? trim( $saved_branch_check_credential_label )
	: null;
$update_credential_label         = isset( $saved_update_credential_label ) && is_string( $saved_update_credential_label ) && '' !== trim( $saved_update_credential_label )
	? trim( $saved_update_credential_label )
	: null;
$branch_check_uses_credential    = isset( $saved_branch_check_uses_credential ) ? true === $saved_branch_check_uses_credential : true;
$update_uses_credential          = isset( $saved_update_uses_credential ) ? true === $saved_update_uses_credential : true;
$row_credential_label            = $update_evidence_wins ? $update_credential_label : $branch_check_credential_label;
$row_uses_credential             = $update_evidence_wins ? $update_uses_credential : $branch_check_uses_credential;
$saved_subdirectory_value        = isset( $saved_subdirectory_value ) && is_string( $saved_subdirectory_value )
	? trim( $saved_subdirectory_value )
	: '';
$notice_branch_check_outcome     = ( $update_evidence_wins || $replay_superseded ) ? null : $repository_branch_check_outcome;
$branch_check_sentences          = \RAN\Admin\PackageAdminController::repository_branch_check_sentences( $notice_branch_check_outcome, $branch_check_credential_label, $branch_check_uses_credential );
$repository_branch_check_message = null !== $branch_check_sentences ? implode( ' ', $branch_check_sentences ) : null;

$repository_branch_check_intent = null !== $repository_branch_check_message ? 'warning' : 'error';
$repository_state_class         = match ( true ) {
	! $identity_ready                                  => 'is-warning',
	$repository_branch_verified                        => 'is-ok',
	null !== $branch_check_result                      => 'is-warning',
	default                                            => 'is-pending',
};
$saved_branch_value = isset( $saved_branch_value ) && is_string( $saved_branch_value ) ? $saved_branch_value : $branch_value;
// What Booster knows about the branch; passing rows never name a credential.
$branch_check_known = match ( true ) {
	$repository_branch_verified && $branch_check_now     => __( 'Booster can reach it.', 'ran-booster' ),
	$repository_branch_verified && $update_evidence_wins => __( 'Booster reached it during the last update.', 'ran-booster' ),
	$repository_branch_verified                          => __( 'Booster reached it at the last check.', 'ran-booster' ),
	'branch_unavailable' === $branch_check_result        => __( 'Booster couldn\'t find it on the provider.', 'ran-booster' ),
	'branch_redirected' === $branch_check_result         => __( 'Booster was redirected when it looked for it.', 'ran-booster' ),
	'unable_to_check' === $branch_check_result           => __( 'Booster couldn\'t reach it.', 'ran-booster' ),
	'provider_unavailable' === $branch_check_result      => __( 'The Git provider is unavailable, so Booster couldn\'t check.', 'ran-booster' ),
	null !== $branch_check_result                        => implode(
		' ',
		\RAN\Admin\PackageAdminController::repository_branch_check_sentences( $branch_check_result, $row_credential_label, $row_uses_credential )
			?? array( __( 'Booster couldn\'t reach it.', 'ran-booster' ) )
	),
	default                                              => __( 'Booster hasn\'t checked it yet.', 'ran-booster' ),
};
$evidence_date_line = match ( true ) {
	$update_evidence_wins && $repository_branch_verified && null !== $update_attempt_at => sprintf(
		/* translators: %s: UTC timestamp of the last matching package update. */
		__( 'Last update: %s.', 'ran-booster' ),
		$update_attempt_at
	),
	$update_evidence_wins && null !== $update_attempt_at => sprintf(
		/* translators: %s: UTC timestamp of the last failed package update attempt. */
		__( 'Last update attempt: %s.', 'ran-booster' ),
		$update_attempt_at
	),
	$branch_check_now && null !== $stored_branch_check_ts && null !== $stored_branch_check_at && $branch_check_result === $stored_branch_check_outcome => sprintf(
		/* translators: %s: UTC timestamp of the last repository branch check. */
		__( 'Last checked: %s.', 'ran-booster' ),
		$stored_branch_check_at
	),
	! $branch_check_now && null !== $effective_check_ts && null !== $effective_check_at => sprintf(
		/* translators: %s: UTC timestamp of the last repository branch check. */
		__( 'Last checked: %s.', 'ran-booster' ),
		$effective_check_at
	),
	default => null,
};
// Escaped links to the packages that disagree about this repository's identity.
$identity_conflict_links   = array_map(
	static fn ( array $other ): string => '<a href="' . esc_url( (string) $other['settings_url'] ) . '">' . esc_html( (string) $other['display_name'] ) . '</a>',
	array_values( array_filter( is_array( $package_branch_readiness['identity_conflicts'] ?? null ) ? $package_branch_readiness['identity_conflicts'] : array(), 'is_array' ) )
);
$repository_confirm_result = is_array( $repository_confirm_result ?? null ) ? $repository_confirm_result : null;
$repository_confirm_intent = match ( $repository_confirm_result['outcome'] ?? null ) {
	'current' => 'success',
	'renamed' => 'info',
	'different' => 'warning',
	default => 'error',
};
// Escaped HTML; the comparison names both IDs, and only the provider's answer can show a new repository name.
$repository_confirm_message = match ( $repository_confirm_result['outcome'] ?? null ) {
	null => null,
	'current' => esc_html__( 'The Git provider confirms this package\'s repository ID is current.', 'ran-booster' ),
	'renamed' => sprintf(
		// A Disabled save keeps the stored name without asking the provider, so only a Manual or Automatic save records the new one.
		\RAN\Deployment\DeploymentPolicy::DISABLED->value === ( $stored_deployment_policy ?? $deployment_policy ?? null )
			/* translators: %s: the repository's current name on the Git provider. */
			? esc_html__( 'The Git provider confirms this package\'s repository ID. The repository is now named %s. To record the new name, set Updates to Manual or Automatic and save the package settings.', 'ran-booster' )
			/* translators: %s: the repository's current name on the Git provider. */
			: esc_html__( 'The Git provider confirms this package\'s repository ID. The repository is now named %s; save the package settings to record the new name.', 'ran-booster' ),
		'<code>' . esc_html( (string) ( $repository_confirm_result['repository'] ?? '' ) ) . '</code>'
	),
	'different' => sprintf(
		/* translators: 1: repository name, 2: repository ID the provider reports, 3: repository ID this package records. */
		esc_html__( 'The Git provider has a different repository at %1$s (ID %2$s) than the one this package records (ID %3$s). A repository created again under an old name may belong to someone else. To use it, stop managing this package and adopt it again.', 'ran-booster' ),
		'<code>' . esc_html( (string) ( $repository_confirm_result['repository'] ?? '' ) ) . '</code>',
		'<code>' . esc_html( (string) ( $repository_confirm_result['repository_id'] ?? '' ) ) . '</code>',
		'<code>' . esc_html( $persisted_repository_id ) . '</code>'
	),
	default => esc_html__( 'Booster couldn\'t look the repository up on the Git provider. Try again later.', 'ran-booster' ),
};
$saved_repository_message = $identity_ready
	? sprintf(
		/* translators: 1: branch name, 2: what Booster knows about it. */
		__( 'This package tracks the branch <code>%1$s</code>. %2$s', 'ran-booster' ),
		esc_html( $saved_branch_value ),
		esc_html( $branch_check_known )
	)
	: ( '' === $persisted_repository_id
		? esc_html__( 'No repository ID is saved for this package. To record one, stop managing it and adopt it again.', 'ran-booster' )
		: ( array() === $identity_conflict_links
			? esc_html__( 'Other packages record a different name or ID for this repository. Use Confirm repository.', 'ran-booster' )
			: sprintf(
				/* translators: %s: comma-separated links to the other packages. */
				_n( '%s records a different name or ID for this repository. Use Confirm repository.', '%s record a different name or ID for this repository. Use Confirm repository.', count( $identity_conflict_links ), 'ran-booster' ),
				implode( ', ', $identity_conflict_links )
			) ) );
// The subfolder row uses this request's un-superseded check, else a stored "not found" or "could not be checked"; a stored pass may have left the subfolder for later, so it says nothing.
$subdirectory_check_outcome = ( $replay_superseded ? null : $repository_branch_check_outcome )
	?? ( in_array( $stored_branch_check_outcome, array( 'subdirectory_unavailable', 'subdirectory_unverified' ), true ) ? $stored_branch_check_outcome : null );
$saved_subdirectory_message = '' === $saved_subdirectory_value
	? __( 'Repository root (no subdirectory).', 'ran-booster' )
	: match ( $subdirectory_check_outcome ) {
		'verified' => sprintf(
			/* translators: %s: configured repository subdirectory. */
			__( 'The subdirectory <code>%s</code> is accessible at this branch.', 'ran-booster' ),
			esc_html( $saved_subdirectory_value )
		),
		'subdirectory_unavailable' => sprintf(
			/* translators: %s: configured repository subdirectory. */
			__( 'The subdirectory <code>%s</code> was not found at this branch.', 'ran-booster' ),
			esc_html( $saved_subdirectory_value )
		),
		'subdirectory_unverified' => sprintf(
			/* translators: %s: configured repository subdirectory. */
			__( 'The subdirectory <code>%s</code> could not be checked.', 'ran-booster' ),
			esc_html( $saved_subdirectory_value )
		),
		default => sprintf(
			/* translators: %s: configured repository subdirectory. */
			__( 'The subdirectory <code>%s</code> will be checked when Booster prepares the deployment archive.', 'ran-booster' ),
			esc_html( $saved_subdirectory_value )
		),
	};
$subdirectory_state_class = '' === $saved_subdirectory_value
	? 'is-ok'
	: match ( $subdirectory_check_outcome ) {
		'verified' => 'is-ok',
		'subdirectory_unavailable', 'subdirectory_unverified' => 'is-warning',
		default => 'is-pending',
	};
$verified_push_available = true === ( $package_branch_readiness['verified_push_available'] ?? false );
$verified_push_at        = $verified_push_available && is_string( $package_branch_readiness['verified_push_at'] ?? null )
	? trim( $package_branch_readiness['verified_push_at'] )
	: null;
$has_verified_push       = $verified_push_available && null !== $verified_push_at && '' !== $verified_push_at;
$branch_policy           = is_string( $stored_deployment_policy ?? null )
	? $stored_deployment_policy
	: ( is_string( $deployment_policy ?? null ) ? $deployment_policy : '' );
$branch_awaiting_push    = \RAN\Admin\PackagePagePresenter::awaiting_first_push(
	$published_release_source ? \RAN\PackageSource::RELEASE_ASSET->value : \RAN\PackageSource::BRANCH->value,
	$branch_policy,
	$receiver_ready && true === ( $provider_webhook_available ?? false ),
	$verified_push_available,
	$verified_push_at
);
$push_setup_url          = $repository_detail_available && current_user_can( 'manage_options' ) ? $provider_settings_url : null;
$automatic_updates_ready = $receiver_ready && $identity_ready && $secret_ready;
$webhook_state_class     = match ( true ) {
	$published_release_source => 'is-pending',
	! $automatic_updates_ready => 'is-warning',
	$branch_awaiting_push     => 'is-neutral',
	default                   => 'is-ok',
};
// Escaped HTML; the attention and no-push states link to the repository's webhook setup, which the Manage webhooks button also opens.
$webhook_message = match ( true ) {
	$published_release_source => esc_html__( 'Pushes are ignored while Releases is active.', 'ran-booster' ),
	! $automatic_updates_ready => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
		/* translators: 1: opening link tag to the repository's webhook setup; 2: closing link tag. */
		__( 'Local %1$swebhook requirements%2$s need attention.', 'ran-booster' ),
		$repository_detail_available ? $provider_settings_url : null,
		true
	),
	$branch_awaiting_push     => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
		/* translators: 1: opening link tag to the repository's Push-to-Deploy section; 2: closing link tag. */
		__( 'Local webhook requirements are ready. %1$sNo push received yet%2$s.', 'ran-booster' ),
		$push_setup_url,
		true
	),
	$has_verified_push        => sprintf(
		/* translators: %s: UTC time of the most recent verified signed push delivery. */
		esc_html__( 'Signed delivery received; last push recorded on %s UTC.', 'ran-booster' ),
		esc_html( (string) $verified_push_at )
	),
	default                   => esc_html__( 'Local webhook requirements are ready.', 'ran-booster' ),
};
$webhook_action_label = __( 'Manage webhooks', 'ran-booster' );

?>
<section id="ran-booster-branch-readiness" class="ran-booster-package-source-readiness" aria-labelledby="ran-booster-branch-readiness-heading">
	<div>
		<div class="ran-booster-readiness-panel">
			<div class="ran-booster-readiness-panel__top">
				<div>
					<h4 id="ran-booster-branch-readiness-heading"><?php esc_html_e( 'Branch readiness', 'ran-booster' ); ?></h4>
				</div>
				<?php if ( $needs_attention ) { ?>
					<?php $needs_attention_label = __( 'Needs attention', 'ran-booster' ); ?>
					<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $needs_attention_label, 'high' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
				<?php } ?>
			</div>
			<ul class="ran-booster-readiness-list">
				<li class="ran-booster-readiness-item <?php echo esc_attr( $repository_state_class ); ?>">
					<span class="ran-booster-readiness-icon" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'Saved repository', 'ran-booster' ); ?></strong>
					<span>
						<?php echo wp_kses_post( $saved_repository_message ); ?>
						<?php if ( null !== $evidence_date_line ) { ?>
							<br/><span><?php echo esc_html( $evidence_date_line ); ?></span>
						<?php } ?>
					</span>
				</li>
				<li class="ran-booster-readiness-item <?php echo esc_attr( $subdirectory_state_class ); ?>">
					<span class="ran-booster-readiness-icon" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'Repository subdirectory', 'ran-booster' ); ?></strong>
					<span><?php echo wp_kses_post( $saved_subdirectory_message ); ?></span>
				</li>
				<?php if ( $retained_readiness ) { ?>
				<li class="ran-booster-readiness-item <?php echo $secret_ready ? 'is-ok' : 'is-warning'; ?>">
					<span class="ran-booster-readiness-icon" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'Signing secret', 'ran-booster' ); ?></strong>
					<span>
						<?php echo wp_kses_post( $secret_label ); ?>
					</span>
				</li>
				<li class="ran-booster-readiness-item <?php echo $receiver_ready ? 'is-ok' : 'is-warning'; ?>">
					<span class="ran-booster-readiness-icon" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'Local receiver', 'ran-booster' ); ?></strong>
					<span>
						<?php echo wp_kses_post( $receiver_label ); ?>
					</span>
				</li>
				<?php } ?>
				<li class="ran-booster-readiness-item <?php echo esc_attr( $webhook_state_class ); ?>">
					<span class="ran-booster-readiness-icon" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'Webhook health', 'ran-booster' ); ?></strong>
					<span>
						<?php echo wp_kses_post( $webhook_message ); ?>
					</span>
				</li>
			</ul>
			<div class="ran-booster-readiness-actions">
				<div
					id="ran-booster-repository-branch-check-error"
					class="notice notice-<?php echo esc_attr( $repository_branch_check_intent ); ?> inline ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $repository_branch_check_intent ); ?>"
					data-ran-booster-ui-notice
					data-ran-booster-ui-notice-intent="<?php echo esc_attr( $repository_branch_check_intent ); ?>"
					role="alert"
					tabindex="-1"
					<?php if ( null !== $repository_branch_check_message ) { ?>
						data-ran-booster-repository-branch-check
					<?php } else { ?>
						hidden
					<?php } ?>
				><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
						<p data-ran-booster-ui-notice-primary><?php echo esc_html( $repository_branch_check_message ?? '' ); ?></p>
					</div>
					<?php \RAN\Admin\Component\NoticeIcon::print_intent( $repository_branch_check_intent ); ?>
				</div>
				<?php if ( $is_package_edit && is_array( $repository_branch_check_args ?? null ) ) { ?>
					<form method="get" action="<?php echo esc_url( $package_view->get_admin_url() . '#ran-booster-branch-readiness' ); ?>" class="ran-booster-branch-readiness-check-form" data-ran-booster-submit-busy>
						<?php
						foreach ( array(
							'page'        => $package_view->get_page_slug(),
							'package'     => $identifier_value,
							'source_view' => 'branch',
						) + $repository_branch_check_args + ( $package_return_args ?? array() ) as $check_field => $check_value ) {
							?>
							<input type="hidden" name="<?php echo esc_attr( (string) $check_field ); ?>" value="<?php echo esc_attr( (string) $check_value ); ?>">
						<?php } ?>
						<button
						type="submit"
						id="ran-booster-branch-readiness-check"
						class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"
						<?php if ( current_user_can( 'plugin' === $package_view->get_type() ? 'update_plugins' : 'update_themes' ) ) { ?>
						data-ran-booster-save-and-check
						<?php } ?>
						data-ran-booster-busy-label="<?php echo esc_attr( __( 'Checking…', 'ran-booster' ) ); ?>"
						data-ran-booster-busy-message="<?php echo esc_attr( __( 'Checking the branch. This can take a few seconds.', 'ran-booster' ) ); ?>"
						><?php esc_html_e( 'Check branch', 'ran-booster' ); ?></button>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
					</form>
				<?php } ?>
				<?php if ( null !== $repository_confirm_message ) { ?>
					<div id="ran-booster-repository-confirm-result" class="notice notice-<?php echo esc_attr( $repository_confirm_intent ); ?> inline ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $repository_confirm_intent ); ?>" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $repository_confirm_intent ); ?>" role="status" tabindex="-1">
						<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php echo wp_kses_post( $repository_confirm_message ); ?></p></div>
						<?php \RAN\Admin\Component\NoticeIcon::print_intent( $repository_confirm_intent ); ?>
					</div>
				<?php } ?>
				<?php if ( $is_package_edit && $identity_conflict && empty( $provider_unavailable ) && is_array( $repository_confirm_args ?? null ) ) { ?>
					<form method="get" action="<?php echo esc_url( $package_view->get_admin_url() . '#ran-booster-repository-confirm-result' ); ?>" data-ran-booster-submit-busy>
						<?php
						foreach ( array(
							'page'        => $package_view->get_page_slug(),
							'package'     => $identifier_value,
							'source_view' => 'branch',
						) + $repository_confirm_args + ( $package_return_args ?? array() ) as $confirm_field => $confirm_value ) {
							?>
							<input type="hidden" name="<?php echo esc_attr( (string) $confirm_field ); ?>" value="<?php echo esc_attr( (string) $confirm_value ); ?>">
						<?php } ?>
						<button type="submit" id="ran-booster-repository-confirm" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-busy-label="<?php echo esc_attr( __( 'Confirming…', 'ran-booster' ) ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( __( 'Looking the repository up on the Git provider.', 'ran-booster' ) ); ?>"><?php esc_html_e( 'Confirm repository', 'ran-booster' ); ?></button>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
					</form>
				<?php } ?>
				<?php if ( $repository_detail_available ) { ?>
					<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $provider_settings_url ); ?>"><?php echo esc_html( $webhook_action_label ); ?></a>
				<?php } else { ?>
					<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"><?php echo esc_html( $webhook_action_label ); ?></button>
				<?php } ?>
			</div>
		</div>
	</div>
</section>
