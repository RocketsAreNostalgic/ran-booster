<?php
/**
 * Core placement and rendering for stateless repository webhook management controls.
 *
 * @package RAN\Booster
 */

declare( strict_types = 1 );

namespace RAN\Admin\WebhookManagement;

use RAN\Webhook\WebhookStateStore;
use RAN\Admin\AdminRoutes;
use RAN\Admin\Component\AdminIcon;
use RAN\Admin\Component\AdminNotice;
use RAN\Admin\Component\StatusBadge;
use RAN\Secrets\CredentialAuthority;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\Operation\WebhookOperationCoordinator;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;

/**
 * @internal Core placement for providers offering the stateless webhook-lifecycle capability.
 * @phpstan-import-type WebhookPanel from WebhookDisplayModel
 */
final class RepositoryWebhookManagementControls {
	private const ADMIN_STYLE_HANDLE     = 'ran-booster-repository-webhook-management';
	private const DELIVERY_SCRIPT_HANDLE = 'ran-booster-webhook-delivery';
	private const NO_STORE               = 'no-store, no-cache, must-revalidate, max-age=0';

	private readonly WebhookManagementController $controller;
	private readonly WebhookDisplayModel $display;
	private readonly WebhookStateStore $state;
	private readonly WebhookReadiness $readiness;
	private bool $enabled = false;

	/** @var array<string, array{id: string, summary: string, content: callable(): null}> */
	private static array $core_documentation_sections = array();

	public function __construct(
		WebhookReadiness $readiness,
		WebhookStateStore $state,
		private readonly SecretsFile $secrets,
		private readonly AdminInteractionFacade $admin_interaction,
		private readonly ProviderRegistry $providers,
		private readonly string $plugin_path,
		private readonly string $plugin_url,
		ManagedPackageWebhookAuthorityResolver $authorities,
		?\RAN\Activity\ActivityStore $activity = null
	) {
		$this->readiness  = $readiness;
		$this->state      = $state;
		$this->display    = new WebhookDisplayModel( $readiness, $state );
		$this->controller = new WebhookManagementController(
			new WebhookOperationCoordinator( $readiness, $state, $secrets, $providers, activity: $activity ),
			$this->display,
			$providers,
			$authorities
		);
		$this->controller->use_admin_interaction_facade( $admin_interaction );
	}

	public function register(): void {
		$this->enabled = true;
		foreach ( $this->controller->provider_metadata_list() as $metadata ) {
			$provider_code  = $metadata->code->value;
			$provider_label = $metadata->label;
			add_filter(
				'ran_booster_documentation_sections_after_provider_' . $provider_code,
				fn ( array $sections ): array => $this->documentation_sections( $sections, $provider_code, $provider_label ),
				10,
				1
			);
		}
		add_action( 'admin_post_' . WebhookManagementController::ADMIN_POST_ACTION, array( $this, 'handle_admin_post' ) );
		add_action( 'wp_ajax_' . WebhookManagementController::DELIVERY_STATUS_ACTION, array( $this, 'handle_delivery_status' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	public function supports_provider( string $provider_code ): bool {
		return $this->enabled && $this->controller->provider_metadata( $provider_code ) instanceof ProviderMetadata;
	}

	/** Whether a registered provider claims the stateless webhook-lifecycle capability. */
	public function has_management_capability( string $provider_code ): bool {
		return $this->enabled && $this->claimed_provider_metadata( $provider_code ) instanceof ProviderMetadata;
	}

	/**
	 * Shared server-rendered no-JS confirmation projection for removing a repository webhook.
	 *
	 * @return array{
	 *     kind: string,
	 *     heading: string,
	 *     descriptions: list<string>,
	 *     packages: list<array{type: string, identifier: string, installed: bool, edit_url: ?string}>,
	 *     can_confirm: bool,
	 *     confirm_label: string,
	 *     cancel_url: string,
	 *     form_action: string,
	 *     nonce_action: ?string,
	 *     hidden_fields: array<string, string>
	 * }|null
	 */
	public function confirm_remove_action( string $provider_code, string $repository_id, string $repository_label = '', string $fallback_return_url = '' ): ?array {
		if ( ! $this->supports_provider( $provider_code ) ) {
			return null;
		}
		$context = $this->controller->confirm_remove_context( $provider_code, $repository_id );
		if ( null === $context ) {
			return null;
		}
		$return_url = '' !== $context['return_url'] ? $context['return_url'] : $fallback_return_url;
		$label      = trim( $repository_label );
		$heading    = '' !== $label
			/* translators: %s: repository full name. */
			? sprintf( __( 'Remove webhook for %s?', 'ran-booster' ), $label )
			: __( 'Remove webhook?', 'ran-booster' );

		return array(
			'kind'          => 'remove-webhook',
			'heading'       => $heading,
			'descriptions'  => array( WebhookDisplayModel::remove_confirmation_message( $context['provider_label'] ) ),
			'packages'      => array(),
			'can_confirm'   => true,
			'confirm_label' => __( 'Remove', 'ran-booster' ),
			'cancel_url'    => $return_url,
			'form_action'   => $this->display->remove_operation_url( $provider_code, $repository_id ),
			'nonce_action'  => null,
			'hidden_fields' => array(
				'action'                                  => WebhookManagementController::ADMIN_POST_ACTION,
				'provider_code'                           => $provider_code,
				'repository_id'                           => $repository_id,
				'booster_credential_id'                   => $context['credential_id'],
				'return_url'                              => $return_url,
				'repository_webhook_management_operation' => 'remove',
				'ran_booster_confirmed'                   => '1',
			),
		);
	}

	/**
	 * @param array<array-key, array<string, mixed>> $rows
	 * @param array<array-key, array<string, mixed>> $repository_projections
	 * @return array<array-key, array<string, mixed>>
	 */
	public function enrich_repository_rows( array $rows, string $provider_code, array $repository_projections, string $return_url ): array {
		$metadata = $this->supports_provider( $provider_code ) ? $this->controller->provider_metadata( $provider_code ) : null;
		if ( ! $metadata instanceof ProviderMetadata ) {
			return $this->display->enrich_historical_rows( $rows, $provider_code, $repository_projections );
		}

		return $this->display->enrich_rows( $rows, $provider_code, $repository_projections, $return_url );
	}

	/** @return WebhookPanel|null */
	private function repository_webhook_panel_model( string $provider_code, string $repository_id, string $return_url ): ?array {
		$metadata = $this->supports_provider( $provider_code ) ? $this->controller->provider_metadata( $provider_code ) : null;
		if ( ! $metadata instanceof ProviderMetadata ) {
			return null;
		}

		$context = $this->controller->panel_context( $provider_code, $repository_id );

		return $this->display->panel(
			$provider_code,
			$metadata->label,
			$repository_id,
			$return_url,
			$context['result'],
			CredentialAuthority::held(),
			$context['remediation'],
			null,
			$context['ping'],
			$context['operation'],
			$context['state'],
			$context['ping_state'],
			$context['since'],
			$context['ping_remediation']
		);
	}

	/**
	 * @param array<string,mixed> $model
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The included panel view reads $panel_part, $site_notice_id, $manual_setup_available, $manual_disabled_reason, $credential_error, $webhook_profile_error, and $manual_setup_modal_url as local template variables.
	private function render_repository_webhook_panel_model(
		array $model,
		string $panel_part,
		string $site_notice_id = '',
		bool $manual_setup_available = false,
		string $manual_disabled_reason = '',
		string $credential_error = '',
		string $webhook_profile_error = '',
		string $manual_setup_modal_url = ''
	): string {
		ob_start();
		if ( null !== ( $model['interaction_request'] ?? null ) ) {
			$this->admin_interaction->render_form_attributes( $model['interaction_request'] );
		}
		$form_attributes = (string) ob_get_clean();
		ob_start();
		require __DIR__ . '/views/panel.php';

		return (string) ob_get_clean();
	}

	/**
	 * Render the Push-to-Deploy card on its repository-owned page.
	 *
	 * @param array<array-key, mixed> $row                  Repository row; its package summaries decide whether Branch is in use.
	 * @param bool|null               $has_webhook_settings Whether the provider exposes signing-secret settings; null infers from provider metadata.
	 */
	public function render_repository_webhook_setup(
		string $provider_code,
		string $repository_id,
		string $return_url,
		bool $has_branch_consumer = true,
		string $repository = '',
		array $row = array(),
		string $manual_setup_html = '',
		?bool $has_webhook_settings = null,
		string $manual_setup_modal_url = ''
	): ?string {
		$packages         = is_array( $row['package_summaries'] ?? null ) ? array_filter( $row['package_summaries'], 'is_array' ) : array();
		$in_use           = array() !== $packages
			? array() !== array_filter( $packages, static fn ( array $package ): bool => 'branch' === ( $package['source'] ?? null ) )
			: $has_branch_consumer;
		$record           = $this->state->find( $provider_code, $repository_id );
		$verified_at      = is_array( $record ) ? $record['last_verified_at'] : null;
		$claimed_metadata = $this->claimed_provider_metadata( $provider_code );

		if ( ! $in_use ) {
			return $this->render_release_only_webhook_setup(
				$provider_code,
				$repository_id,
				$return_url,
				$repository,
				$row,
				$record,
				$verified_at,
				$claimed_metadata
			);
		}

		if ( ! $this->supports_provider( $provider_code ) && $claimed_metadata instanceof ProviderMetadata ) {
			$this->render_repository_webhook_section(
				StatusBadge::for_intent( __( 'Not ready', 'ran-booster' ), 'medium' ),
				WebhookDisplayModel::state_line_html( $in_use, $verified_at ),
				'',
				'',
				'',
				null,
				array(
					array(
						'class'   => 'notice-warning',
						/* translators: %s: provider name. */
						'message' => sprintf( __( '%s doesn\'t support webhook setup yet.', 'ran-booster' ), $claimed_metadata->label ),
					),
				)
			);

			return null;
		}

		$readiness_state      = $this->repository_readiness_state( $provider_code, $repository_id, $in_use, $record );
		$site_blocked         = $readiness_state['site_blocked'];
		$site_notice          = $site_blocked ? $readiness_state['site_notice_html'] : null;
		$site_notice_id       = null !== $site_notice ? 'ran-booster-repository-webhook-site-notice' : '';
		$credential_authority = CredentialAuthority::held();
		$metadata             = $this->controller->provider_metadata( $provider_code );
		$model                = ! $site_blocked && $has_branch_consumer ? $this->repository_webhook_panel_model( $provider_code, $repository_id, $return_url ) : null;
		$notices              = array();

		if ( ! is_array( $model ) && $metadata instanceof ProviderMetadata ) {
			$reason = match ( true ) {
				$site_blocked               => $readiness_state['site_reason_text'],
				! $has_branch_consumer      => __( 'Webhook operations are unavailable while no eligible Branch package uses this repository.', 'ran-booster' ),
				! $credential_authority     => __( 'You are not permitted to manage this repository webhook.', 'ran-booster' ),
				default                     => __( 'Webhook setup is unavailable until Booster can confirm this managed repository.', 'ran-booster' ),
			};
			$model = $this->display->unavailable_panel(
				$provider_code,
				$metadata->label,
				$repository_id,
				( '' !== trim( $repository ) ) ? $repository : $repository_id,
				$return_url,
				$reason,
				$this->repository_webhook_settings_url(
					$provider_code,
					( '' !== trim( $repository ) ) ? $repository : null,
					$repository_id,
					$readiness_state['preselected_credential_id']
				)
			);
			if ( ! $site_blocked && $has_branch_consumer ) {
				$notices[] = array(
					'class'   => 'notice-warning',
					'message' => $reason,
				);
			}
		}

		if ( ! $site_blocked && $has_branch_consumer && $credential_authority && WebhookReadiness::STORAGE_SETUP_AVAILABLE === $readiness_state['storage_state'] ) {
			$notices[] = array(
				'class'        => 'notice-info',
				'message'      => WebhookDisplayModel::storage_setup_available_message( false ),
				'message_html' => WebhookDisplayModel::storage_setup_available_message( true ),
			);
		}

		$credential_error              = '';
		$webhook_profile_error         = '';
		$provider_has_webhook_settings = $this->provider_has_webhook_settings( $metadata, $has_webhook_settings );
		if ( is_array( $model ) ) {
			$resolved_credential_id               = is_string( $model['management_credential_id'] ?? null ) && '' !== $model['management_credential_id']
				? $model['management_credential_id']
				: $readiness_state['preselected_credential_id'];
			$model['webhooks_url']                = $this->repository_webhook_settings_url(
				$provider_code,
				$model['repository'],
				$repository_id,
				$resolved_credential_id
			);
			$model['has_webhook_settings']        = $provider_has_webhook_settings;
			$model['active_secret']               = $credential_authority
				? $this->active_repository_webhook_secret(
					$provider_code,
					$repository_id,
					$model['repository'],
					$record,
					$metadata,
					(string) $model['return_url'],
					$provider_has_webhook_settings
				)
				: null;
			$model['webhook_profile_placeholder'] = WebhookDisplayModel::webhook_profile_placeholder(
				$model['active_secret'],
				( $model['disabled'] || $model['webhook_profile_disabled'] || $site_blocked ) && null === $model['webhook_profile_id'],
				$model['webhook_profile_placeholder']
			);
			if ( is_array( $model['result'] ?? null ) ) {
				$result_key = $model['result']['key'] ?? null;
				if ( 'webhook_management_invalid_token' === $result_key ) {
					$credential_error = $model['result']['message'];
					$model['result']  = null;
				} elseif ( 'webhook_management_missing_webhook_secret' === $result_key ) {
					$webhook_profile_error = $model['result']['message'];
					$model['result']       = null;
				}
			}
		}

		$manual_available       = ! $site_blocked && $has_branch_consumer && $credential_authority && '' !== trim( $manual_setup_html );
		$manual_disabled_reason = match ( true ) {
			! $has_branch_consumer  => __( 'Published-release packages ignore pushes; no Branch package currently uses this repository webhook.', 'ran-booster' ),
			! $credential_authority => __( 'You are not permitted to manage this repository webhook.', 'ran-booster' ),
			default                 => '',
		};

		$this->render_repository_webhook_section(
			StatusBadge::for_intent( $readiness_state['badge']['label'], $readiness_state['badge']['intent'] ),
			$site_blocked ? null : WebhookDisplayModel::state_line_html( $in_use, $verified_at ),
			is_array( $model ) ? $this->render_repository_webhook_panel_model( $model, 'form', $site_notice_id, $manual_available, $manual_disabled_reason, $credential_error, $webhook_profile_error ) : '',
			is_array( $model ) ? $this->render_repository_webhook_panel_model( $model, 'actions', $site_notice_id, $manual_available, $manual_disabled_reason, '', '', $manual_setup_modal_url ) : '',
			$manual_available ? $manual_setup_html : '',
			$site_notice,
			$notices
		);

		return $model['webhooks_url'] ?? null;
	}

	/**
	 * Render the Push-to-Deploy card for a Releases-only repository:
	 * - Case 1 (no verified webhook and no secret coverage): Not in use badge + one muted line.
	 * - Case 2 (verified webhook or secret coverage): Not in use badge + cleanup info notice,
	 *   optional site notice when blocked, and single Remove button beside Manage repo webhooks on %s.
	 *
	 * @param array<array-key, mixed>                                                                                                   $row
	 * @param array{schema_version:int,last_verified_at:?string,last_verified_secret_id:?string,created_secret_id:?string,created_secret_revision:?int}|null $record
	 */
	private function render_release_only_webhook_setup(
		string $provider_code,
		string $repository_id,
		string $return_url,
		string $repository,
		array $row,
		?array $record,
		?string $verified_at,
		?ProviderMetadata $claimed_metadata
	): ?string {
		$locator        = '' !== trim( $repository )
			? $repository
			: ( is_string( $row['repository'] ?? null ) ? $row['repository'] : '' );
		$has_locator    = '' !== trim( $locator );
		$coverage       = $this->repository_secret_coverage( $provider_code, $repository_id, $locator, $row );
		$has_verified   = null !== $verified_at && '' !== trim( $verified_at );
		$cleanup_needed = $has_verified || in_array( $coverage, array( WebhookReadiness::SECRET_REPOSITORY, WebhookReadiness::SECRET_SHARED ), true );
		$badge_html     = StatusBadge::for_intent( __( 'Not in use', 'ran-booster' ), 'none' );
		$metadata       = $this->supports_provider( $provider_code ) ? $this->controller->provider_metadata( $provider_code ) : null;
		$row_credential = is_string( $row['preselected_credential_id'] ?? null ) && '' !== $row['preselected_credential_id']
			? $row['preselected_credential_id']
			: null;
		$webhooks_url   = $this->repository_webhook_settings_url( $provider_code, $has_locator ? $locator : null, $repository_id, $row_credential );

		if ( ! $cleanup_needed ) {
			$result_html = '';
			if ( $metadata instanceof ProviderMetadata ) {
				$context = $this->controller->panel_context( $provider_code, $repository_id );
				$result  = $this->display->panel_result_from_context( $provider_code, $metadata->label, $repository_id, $return_url, $context );
				if ( null !== $result ) {
					$result_html = $this->render_repository_webhook_panel_model(
						array(
							'result'       => $result,
							'webhooks_url' => $webhooks_url,
							'secrets_url'  => $this->display->provider_settings_url( $provider_code, 'signing-secrets' ),
						),
						'result'
					);
				}
			}

			$this->render_repository_webhook_section(
				$badge_html,
				esc_html( WebhookDisplayModel::release_only_unused_line() ),
				$result_html,
				'',
				'',
				null,
				array()
			);

			return null;
		}

		$readiness_state = $this->repository_readiness_state( $provider_code, $repository_id, false, $record );
		$site_blocked    = $readiness_state['site_blocked'];
		$site_notice     = $site_blocked ? $readiness_state['site_notice_html'] : null;
		$site_notice_id  = null !== $site_notice ? 'ran-booster-repository-webhook-site-notice' : '';
		$provider_label  = $metadata instanceof ProviderMetadata
			? $metadata->label
			: ( $claimed_metadata instanceof ProviderMetadata ? $claimed_metadata->label : __( 'Git provider', 'ran-booster' ) );
		$context         = $metadata instanceof ProviderMetadata ? $this->controller->panel_context( $provider_code, $repository_id ) : null;
		$cleanup_model   = $this->display->cleanup_panel(
			$provider_code,
			$provider_label,
			$repository_id,
			$has_locator ? $locator : $repository_id,
			$return_url,
			CredentialAuthority::held(),
			$metadata instanceof ProviderMetadata,
			$site_blocked,
			$readiness_state['site_reason_text'],
			$webhooks_url,
			$context
		);

		$this->render_repository_webhook_section(
			$badge_html,
			null,
			$this->render_repository_webhook_panel_model( $cleanup_model, 'cleanup', $site_notice_id ),
			'',
			'',
			$site_notice,
			array(),
			WebhookDisplayModel::release_only_cleanup_notice()
		);

		return $webhooks_url;
	}

	/** @param array<array-key, mixed> $row */
	private function repository_secret_coverage( string $provider_code, string $repository_id, string $repository, array $row ): string {
		$row_coverage = is_string( $row['local_secret_coverage'] ?? null ) ? $row['local_secret_coverage'] : null;
		if ( in_array( $row_coverage, array( WebhookReadiness::SECRET_REPOSITORY, WebhookReadiness::SECRET_SHARED ), true ) ) {
			return $row_coverage;
		}
		if ( '' !== trim( $repository ) ) {
			$normalized_id = '' !== trim( $repository_id ) ? $repository_id : null;
			$computed      = $this->readiness->repository_secret_coverage(
				$provider_code,
				$repository,
				$normalized_id
			);
			if ( WebhookReadiness::SECRET_UNKNOWN !== $computed ) {
				return $computed;
			}
		}

		return $row_coverage ?? WebhookReadiness::SECRET_UNKNOWN;
	}

	/**
	 * Public helper for resolving the repository's external webhook settings URL.
	 */
	public function repository_webhooks_url(
		string $provider_code,
		?string $repository,
		string $repository_id = '',
		?string $credential_id = null
	): ?string {
		return $this->repository_webhook_settings_url( $provider_code, $repository, $repository_id, $credential_id );
	}

	/**
	 * Determine whether the repository panel may link to signing-secret settings.
	 */
	private function provider_has_webhook_settings( ?ProviderMetadata $metadata, ?bool $has_webhook_settings ): bool {
		if ( null !== $has_webhook_settings ) {
			return $has_webhook_settings;
		}
		if ( $metadata instanceof ProviderMetadata && null !== $metadata->admin ) {
			return array() !== $metadata->admin->webhook_scopes;
		}

		return true;
	}

	/**
	 * Resolve display-safe identity metadata for the repository's active or
	 * highest-ranked applicable saved webhook secret without reading secret
	 * material or making any provider call.
	 *
	 * @param array{schema_version:int,last_verified_at:?string,last_verified_secret_id:?string,created_secret_id:?string,created_secret_revision:?int}|null $record
	 * @return array{
	 *     id: string,
	 *     label: string,
	 *     scope: string,
	 *     scope_label: string,
	 *     target: string,
	 *     can_edit: bool,
	 *     config_managed: bool,
	 *     edit_url: string
	 * }|null
	 */
	private function active_repository_webhook_secret(
		string $provider_code,
		string $repository_id,
		string $repository,
		?array $record,
		?ProviderMetadata $metadata,
		string $repository_return_url,
		bool $has_webhook_settings
	): ?array {
		if ( ! CredentialAuthority::held() ) {
			return null;
		}

		try {
			$profiles = $this->secrets->webhook_profiles( $provider_code );
		} catch ( \Throwable ) {
			return null;
		}

		$scope_labels   = array();
		$offered_scopes = null;
		$admin          = $metadata?->admin;
		if ( null !== $admin ) {
			$offered_scopes = array();
			foreach ( $admin->webhook_scopes as $scope_meta ) {
				$scope_labels[ $scope_meta->code ] = $scope_meta->label;
				$offered_scopes[]                  = $scope_meta->code;
			}
		}

		$preferred_ids = array_values(
			array_filter(
				array(
					is_array( $record ) ? $record['last_verified_secret_id'] : null,
					is_array( $record ) ? $record['created_secret_id'] : null,
				),
				static fn ( ?string $candidate ): bool => null !== $candidate && '' !== $candidate
			)
		);
		$selected      = WebhookReadiness::active_repository_webhook_secret(
			$repository_id,
			$repository,
			$profiles,
			$scope_labels,
			$preferred_ids,
			$offered_scopes
		);
		if ( null === $selected ) {
			return null;
		}

		$edit_base_url = add_query_arg(
			array(
				'edit_webhook_secret' => false,
				'add_webhook_secret'  => false,
			),
			$repository_return_url
		);

		return array_merge(
			$selected,
			array(
				'can_edit' => $selected['can_edit'] && $has_webhook_settings,
				'edit_url' => add_query_arg( 'edit_webhook_secret', rawurlencode( $selected['id'] ), $edit_base_url ) . '#ran-booster-webhook-editor',
			)
		);
	}

	private function repository_webhook_settings_url(
		string $provider_code,
		?string $fallback_repository,
		string $repository_id = '',
		?string $credential_id = null
	): ?string {
		if ( null === $fallback_repository ) {
			return null;
		}

		return $this->providers->resolve_repository_webhook_settings_url(
			$provider_code,
			$fallback_repository,
			$repository_id,
			$credential_id
		);
	}

	/**
	 * @param array{schema_version:int,last_verified_at:?string,last_verified_secret_id:?string,created_secret_id:?string,created_secret_revision:?int}|null $record
	 * @return array{site_blocked:bool,site_reason_text:string,site_notice_html:?string,storage_state:string,preselected_credential_id:?string,badge:array{label:string,intent:string}}
	 */
	private function repository_readiness_state( string $provider_code, string $repository_id, bool $in_use, ?array $record ): array {
		$site       = null;
		$repository = null;
		try {
			$readiness = $this->readiness->evaluate( $provider_code );
			$site      = $readiness['site'];
			foreach ( $readiness['repositories'] as $candidate ) {
				if ( ( $candidate['repository_id'] ?? null ) === $repository_id ) {
					$repository = $candidate;
					break;
				}
			}
		} catch ( \Throwable ) {
			$site       = null;
			$repository = null;
		}

		$site_reason_codes = null !== $site ? $site['reason_codes'] : array();
		$storage_state     = is_string( $site['storage_state'] ?? null ) ? $site['storage_state'] : WebhookReadiness::STORAGE_UNAVAILABLE;
		$primary_reason    = WebhookDisplayModel::primary_site_reason( $site_reason_codes );
		$site_blocked      = null === $site || WebhookReadiness::READY !== $site['status'] || null !== $primary_reason;
		$fallback          = __( 'Webhook setup is unavailable until Booster can confirm this managed repository.', 'ran-booster' );
		$site_reason_text  = null !== $primary_reason
			? (string) WebhookDisplayModel::site_reason_message( $primary_reason, false )
			: $fallback;
		$site_notice_html  = $site_blocked
			? ( null !== $primary_reason ? (string) WebhookDisplayModel::site_reason_message( $primary_reason, true ) : esc_html( $fallback ) )
			: null;

		$policies        = is_array( $repository['deployment_policies'] ?? null ) ? $repository['deployment_policies'] : array();
		$automatic_count = is_int( $policies['automatic'] ?? null ) ? $policies['automatic'] : 0;
		$secret_coverage = is_string( $repository['local_secret_coverage'] ?? null ) ? $repository['local_secret_coverage'] : 'unknown';
		$verified_at     = is_array( $record ) ? $record['last_verified_at'] : null;
		$pending_created = is_array( $record ) && null !== $record['created_secret_id'];

		return array(
			'site_blocked'              => $site_blocked,
			'site_reason_text'          => $site_reason_text,
			'site_notice_html'          => $site_notice_html,
			'storage_state'             => $storage_state,
			'preselected_credential_id' => is_string( $repository['preselected_credential_id'] ?? null ) && '' !== $repository['preselected_credential_id']
				? $repository['preselected_credential_id']
				: null,
			'badge'                     => WebhookDisplayModel::push_to_deploy_state(
				$in_use,
				! $site_blocked,
				$secret_coverage,
				$verified_at,
				0 < $automatic_count,
				$pending_created
			),
		);
	}

	/**
	 * @param list<array{class:string,message:string,message_html?:string,heading?:string,details?:list<string>}> $notices
	 */
	private function render_repository_webhook_section(
		string $badge_html,
		?string $state_line,
		string $panel,
		string $actions,
		string $manual_setup_html,
		?string $site_notice_html,
		array $notices,
		?string $cleanup_notice = null
	): void {
		$has_footer = '' !== trim( $actions );
		?>
		<section class="ran-booster-settings-section ran-booster-repository-webhook-section ran-booster-card" data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-webhook-heading"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
			<header class="ran-booster-settings-section__header">
				<div id="ran-booster-repository-webhook-automation-heading" class="ran-booster-repository-publishing__heading">
					<h3 id="ran-booster-repository-webhook-heading"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Push-to-Deploy', 'ran-booster' ); ?></span></span></h3>
					<?php echo $badge_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes its label. ?>
				</div>
			</header>
			<div class="ran-booster-settings-section__body<?php echo $has_footer ? ' ran-booster-settings-section__body--footed' : ''; ?>">
				<?php
				if ( null !== $cleanup_notice && '' !== $cleanup_notice ) {
					AdminNotice::print_text(
						'info',
						$cleanup_notice,
						array(
							'classes'    => array( 'ran-booster-repository-webhook-management__notice' ),
							'attributes' => array( 'data-ran-booster-repository-webhook-cleanup-notice' => true ),
						)
					);
				}
				if ( null !== $site_notice_html ) {
					AdminNotice::print(
						'info',
						'<p>' . wp_kses_post( $site_notice_html ) . '</p>',
						array(
							'id'         => 'ran-booster-repository-webhook-site-notice',
							'classes'    => array( 'ran-booster-repository-webhook-management__notice' ),
							'attributes' => array( 'data-ran-booster-repository-webhook-site-notice' => true ),
						)
					);
				} elseif ( null !== $state_line && '' !== $state_line ) {
					?>
					<p class="ran-booster-repository-webhook-state" data-ran-booster-repository-webhook-state><?php echo wp_kses( $state_line, array( 'time' => array( 'datetime' => true ) ) ); ?></p>
				<?php } ?>
				<?php if ( array() !== $notices ) { ?>
				<div class="ran-booster-repository-webhook-management__notices">
					<?php foreach ( $notices as $notice ) { ?>
						<?php
						$notice_title = isset( $notice['heading'] ) && '' !== $notice['heading'] ? $notice['heading'] : '';
						$description  = '<p>' . ( isset( $notice['message_html'] ) ? wp_kses_post( $notice['message_html'] ) : esc_html( $notice['message'] ) ) . '</p>';
						foreach ( $notice['details'] ?? array() as $detail ) {
							$description .= '<p>' . esc_html( $detail ) . '</p>';
						}
						AdminNotice::print(
							AdminNotice::intent_from_class( $notice['class'] ),
							$description,
							array(
								'title'   => $notice_title,
								'classes' => array( 'ran-booster-repository-webhook-management__notice' ),
							)
						);
						?>
					<?php } ?>
				</div>
				<?php } ?>
				<?php if ( '' !== $panel ) { ?>
					<?php echo $panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured output is rendered and escaped by the fixed Core panel view. ?>
				<?php } ?>
				<?php if ( '' !== trim( $manual_setup_html ) ) { ?>
					<div class="ran-booster-manual-setup hide-if-js" data-ran-booster-manual-setup-source>
						<h4 class="ran-booster-manual-setup__heading"><?php esc_html_e( 'Manual setup', 'ran-booster' ); ?></h4>
						<?php echo $manual_setup_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured output is rendered and escaped by views/provider/manual-setup.php. ?>
					</div>
				<?php } ?>
				<?php if ( $has_footer ) { ?>
					<?php echo $actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured output is rendered and escaped by the fixed Core panel view. ?>
				<?php } ?>
			</div>
		</div></div></section>
		<?php
	}

	private function claimed_provider_metadata( string $provider_code ): ?ProviderMetadata {
		try {
			$metadata = $this->providers->metadata()[ $provider_code ] ?? null;
			$provider = $this->providers->get( $provider_code );
		} catch ( \Throwable ) {
			return null;
		}

		return $metadata instanceof ProviderMetadata
			&& hash_equals( $provider_code, $metadata->code->value )
			&& $provider instanceof RepositoryWebhookLifecycle
			? $metadata
			: null;
	}

	/**
	 * Consume Core's provider webhook documentation snapshot so add-on filter mutations cannot drop or override it.
	 *
	 * @internal
	 * @return array{id: string, summary: string, content: callable(): null}|null
	 */
	public static function take_core_documentation_section( string $provider_code ): ?array {
		$section = self::$core_documentation_sections[ $provider_code ] ?? null;
		unset( self::$core_documentation_sections[ $provider_code ] );
		return $section;
	}

	/**
	 * Append Core's provider webhook guide and snapshot it for reserved-anchor rendering.
	 *
	 * @param array<array-key, mixed> $sections
	 * @return array<array-key, mixed>
	 */
	public function documentation_sections( array $sections, string $provider_code, string $provider_label ): array {
		if ( ! $this->enabled || null === $this->controller->provider_metadata( $provider_code ) ) {
			return $sections;
		}
		/* translators: %s: repository provider name. */
		$summary = sprintf( __( '%s webhook management', 'ran-booster' ), $provider_label );
		$section = array(
			'id'      => 'ran-booster-repository-webhook-management-guide-' . $provider_code,
			'summary' => $summary,
			'content' => fn (): null => $this->render_documentation_content( $provider_label ),
		);
		self::$core_documentation_sections[ $provider_code ] = $section;
		$sections[] = $section;

		return $sections;
	}

	public function render_documentation_content( string $provider_label ): null {
		$sections = $this->display->documentation( $provider_label );
		require __DIR__ . '/views/documentation.php';

		return null;
	}

	public function handle_admin_post(): void {
		// Set up and Validate finish, including the chained test ping, before any ran_booster_activity_recorded listener.
		$post     = $GLOBALS['_POST'] ?? null;
		$get      = $GLOBALS['_GET'] ?? null;
		$request  = is_array( $post ) ? wp_unslash( $post ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The controller verifies the operation-bound nonce before dispatch.
		$query    = is_array( $get ) ? wp_unslash( $get ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the nonce that the controller verifies before dispatch.
		$nonce    = is_string( $query['_wpnonce'] ?? null ) ? trim( $query['_wpnonce'] ) : '';
		$redirect = \RAN\Activity\ActivityStore::announce_after( fn (): string => $this->controller->handle_admin_post( $request, $nonce ) );

		wp_safe_redirect( $redirect );
		exit;
	}

	/** Answer a polling result listening for its delivery with `204` (pending), `286` (settled/expired), or `403`. */
	public function handle_delivery_status(): never {
		$get      = $GLOBALS['_GET'] ?? null;
		$query    = is_array( $get ) ? wp_unslash( $get ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The controller verifies the delivery-status nonce before reading state.
		$response = $this->delivery_status_response( $query );
		AdminHttpTransport::send_htmx_ajax_html(
			$response['status'],
			$response['html'],
			$response['headers']
		);
	}

	/**
	 * Build the HTMX delivery-polling response (`204` while pending, `286` when delivered or past the 10s deadline, `403` when refused).
	 *
	 * @param array<string, mixed> $query
	 * @return array{status: int, html: string, headers: array<string, string>}
	 */
	public function delivery_status_response( array $query, ?int $now = null ): array {
		$no_store = array( 'Cache-Control' => self::NO_STORE );
		$poll     = $this->controller->delivery_poll( $query, $now );
		if ( null === $poll ) {
			return array(
				'status'  => 403,
				'html'    => '',
				'headers' => $no_store + array( 'HX-Reswap' => 'none' ),
			);
		}
		if ( 'pending' === $poll['status'] ) {
			return array(
				'status'  => 204,
				'html'    => '',
				'headers' => $no_store,
			);
		}

		$result = $this->display->panel_result_from_context(
			$poll['provider_code'],
			$poll['provider_label'],
			$poll['repository_id'],
			$poll['return_url'],
			$poll['context']
		);
		if ( 'expired' === $poll['status'] && is_array( $result ) ) {
			unset( $result['listen'] );
		}

		$html = is_array( $result )
			? $this->render_repository_webhook_panel_model(
				array(
					'result'       => $result,
					'webhooks_url' => null,
					'secrets_url'  => $this->display->provider_settings_url( $poll['provider_code'], 'signing-secrets' ),
				),
				'result'
			)
			: '';

		if ( 'delivered' === $poll['status'] ) {
			$html .= $this->render_delivery_confirmed_oob_fragments( $poll['provider_code'], $poll['repository_id'] );
		}

		return array(
			'status'  => 286,
			'html'    => $html,
			'headers' => $no_store,
		);
	}

	/** Render OOB updates for the Push-to-Deploy card heading, state line, and sidebar summary after signed delivery confirmation. */
	private function render_delivery_confirmed_oob_fragments( string $provider_code, string $repository_id ): string {
		$record          = $this->state->find( $provider_code, $repository_id );
		$verified_at     = is_array( $record ) ? $record['last_verified_at'] : null;
		$readiness_state = $this->repository_readiness_state( $provider_code, $repository_id, true, $record );
		$badge_html      = StatusBadge::for_intent( $readiness_state['badge']['label'], $readiness_state['badge']['intent'] );
		$state_line      = WebhookDisplayModel::state_line_html( true, $verified_at );

		ob_start();
		?>
		<div id="ran-booster-repository-webhook-automation-heading" class="ran-booster-repository-publishing__heading" hx-swap-oob="outerHTML">
			<h3 id="ran-booster-repository-webhook-heading"><span class="ran-booster-inline-label"><?php AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 16 ); ?><span><?php esc_html_e( 'Push-to-Deploy', 'ran-booster' ); ?></span></span></h3>
			<?php echo $badge_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes its label. ?>
		</div>
		<?php if ( ! $readiness_state['site_blocked'] && '' !== $state_line ) { ?>
			<p class="ran-booster-repository-webhook-state" data-ran-booster-repository-webhook-state hx-swap-oob="outerHTML:[data-ran-booster-repository-webhook-state]"><?php echo wp_kses( $state_line, array( 'time' => array( 'datetime' => true ) ) ); ?></p>
		<?php } ?>
		<p class="ran-booster-package-summary__value" hx-swap-oob="innerHTML:[data-ran-booster-repository-summary] > div:nth-child(1) > .ran-booster-package-summary__value"><span class="ran-booster-inline-label ran-booster-inline-label--tight"><?php AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 14 ); ?><?php echo $badge_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes its label. ?></span></p>
		<?php if ( null !== $verified_at ) { ?>
			<p class="ran-booster-package-summary__value" hx-swap-oob="innerHTML:[data-ran-booster-repository-summary] > div:nth-child(2) > .ran-booster-package-summary__value"><time datetime="<?php echo esc_attr( $verified_at ); ?>"><?php echo esc_html( WebhookDisplayModel::format_verified_at( $verified_at ) ); ?></time></p>
		<?php } ?>
		<?php
		return (string) ob_get_clean();
	}

	/** Enqueue webhook management styles on registered provider/package screens and the delivery script on managed provider screens. */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		$query                   = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only asset routing.
		$provider_code           = is_array( $query ) && is_string( $query['tab'] ?? null ) ? trim( $query['tab'] ) : '';
		$booster_tab             = 'toplevel_page_ran-booster' === $hook_suffix
			&& is_array( $query ) && 'ran-booster' === ( $query['page'] ?? '' );
		$managed_provider_screen = $booster_tab && null !== $this->controller->provider_metadata( $provider_code );
		$provider_screen         = $managed_provider_screen
			|| ( $booster_tab && '' !== $provider_code && isset( $this->providers->metadata()[ $provider_code ] ) );
		$package_screen          = is_array( $query ) && in_array(
			$hook_suffix,
			array(
				AdminRoutes::submenu_hook( 'ran-booster-plugins' ),
				AdminRoutes::submenu_hook( 'ran-booster-themes' ),
			),
			true
		)
			&& in_array( $query['page'] ?? null, array( 'ran-booster-plugins', 'ran-booster-themes' ), true )
			&& is_string( $query['package'] ?? null ) && '' !== trim( $query['package'] ) && strlen( $query['package'] ) <= 191;
		if ( ! $provider_screen && ! $package_screen ) {
			return;
		}

		$relative_path = 'assets/ran-booster-repository-webhook-management.css';
		$style_path    = $this->plugin_path . $relative_path;
		$style_version = file_exists( $style_path ) ? (string) filemtime( $style_path ) : null;

		wp_enqueue_style(
			self::ADMIN_STYLE_HANDLE,
			$this->plugin_url . $relative_path,
			array( 'ran-booster-styles' ),
			$style_version
		);
		if ( $managed_provider_screen ) {
			$script_path = $this->plugin_path . 'assets/ran-booster-webhook-delivery.js';
			wp_enqueue_script(
				self::DELIVERY_SCRIPT_HANDLE,
				$this->plugin_url . 'assets/ran-booster-webhook-delivery.js',
				array( 'ran-booster-htmx', 'ran-booster-enhanced-mutations', 'wp-dom-ready' ),
				file_exists( $script_path ) ? (string) filemtime( $script_path ) : null,
				true
			);
		}
	}
}
