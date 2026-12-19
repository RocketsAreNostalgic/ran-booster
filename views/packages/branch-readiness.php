<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Inherited from the including package template.
 *
 * @var string $branch_value
 * @var string $deployment_policy
 * @var string|null $stored_deployment_policy
 * @var string $identifier_value
 * @var array<string, mixed>|null $package_branch_readiness
 * @var array{key:string, label:string, state:'is-warning', message:string, fix_url:?string, fix_label:?string}|null $direct_filesystem_warning
 * @var bool|null $branch_readiness_webhook_rows_only
 * @var \RAN\Admin\PackagePagePresenter $package_view
 * @var string $provider_code
 * @var bool $provider_webhook_available
 * @var string|null $saved_branch_check_credential_label
 * @var string|null $saved_update_credential_label
 * @var bool|null $saved_branch_check_uses_credential
 * @var bool|null $saved_update_uses_credential
 * @var bool|null $repository_branch_check_replayed
 * @var string|null $repository_branch_check_replayed_at
 * @var array{stored_outcome:?string,replay_superseded:bool,result_outcome:?string,verified:bool,known_message:string,list_message:?string,checked_at:?string,branch_checked_ts:?int,evidence_date_line:?string,notice_outcome:?string}|null $package_branch_check_evidence_projection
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
			'panel'      => 'repositories',
			'repository' => rawurlencode( $repository_id ),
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
	'repository' => esc_html__( 'A repository-specific webhook secret is saved.', 'ran-booster' ),
	'shared' => esc_html__( 'A shared owner webhook secret covers this repository.', 'ran-booster' ),
	/* translators: 1: opening link tag to the repository's webhook setup; 2: closing link tag. */
	'none' => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'No matching local %1$swebhook secret%2$s is saved.', 'ran-booster' ), $secret_url, true ),
	/* translators: 1: opening link tag to the repository's webhook setup; 2: closing link tag. */
	default => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'Local %1$swebhook-secret%2$s status is unavailable.', 'ran-booster' ), $secret_url, true ),
};
// The webhook screens' primary site reason; an unknown cause has no destination yet.
$receiver_reason = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::primary_site_reason( $site_reasons );
$receiver_label  = match ( true ) {
	$receiver_ready           => esc_html( \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::receiver_ready_message() ),
	null !== $receiver_reason => (string) \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::site_reason_message( $receiver_reason, true ),
	default                   => esc_html__( 'Webhook setup is unavailable until Booster can confirm this managed repository.', 'ran-booster' ),
};
if ( true === ( $branch_readiness_webhook_rows_only ?? false ) ) {
	if ( ! ( true === ( $provider_webhook_available ?? false ) ) && null === $repository_readiness && null === $site_readiness ) {
		return;
	}
	?>
	<li class="ran-booster-readiness-item <?php echo $secret_ready ? 'is-ok' : 'is-warning'; ?>">
		<?php \RAN\Admin\Component\NoticeIcon::print_status( $secret_ready ? 'success' : 'warning' ); ?>
		<strong><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></strong>
		<span>
			<?php echo wp_kses_post( $secret_label ); ?>
		</span>
	</li>
	<li class="ran-booster-readiness-item <?php echo $receiver_ready ? 'is-ok' : 'is-warning'; ?>">
		<?php \RAN\Admin\Component\NoticeIcon::print_status( $receiver_ready ? 'success' : 'warning' ); ?>
		<strong><?php esc_html_e( 'Webhook receiver', 'ran-booster' ); ?></strong>
		<span>
			<?php echo wp_kses_post( $receiver_label ); ?>
		</span>
	</li>
	<?php
	return;
}
if ( ! isset( $direct_filesystem_warning ) || ! is_array( $direct_filesystem_warning ) ) {
	$direct_filesystem_warning = $is_package_edit && ! $published_release_source
		? \RAN\Admin\PackageStatusProjection::direct_filesystem_warning( false )
		: null;
}
$needs_attention                  = ! $published_release_source
	&& \RAN\Deployment\DeploymentPolicy::AUTOMATIC->value === $deployment_policy
	&& ( ! $receiver_ready || ! $identity_ready || ! $secret_ready );
$branch_check_evidence_projection = isset( $package_branch_check_evidence_projection ) && is_array( $package_branch_check_evidence_projection )
	? $package_branch_check_evidence_projection
	: \RAN\Admin\PackageStatusProjection::branch_check_evidence(
		is_array( $repository_branch_check_evidence ?? null ) ? $repository_branch_check_evidence : null,
		! empty( $provider_unavailable ),
		isset( $saved_branch_check_credential_label ) && is_string( $saved_branch_check_credential_label ) ? $saved_branch_check_credential_label : null,
		isset( $saved_branch_check_uses_credential ) ? true === $saved_branch_check_uses_credential : true,
		isset( $saved_update_credential_label ) && is_string( $saved_update_credential_label ) ? $saved_update_credential_label : null,
		isset( $saved_update_uses_credential ) ? true === $saved_update_uses_credential : true,
		$repository_branch_check_outcome,
		isset( $repository_branch_check_replayed ) && true === $repository_branch_check_replayed,
		is_string( $repository_branch_check_replayed_at ?? null ) ? $repository_branch_check_replayed_at : null
	);
$stored_branch_check_outcome      = $branch_check_evidence_projection['stored_outcome'];
$replay_superseded                = $branch_check_evidence_projection['replay_superseded'];
$branch_check_result              = $branch_check_evidence_projection['result_outcome'];
$repository_branch_verified       = $branch_check_evidence_projection['verified'];
$saved_subdirectory_value         = isset( $saved_subdirectory_value ) && is_string( $saved_subdirectory_value )
	? trim( $saved_subdirectory_value )
	: '';
$branch_check_credential_label    = isset( $saved_branch_check_credential_label ) && is_string( $saved_branch_check_credential_label ) && '' !== trim( $saved_branch_check_credential_label )
	? trim( $saved_branch_check_credential_label )
	: null;
$branch_check_uses_credential     = isset( $saved_branch_check_uses_credential ) ? true === $saved_branch_check_uses_credential : true;
$branch_check_sentences           = \RAN\Admin\PackageAdminController::repository_branch_check_sentences( $branch_check_evidence_projection['notice_outcome'], $branch_check_credential_label, $branch_check_uses_credential );
$repository_branch_check_message  = null !== $branch_check_sentences ? implode( ' ', $branch_check_sentences ) : null;
$repository_branch_check_intent   = null !== $repository_branch_check_message ? 'warning' : 'error';
$repository_state_class           = match ( true ) {
	! $identity_ready             => 'is-warning',
	$repository_branch_verified   => 'is-ok',
	null !== $branch_check_result => 'is-warning',
	default                       => 'is-pending',
};
$saved_branch_value = isset( $saved_branch_value ) && is_string( $saved_branch_value ) ? $saved_branch_value : $branch_value;
$branch_check_known = $branch_check_evidence_projection['known_message'];
$evidence_date_line = $branch_check_evidence_projection['evidence_date_line'];
// Escaped links to the packages that disagree about this repository's identity.
$identity_conflict_links             = array_map(
	static fn ( array $other ): string => '<a href="' . esc_url( (string) $other['settings_url'] ) . '">' . esc_html( (string) $other['display_name'] ) . '</a>',
	array_values( array_filter( is_array( $package_branch_readiness['identity_conflicts'] ?? null ) ? $package_branch_readiness['identity_conflicts'] : array(), 'is_array' ) )
);
$repository_confirm_result           = ! $published_release_source && ! $replay_superseded && is_array( $repository_confirm_result ?? null ) ? $repository_confirm_result : null;
$repository_confirm_notice           = \RAN\Admin\PackageStatusProjection::repository_confirm_notice(
	$repository_confirm_result,
	$persisted_repository_id,
	is_string( $stored_deployment_policy ?? null ) ? $stored_deployment_policy : ( is_string( $deployment_policy ?? null ) ? $deployment_policy : null )
);
$branch_repository_changed_state     = $published_release_source
	? array(
		'blocked'                => false,
		'notice_id'              => '',
		'suppress_generic_error' => false,
	)
	: \RAN\Admin\PackageStatusProjection::repository_changed_state(
		$repository_confirm_result,
		$branch_check_result,
		$branch_check_evidence_projection['notice_outcome']
	);
$branch_repository_changed_blocked   = $branch_repository_changed_state['blocked'];
$branch_repository_changed_notice_id = $branch_repository_changed_state['notice_id'];
if ( $branch_repository_changed_state['suppress_generic_error'] ) {
	$repository_branch_check_message = null;
}
$branch_checked_ts   = $branch_check_evidence_projection['branch_checked_ts'];
$branch_checked_time = null !== $branch_checked_ts
	? \RAN\Admin\PackageStatusProjection::site_time_html( $branch_checked_ts )
	: '';
$branch_checked_html = '' !== $branch_checked_time
	? sprintf(
		/* translators: %s is the date and time of the last check. */
		esc_html__( 'Checked %s', 'ran-booster' ),
		$branch_checked_time
	)
	: '';
$saved_repository_message = $identity_ready
	? sprintf(
		/* translators: 1: branch name, 2: what Booster knows about it. */
		__( 'This package tracks the branch <code>%1$s</code>. %2$s', 'ran-booster' ),
		esc_html( $saved_branch_value ),
		esc_html( $branch_check_known )
	)
	: ( '' === $persisted_repository_id
		? esc_html__( 'No repository ID is saved for this package. To record one, stop managing it and connect it again.', 'ran-booster' )
		: ( array() === $identity_conflict_links
			? esc_html__( 'Other packages record a different name or ID for this repository. Use Check now.', 'ran-booster' )
			: sprintf(
				/* translators: %s: comma-separated links to the other packages. */
				_n( '%s records a different name or ID for this repository. Use Check now.', '%s record a different name or ID for this repository. Use Check now.', count( $identity_conflict_links ), 'ran-booster' ),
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
	$published_release_source  => 'is-neutral',
	! $automatic_updates_ready => 'is-warning',
	$branch_awaiting_push      => 'is-pending',
	default                    => 'is-ok',
};
$branch_readiness_open  = $needs_attention
	|| in_array( $repository_state_class, array( 'is-warning', 'is-error' ), true )
	|| in_array( $subdirectory_state_class, array( 'is-warning', 'is-error' ), true )
	|| null !== $repository_confirm_notice
	|| $branch_repository_changed_blocked
	|| null !== $direct_filesystem_warning;
$readiness_package_type = isset( $package_view ) && is_object( $package_view ) && is_callable( array( $package_view, 'get_type' ) )
	? (string) $package_view->get_type()
	: '';
$readiness_package_id   = isset( $identifier_value ) && is_string( $identifier_value )
	? $identifier_value
	: '';
$readiness_session_key  = '' !== $readiness_package_type && '' !== $readiness_package_id
	? 'branch:' . $readiness_package_type . ':' . $readiness_package_id
	: '';
$readopt_url            = $is_package_edit
	&& null !== $repository_confirm_notice
	&& 'different' === $repository_confirm_notice['outcome']
	&& '' !== $readiness_package_id
	&& \RAN\Admin\PackageStatusProjection::can_readopt( $readiness_package_type )
	? add_query_arg(
		array(
			'page'    => $package_view->get_page_slug(),
			'package' => rawurlencode( $readiness_package_id ),
			'readopt' => '1',
		) + array_map( 'rawurlencode', is_array( $package_return_args ?? null ) ? $package_return_args : array() ),
		$package_view->get_admin_url()
	) . '#ran-booster-danger-zone'
	: null;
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
	<div data-ran-booster-ui-disclosure="package-branch-readiness" data-ran-booster-ui-disclosure-density="compact"<?php echo '' !== $readiness_session_key ? ' data-ran-booster-readiness-session-key="' . esc_attr( $readiness_session_key ) . '"' : ''; ?>>
		<details id="ran-booster-branch-readiness-disclosure" class="ran-booster-settings-disclosure ran-booster-readiness-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure<?php echo $branch_readiness_open ? ' open' : ''; ?>>
			<summary>
				<span id="ran-booster-branch-readiness-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h4"><?php esc_html_e( 'Branch readiness', 'ran-booster' ); ?></span>
				<?php if ( $needs_attention ) { ?>
					<small class="ran-booster-advanced-source-summary" data-ran-booster-ui-disclosure-meta>
						<?php $needs_attention_label = __( 'Needs attention', 'ran-booster' ); ?>
						<?php echo \RAN\Admin\Component\StatusBadge::for_intent( (string) $needs_attention_label, 'high' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes every value. ?>
					</small>
				<?php } ?>
			</summary>
			<div data-ran-booster-ui-disclosure-content class="ran-booster-settings-disclosure__body ran-booster-disclosure__body ran-booster-readiness-disclosure__body">
			<ul class="ran-booster-readiness-list">
				<li class="ran-booster-readiness-item <?php echo esc_attr( $repository_state_class ); ?>">
					<?php \RAN\Admin\Component\NoticeIcon::print_state( $repository_state_class ); ?>
					<strong><?php esc_html_e( 'Saved repository', 'ran-booster' ); ?></strong>
					<span id="ran-booster-branch-saved-repository-status">
						<?php echo wp_kses_post( $saved_repository_message ); ?>
						<?php if ( null !== $evidence_date_line ) { ?>
							<br/><span><?php echo esc_html( $evidence_date_line ); ?></span>
						<?php } ?>
					</span>
				</li>
				<li class="ran-booster-readiness-item <?php echo esc_attr( $subdirectory_state_class ); ?>">
					<?php \RAN\Admin\Component\NoticeIcon::print_state( $subdirectory_state_class ); ?>
					<strong><?php esc_html_e( 'Repository subdirectory', 'ran-booster' ); ?></strong>
					<span><?php echo wp_kses_post( $saved_subdirectory_message ); ?></span>
				</li>
				<?php if ( $retained_readiness ) { ?>
				<li class="ran-booster-readiness-item <?php echo $secret_ready ? 'is-ok' : 'is-warning'; ?>">
					<?php \RAN\Admin\Component\NoticeIcon::print_status( $secret_ready ? 'success' : 'warning' ); ?>
					<strong><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></strong>
					<span>
						<?php echo wp_kses_post( $secret_label ); ?>
					</span>
				</li>
				<li class="ran-booster-readiness-item <?php echo $receiver_ready ? 'is-ok' : 'is-warning'; ?>">
					<?php \RAN\Admin\Component\NoticeIcon::print_status( $receiver_ready ? 'success' : 'warning' ); ?>
					<strong><?php esc_html_e( 'Webhook receiver', 'ran-booster' ); ?></strong>
					<span>
						<?php echo wp_kses_post( $receiver_label ); ?>
					</span>
				</li>
				<?php } ?>
				<li class="ran-booster-readiness-item <?php echo esc_attr( $webhook_state_class ); ?>">
					<?php \RAN\Admin\Component\NoticeIcon::print_state( $webhook_state_class ); ?>
					<strong><?php esc_html_e( 'Webhook health', 'ran-booster' ); ?></strong>
					<span>
						<?php echo wp_kses_post( $webhook_message ); ?>
					</span>
				</li>
			</ul>
			<?php if ( null !== $direct_filesystem_warning ) { ?>
				<ul class="ran-booster-readiness-list ran-booster-readiness-warnings" aria-label="<?php esc_attr_e( 'Branch readiness warnings', 'ran-booster' ); ?>">
					<li class="ran-booster-readiness-item <?php echo esc_attr( $direct_filesystem_warning['state'] ); ?>" data-ran-booster-readiness-warning="<?php echo esc_attr( $direct_filesystem_warning['key'] ); ?>">
						<?php \RAN\Admin\Component\NoticeIcon::print_state( $direct_filesystem_warning['state'] ); ?>
						<strong><?php echo esc_html( $direct_filesystem_warning['label'] ); ?></strong>
						<?php
						echo '<span>' . esc_html( $direct_filesystem_warning['message'] );
						if ( null !== $direct_filesystem_warning['fix_url'] && null !== $direct_filesystem_warning['fix_label'] && '' !== $direct_filesystem_warning['fix_url'] && '' !== $direct_filesystem_warning['fix_label'] ) {
							echo ' <a href="' . esc_url( $direct_filesystem_warning['fix_url'] ) . '">' . esc_html( $direct_filesystem_warning['fix_label'] ) . '</a>';
						}
						echo '</span>';
						?>
					</li>
				</ul>
			<?php } ?>
			<div class="ran-booster-readiness-actions">
				<?php
				$is_standalone_branch_check = empty( $is_save_landing )
					&& null !== $repository_branch_check_outcome
					&& empty( $repository_branch_check_replayed )
					&& ! $replay_superseded;
				if ( $is_standalone_branch_check && in_array( $repository_branch_check_outcome, array( 'verified', 'subdirectory_deferred' ), true ) ) {
					$branch_check_flash_html = \RAN\Admin\Feedback\FeedbackFlash::container(
						\RAN\Admin\Feedback\FeedbackFlash::item(
							'package_branch_check_verified',
							'success',
							__( 'Branch check complete. The saved branch is accessible.', 'ran-booster' )
						)
					);
					echo $branch_check_flash_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FeedbackFlash::container() escapes every dynamic value; the key is a closed code.
				}
				$branch_check_notice_attrs = array(
					'role'     => null !== $repository_branch_check_message ? 'alert' : null,
					'tabindex' => '-1',
					'data-ran-booster-repository-branch-check' => null !== $repository_branch_check_message,
					'hidden'   => null === $repository_branch_check_message,
				);
				if ( $is_standalone_branch_check && null !== $repository_branch_check_message ) {
					$branch_check_notice_attrs['data-feedback-key']     = 'package_branch_check';
					$branch_check_notice_attrs['data-feedback-summary'] = __( 'Branch check needs attention.', 'ran-booster' );
				}
				\RAN\Admin\Component\AdminNotice::print(
					$repository_branch_check_intent,
					'<p data-ran-booster-ui-notice-primary>' . esc_html( $repository_branch_check_message ?? '' ) . '</p>',
					array(
						'id'         => 'ran-booster-repository-branch-check-error',
						'attributes' => $branch_check_notice_attrs,
					)
				);
				if ( null !== $repository_confirm_notice ) {
					\RAN\Admin\Component\AdminNotice::print(
						$repository_confirm_notice['intent'],
						'<p>' . wp_kses_post( $repository_confirm_notice['html'] ) . '</p>',
						array(
							'id'         => 'ran-booster-repository-confirm-result',
							'actions'    => null !== $readopt_url
								? '<a class="' . esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', true, true ) . ' ran-wp-ui-notice__action-button' ) . '" href="' . esc_url( $readopt_url ) . '" data-ran-booster-readopt-shortcut>' . esc_html__( 'Stop managing and connect again', 'ran-booster' ) . '</a>'
								: '',
							'attributes' => array(
								'role'     => 'status',
								'tabindex' => '-1',
							),
						)
					);
				}
				?>
				<?php if ( $is_package_edit && is_array( $repository_branch_check_args ?? null ) ) { ?>
					<form method="get" action="<?php echo esc_url( $package_view->get_admin_url() . '#ran-booster-branch-readiness' ); ?>" class="ran-booster-branch-readiness-check-form" data-ran-booster-submit-busy>
						<?php
						foreach ( array(
							'page'        => $package_view->get_page_slug(),
							'package'     => $identifier_value,
							'source_view' => 'branch',
						) + $repository_branch_check_args + ( $package_return_args ?? array() ) as $check_field => $check_value ) {
							?>
							<input type="hidden" name="<?php echo esc_attr( (string) $check_field ); ?>" value="<?php echo htmlspecialchars( (string) $check_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like query parameters such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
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
						><?php esc_html_e( 'Check now', 'ran-booster' ); ?></button>
						<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
					</form>
				<?php } ?>
				<?php if ( '' !== $branch_checked_html ) { ?>
					<span class="ran-booster-readiness-actions__meta"><?php echo wp_kses( $branch_checked_html, array( 'time' => array( 'datetime' => true ) ) ); ?></span>
				<?php } ?>
				<span class="ran-booster-readiness-actions__end">
					<?php if ( $repository_detail_available ) { ?>
						<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $provider_settings_url ); ?>"><?php echo esc_html( $webhook_action_label ); ?></a>
					<?php } else { ?>
						<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"><?php echo esc_html( $webhook_action_label ); ?></button>
					<?php } ?>
				</span>
			</div>
			</div>
		</details>
	</div>
</section>
