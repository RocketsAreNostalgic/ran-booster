<?php
/**
 * Projects provider credential and webhook signing-secret tables, forms, summaries, and confirmations.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\PackageConnectionEligibility;
use RAN\Secrets\CredentialAuthority;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\PackageMutationGuard;
use RAN\Secrets\SecretsFile;
use RAN\Webhook\WebhookStateStore;
use Throwable;

/**
 * Pure presentation projection for provider Credentials and Signing Secrets views.
 *
 * @internal Owned by ProviderSettingsPresenter; performs no mutations or secret reads.
 */
final readonly class ProviderProfileListPresenter {
	public function __construct(
		private ?CoreAdminInteractionFacade $interaction = null,
		private ?WebhookStateStore $webhook_state = null
	) {}

	/**
	 * Project credential and webhook-profile lists, summaries, forms, and confirmations for the provider page.
	 *
	 * @param array<string, mixed>      $data  Provider settings and normalized list state.
	 * @param array<string, mixed>|null $query Optional read-only query array for no-JS confirmation links.
	 * @return array<string, mixed>
	 */
	public function project( array $data, ?array $query = null ): array {
		$provider       = is_array( $data['provider'] ?? null ) ? $data['provider'] : array();
		$credentials    = is_array( $data['credential_profiles'] ?? null ) ? $data['credential_profiles'] : array();
		$webhooks       = is_array( $data['webhook_profiles'] ?? null ) ? $data['webhook_profiles'] : array();
		$state          = $data['provider_list_state'];
		$provider_code  = is_string( $provider['code'] ?? null ) ? $provider['code'] : '';
		$provider_label = is_string( $provider['label'] ?? null ) ? $provider['label'] : '';
		$owner_label    = is_string( $provider['owner_label'] ?? null ) && '' !== trim( $provider['owner_label'] )
			? $provider['owner_label']
			: __( 'Owner', 'ran-booster' );
		$admin_base     = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$base_url       = $admin_base . '?page=ran-booster&tab=' . rawurlencode( $provider_code );
		$provider_url   = static fn ( array $args = array() ): string => add_query_arg(
			array_map(
				static fn ( mixed $value ): string|false => false === $value ? false : rawurlencode( (string) $value ),
				$args
			),
			$base_url
		);
		$kind_labels    = array_column( is_array( $provider['credential_kinds'] ?? null ) ? $provider['credential_kinds'] : array(), 'short_label', 'code' );
		$kind_full      = array_column( is_array( $provider['credential_kinds'] ?? null ) ? $provider['credential_kinds'] : array(), 'label', 'code' );
		$scope_labels   = array_column( is_array( $provider['webhook_scopes'] ?? null ) ? $provider['webhook_scopes'] : array(), 'label', 'code' );
		$field_labels   = array();
		foreach ( is_array( $provider['credential_kinds'] ?? null ) ? $provider['credential_kinds'] : array() as $kind ) {
			foreach ( is_array( $kind['fields'] ?? null ) ? $kind['fields'] : array() as $field ) {
				if ( is_string( $field['key'] ?? null ) && is_string( $field['label'] ?? null ) ) {
					$field_labels[ $field['key'] ] = $field['label'];
				}
			}
		}
		$provider_view         = in_array( $data['provider_view'] ?? null, AdminRoutes::PROVIDER_VIEWS, true ) ? $data['provider_view'] : 'overview';
		$managed_webhooks      = ! empty( $provider['capabilities']['webhook_lifecycle'] );
		$credential_projection = $this->credential_rows( $credentials, $kind_labels, $kind_full, $field_labels, $owner_label );
		$webhook_limit         = SecretsFile::webhook_profile_limit();
		$stored_webhooks       = count( array_filter( $webhooks, static fn ( mixed $profile ): bool => is_array( $profile ) && 'constant' !== ( $profile['source'] ?? null ) ) );
		$webhook_rows          = $this->webhook_rows( $webhooks, $scope_labels, $stored_webhooks > $webhook_limit );
		$webhook_rows          = $this->with_push_repositories( $webhook_rows, $data, $managed_webhooks );
		$credential_list       = $this->filter_and_page( $credential_projection['rows'], 'credentials', $state, is_string( $data['replace_credential'] ?? null ) ? $data['replace_credential'] : '' );
		$webhook_list          = $this->filter_and_page( $webhook_rows, 'secrets', $state );
		$urls                  = $this->list_urls( $provider_url, $provider_code, $state, $credential_list, $webhook_list );
		$storage_unavailable   = ! empty( $data['secrets_storage_unavailable'] );
		$file_mods_disabled    = PackageMutationGuard::file_mods_disabled();
		$has_credentials       = ! $storage_unavailable && ! empty( $provider['credential_kinds'] );
		$provider_has_webhooks = ! empty( $provider['capabilities']['webhooks'] ) && ( ! empty( $provider['webhook_scopes'] ) || array() !== $webhook_rows );
		$summaries             = $this->profile_summaries(
			$storage_unavailable,
			$credential_projection['rows'],
			array() !== array_filter( $webhook_rows, static fn ( array $row ): bool => 'attention' === ( $row['status_key'] ?? null ) ),
			count( $webhook_rows ),
			(int) ( $data['automaticPackageCount'] ?? 0 ),
			$stored_webhooks > $webhook_limit ? $webhook_limit : 0
		);
		// A limit within one 20-row page needs no page-size control; the footer reports capacity instead.
		$urls['secrets']['pagination']['item_count_label'] = sprintf( /* translators: 1: number of saved signing secrets, 2: the Git provider's signing-secret limit. */ __( '%1$d of %2$d secrets', 'ran-booster' ), $stored_webhooks, $webhook_limit );
		$urls['secrets']['pagination']['page_size']        = $webhook_limit > 20;

		$interaction_values        = wp_json_encode(
			array(
				'ran_booster_interaction[operation]' => 'core:delete-webhook-profile',
				'ran_booster_interaction[target]'    => ProviderProfileAdminController::TARGET_KEY,
			)
		);
		$credential_return_url     = $this->list_return_url( $provider_url, 'credentials', $state, (int) $credential_list['current'] );
		$webhook_return_url        = $this->list_return_url( $provider_url, 'signing-secrets', $state, (int) $webhook_list['current'] );
		$credential_authority_held = CredentialAuthority::held();
		$eligible_replacement_ids  = array();
		if ( 'credentials' === $provider_view && ! $file_mods_disabled && $credential_authority_held ) {
			foreach ( $credential_list['rows'] as $visible_credential_row ) {
				$visible_id    = is_string( $visible_credential_row['id'] ?? null ) ? $visible_credential_row['id'] : '';
				$visible_usage = is_array( $visible_credential_row['usage'] ?? null ) ? $visible_credential_row['usage'] : array();
				if (
					'' !== $visible_id
					&& ! empty( $visible_usage['available'] )
					&& ( 0 < (int) ( $visible_usage['total'] ?? 0 ) || ! empty( $visible_credential_row['public_lookup_default'] ) )
				) {
					$eligible_replacement_ids[] = $visible_id;
				}
			}
		}
		$delete_replacement_credentials = array();
		if ( array() !== $eligible_replacement_ids ) {
			$delete_replacement_credentials = $this->other_configured_credentials( $credential_projection['rows'], '' );
			$has_distinct_replacement       = false;
			foreach ( $eligible_replacement_ids as $source_id ) {
				foreach ( $delete_replacement_credentials as $candidate ) {
					if ( $candidate['id'] !== $source_id ) {
						$has_distinct_replacement = true;
						break 2;
					}
				}
			}
			if ( ! $has_distinct_replacement ) {
				$delete_replacement_credentials = array();
			}
		}

		return array(
			'provider_view'                     => $provider_view,
			'provider_list_state'               => $state,
			'public_lookup_profile'             => is_array( $data['public_lookup_profile'] ?? null ) ? $data['public_lookup_profile'] : null,
			'webhook_setup'                     => is_array( $provider['webhook_setup'] ?? null ) ? $provider['webhook_setup'] : null,
			'storage_unavailable'               => $storage_unavailable,
			'storage_setup_on_save'             => ! empty( $data['storage_setup_on_save'] ) && ! $file_mods_disabled,
			'file_mods_disabled'                => $file_mods_disabled,
			'file_mods_disabled_cause'          => $file_mods_disabled
				? SecretsStorageSetupPresenter::file_mods_disabled_cause_sentence( $credential_authority_held )
				: null,
			'has_credential_settings'           => $has_credentials,
			'provider_has_webhook_settings'     => $provider_has_webhooks,
			'has_webhook_settings'              => ! $storage_unavailable && $provider_has_webhooks,
			'delete_replacement_credentials'    => $delete_replacement_credentials,
			'package_type_labels'               => array(
				'plugin' => __( 'Plugin', 'ran-booster' ),
				'theme'  => __( 'Theme', 'ran-booster' ),
			),
			'overview_url'                      => $provider_url(),
			'credentials_url'                   => $provider_url( array( 'view' => 'credentials' ) ),
			'credential_return_url'             => $credential_return_url,
			'credential_form'                   => $this->credential_form( $provider, $credential_projection['rows'], $data['credential_form_request'] ?? array(), $file_mods_disabled || $storage_unavailable ),
			'provider_confirm_action'           => $this->confirm_action(
				$provider_code,
				$provider_label,
				$provider_view,
				$credential_projection['rows'],
				$webhook_rows,
				$credential_return_url,
				$webhook_return_url,
				$storage_unavailable,
				$file_mods_disabled,
				$query
			),
			'add_credential_url'                => $provider_url(
				array(
					'view'           => 'credentials',
					'add_credential' => '1',
				)
			) . '#ran-booster-credential-editor',
			'secrets_url'                       => $provider_url( array( 'view' => 'signing-secrets' ) ),
			'provider_list_action_url'          => $admin_base,
			'delete_webhook_interaction_values' => is_string( $interaction_values ) ? $interaction_values : '{}',
			'credential_row_count'              => count( $credential_projection['rows'] ),
			'credential_scopes'                 => $credential_projection['scopes'],
			'webhook_row_count'                 => count( $webhook_rows ),
			'webhook_secret_limit'              => $webhook_limit,
			'webhook_at_capacity'               => $stored_webhooks >= $webhook_limit,
			'webhook_over_limit'                => $stored_webhooks > $webhook_limit,
			'webhook_owner_scope'               => isset( $scope_labels['owner'] ),
			'ready_webhook_profile_count'       => count( array_filter( $webhook_rows, static fn ( array $row ): bool => 'ready' === ( $row['status_key'] ?? null ) ) ),
			'credential_summary'                => $summaries['credential'],
			'webhook_summary'                   => $summaries['webhook'],
			'webhook_last_rejected'             => ! empty( $provider['capabilities']['webhooks'] ) && '' !== $provider_code
				? $this->webhook_last_rejected( $provider_code )
				: null,
			'credential_list'                   => $credential_list,
			'webhook_list'                      => $webhook_list,
			'webhook_rotation_notice'           => $credential_authority_held && in_array( $provider_view, array( 'signing-secrets', 'overview' ), true ) ? $this->rotation_notice( $webhook_rows, $data, $provider_code, $provider_label, $managed_webhooks ) : null,
			'credential_sort_urls'              => $urls['credentials']['sort'],
			'webhook_sort_urls'                 => $urls['secrets']['sort'],
			'credential_pagination'             => $urls['credentials']['pagination'],
			'webhook_pagination'                => $urls['secrets']['pagination'],
			'credential_management_description' => sprintf( /* translators: %s is the repository provider name. */ __( 'Manage saved credentials used for %s repository access.', 'ran-booster' ), $provider_label ),
			'secret_management_description'     => sprintf( /* translators: %s is the repository provider name. */ __( 'Manage the webhook secrets that verify %s webhook deliveries.', 'ran-booster' ), $provider_label ),
		);
	}

	/**
	 * Project the credential create/edit form state from provider metadata, saved rows, and request draft.
	 *
	 * @param array<string, mixed>       $provider Provider metadata.
	 * @param list<array<string, mixed>> $rows     Safe credential rows.
	 * @param array<string, mixed>       $request  Allowlisted form selection and native draft.
	 * @return array<string, mixed>
	 */
	public function credential_form( array $provider, array $rows, array $request, bool $file_mods_disabled = false ): array {
		$form = array(
			'open'                => false,
			'draft'               => false,
			'id'                  => '',
			'label'               => '',
			'kind'                => $provider['credential_kinds'][0]['code'] ?? '',
			'configuration'       => array(),
			'saved_kind'          => '',
			'saved_configuration' => array(),
			'expires_on'          => '',
			'provider_max'        => '',
			'self_destruct'       => false,
			'return_page'         => '',
			'return_repository'   => '',
			'return_connect'      => '',
			'return_relink'       => '',
			'field_errors'        => array(),
		);
		if ( $file_mods_disabled || ! CredentialAuthority::held() ) {
			return $form;
		}
		$form['open']              = ! empty( $request['open'] );
		$form['draft']             = ! empty( $request['draft'] );
		$form['return_page']       = is_string( $request['return_page'] ?? null ) && in_array( $request['return_page'], array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true ) ? $request['return_page'] : '';
		$form['return_repository'] = is_string( $request['return_repository'] ?? null ) && PackageConnectionEligibility::is_supported_repository( $request['return_repository'] ) ? $request['return_repository'] : '';
		$return_target_type        = 'ran-booster-themes-create' === $form['return_page'] ? 'theme' : 'plugin';
		$form['return_relink']     = '' !== $form['return_page'] && is_string( $request['return_relink'] ?? null ) && PackageConnectionEligibility::is_supported_identifier( $return_target_type, $request['return_relink'] ) ? $request['return_relink'] : '';
		$form['return_connect']    = '' !== $form['return_page'] && '' === $form['return_relink'] && is_string( $request['return_connect'] ?? null ) && PackageConnectionEligibility::is_supported_identifier( $return_target_type, $request['return_connect'] ) ? $request['return_connect'] : '';
		if ( $form['draft'] ) {
			$provider_code        = is_string( $provider['code'] ?? null ) ? $provider['code'] : '';
			$form['field_errors'] = is_array( $request['field_errors'] ?? null )
				? $request['field_errors']
				: ( '' !== $provider_code ? ProviderProfileAdminController::take_field_errors( $provider_code ) : array() );
		}
		$id = $request['id'] ?? '';
		if ( '' !== $id ) {
			$matches = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['id'] === $id && ! empty( $row['editable'] ) ) );
			if ( empty( $matches ) ) {
				$form['open'] = false;
				return $form;
			}
			$row                         = $matches[0];
			$form                        = array_merge( $form, array_intersect_key( $row, array_flip( array( 'id', 'label', 'kind', 'configuration', 'self_destruct' ) ) ) );
			$form['saved_kind']          = is_string( $row['kind'] ?? null ) ? $row['kind'] : '';
			$form['saved_configuration'] = is_array( $row['configuration'] ?? null ) ? $row['configuration'] : array();
			$form['open']                = true;
			$form['provider_max']        = $row['provider_expires_on'];
			$manual_expiry               = ! empty( $row['expiry']['manual_expires_on'] ) ? $row['expiry']['manual_expires_on'] : $row['provider_expires_on'];
			$form['expires_on']          = ! empty( $row['self_destruct'] ) && '' !== (string) ( $row['destroy_on'] ?? '' )
				? (string) $row['destroy_on']
				: $manual_expiry;
		}
		return array_replace( $form, array_intersect_key( $request, array_flip( array( 'label', 'kind', 'configuration', 'expires_on', 'self_destruct' ) ) ) );
	}

	/**
	 * Project the server-rendered target payload for an on-demand delete or swap credential modal fragment.
	 *
	 * @param list<array<string, mixed>> $credential_rows
	 * @return array{
	 *     id: string,
	 *     label: string,
	 *     usage_available: bool,
	 *     usage_total: int,
	 *     packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
	 *     replacement_options: list<array{id: string, label: string}>,
	 *     public_lookup_default: bool,
	 *     dialog_mode: 'alert'|'dialog'
	 * }|null
	 */
	public function credential_action_modal( array $credential_rows, string $modal, string $id ): ?array {
		if ( '' === $id || ! in_array( $modal, array( 'delete-access', 'swap-access' ), true ) ) {
			return null;
		}
		$row = null;
		foreach ( $credential_rows as $candidate ) {
			if ( ( $candidate['id'] ?? null ) === $id ) {
				$row = $candidate;
				break;
			}
		}
		if ( null === $row || ( 'delete-access' === $modal && empty( $row['editable'] ) ) ) {
			return null;
		}
		$usage                 = is_array( $row['usage'] ?? null ) ? $row['usage'] : array();
		$usage_available       = ! empty( $usage['available'] );
		$usage_total           = $usage_available ? (int) ( $usage['total'] ?? 0 ) : 0;
		$public_lookup_default = ! empty( $row['public_lookup_default'] );
		$replacement_options   = $this->other_configured_credentials( $credential_rows, $id );
		if ( 'swap-access' === $modal && ( ! $usage_available || array() === $replacement_options || ( 0 === $usage_total && ! $public_lookup_default ) ) ) {
			return null;
		}

		return array(
			'id'                    => $id,
			'label'                 => is_string( $row['label'] ?? null ) && '' !== $row['label'] ? $row['label'] : __( 'this credential', 'ran-booster' ),
			'usage_available'       => $usage_available,
			'usage_total'           => $usage_total,
			'packages'              => $usage_available ? $this->confirm_packages( $usage ) : array(),
			'replacement_options'   => $replacement_options,
			'public_lookup_default' => $public_lookup_default,
			'dialog_mode'           => 'delete-access' === $modal && $usage_available && 0 === $usage_total ? 'alert' : 'dialog',
		);
	}

	/**
	 * Append package type and identifier only when two or more confirmation items share a normalized display name.
	 *
	 * @param array<int|string, mixed> $packages
	 * @param array<string, string>    $package_type_labels
	 * @return array<int|string, string>
	 */
	public static function disambiguate_package_labels( array $packages, array $package_type_labels ): array {
		$labels = array();
		$keys   = array();
		$counts = array();
		foreach ( $packages as $index => $package_usage ) {
			if ( ! is_array( $package_usage ) ) {
				continue;
			}
			$identifier = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
			$raw_label  = is_string( $package_usage['display_name'] ?? null ) ? $package_usage['display_name'] : '';
			$trimmed    = preg_replace( '/^\s+|\s+$/u', '', $raw_label );
			$label      = is_string( $trimmed ) ? $trimmed : trim( $raw_label );
			if ( '' === $label ) {
				$label = $identifier;
			}
			$rendered  = html_entity_decode( esc_html( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$collapsed = preg_replace( '/\s+/u', ' ', $rendered );
			$key       = is_string( $collapsed ) ? trim( $collapsed ) : trim( $rendered );
			if ( class_exists( \Normalizer::class ) ) {
				$nfc = \Normalizer::normalize( $key, \Normalizer::FORM_C );
				if ( is_string( $nfc ) ) {
					$key = $nfc;
				}
			}
			$key              = function_exists( 'mb_strtolower' ) ? mb_strtolower( $key, 'UTF-8' ) : strtolower( $key );
			$labels[ $index ] = $label;
			$keys[ $index ]   = $key;
			$counts[ $key ]   = ( $counts[ $key ] ?? 0 ) + 1;
		}
		foreach ( $packages as $index => $package_usage ) {
			if ( ! is_array( $package_usage ) || ! isset( $keys[ $index ], $labels[ $index ] ) ) {
				continue;
			}
			$identifier = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
			if ( 1 >= $counts[ $keys[ $index ] ] || '' === $identifier ) {
				continue;
			}
			$type             = is_string( $package_usage['type'] ?? null ) ? trim( $package_usage['type'] ) : '';
			$type_label       = $package_type_labels[ $type ] ?? ucfirst( $type );
			$labels[ $index ] = '' !== $type_label
				? sprintf(
					/* translators: 1: package display name, 2: package type label (e.g. Plugin or Theme), 3: package identifier. */
					__( '%1$s (%2$s: %3$s)', 'ran-booster' ),
					$labels[ $index ],
					$type_label,
					$identifier
				)
				: $labels[ $index ] . ' (' . $identifier . ')';
		}

		return $labels;
	}

	/**
	 * Print the disambiguated connected-package list shared by delete/swap modals and no-JS confirmation views.
	 *
	 * @param array<int|string, mixed> $packages
	 * @param array<string, string>    $package_type_labels
	 */
	public static function print_confirm_package_list( array $packages, array $package_type_labels ): void {
		$package_labels = self::disambiguate_package_labels( $packages, $package_type_labels );
		?>
		<ul class="ran-booster-delete-credential-package-list">
			<?php foreach ( $packages as $package_index => $package_usage ) { ?>
				<?php
				if ( ! is_array( $package_usage ) ) {
					continue;
				}
				$identifier    = is_string( $package_usage['identifier'] ?? null ) ? $package_usage['identifier'] : '';
				$package_label = $package_labels[ $package_index ] ?? $identifier;
				$edit_url      = is_string( $package_usage['edit_url'] ?? null ) ? $package_usage['edit_url'] : null;
				?>
				<li class="ran-booster-delete-credential-package-list__item">
					<?php if ( null !== $edit_url ) { ?>
						<a class="ran-booster-delete-credential-package-link" href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $package_label ); ?></a>
					<?php } else { ?>
						<span class="ran-booster-delete-credential-package-link ran-booster-delete-credential-package-link--unavailable"><?php echo esc_html( $package_label ); ?><?php echo empty( $package_usage['installed'] ) ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
					<?php } ?>
				</li>
			<?php } ?>
		</ul>
		<?php
	}

	/**
	 * Shared server-rendered no-JS confirmation projection for credential deletes, consumer swaps, and webhook-secret deletes.
	 *
	 * @param list<array<string, mixed>> $credential_rows
	 * @param list<array<string, mixed>> $webhook_rows
	 * @param array<string, mixed>|null  $query Optional query parameters; falls back to $_GET when omitted.
	 * @return array{
	 *     kind: string,
	 *     heading: string,
	 *     descriptions: list<string>,
	 *     packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
	 *     replacement_options?: list<array{id: string, label: string}>,
	 *     replacement_error?: string,
	 *     replacement_label?: string,
	 *     replacement_help?: string,
	 *     transfer_public_lookup?: array{label: string, help: string, checked: bool, error?: string},
	 *     confirm_intent?: 'danger'|'primary',
	 *     can_confirm: bool,
	 *     confirm_label: string,
	 *     cancel_url: string,
	 *     form_action: string,
	 *     nonce_action: ?string,
	 *     hidden_fields: array<string, string>
	 * }|null
	 */
	public function confirm_action(
		string $provider_code,
		string $provider_label,
		string $provider_view,
		array $credential_rows,
		array $webhook_rows,
		string $credential_return_url,
		string $webhook_return_url,
		bool $storage_unavailable,
		bool $file_mods_disabled,
		?array $query = null
	): ?array {
		$pending = '' !== $provider_code ? ProviderProfileAdminController::take_pending_confirm( $provider_code ) : null;
		if ( $storage_unavailable || $file_mods_disabled || ! CredentialAuthority::held() ) {
			return null;
		}
		$kind       = $pending['kind'] ?? '';
		$id         = $pending['id'] ?? '';
		$view_kinds = array(
			'delete-credential'     => 'credentials',
			'swap-credential'       => 'credentials',
			'delete-webhook-secret' => 'signing-secrets',
		);
		if ( '' === $kind || '' === $id ) {
			$source    = $query ?? ( is_array( $GLOBALS['_GET'] ?? null ) ? $GLOBALS['_GET'] : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only confirmation prompt; destructive POST requires a nonce.
			$unslashed = wp_unslash( $source );
			$requested = is_string( $unslashed['ran_booster_confirm'] ?? null ) ? sanitize_key( $unslashed['ran_booster_confirm'] ) : '';
			$target_id = is_string( $unslashed['confirm_id'] ?? null ) ? trim( $unslashed['confirm_id'] ) : '';
			if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $target_id ) || ( $view_kinds[ $requested ] ?? null ) !== $provider_view ) {
				return null;
			}
			$kind = $requested;
			$id   = $target_id;
		}

		if ( 'delete-credential' === $kind || 'swap-credential' === $kind ) {
			$is_swap = 'swap-credential' === $kind;
			$matches = array_values(
				array_filter(
					$credential_rows,
					static fn ( array $row ): bool => ( $row['id'] ?? null ) === $id && ( $is_swap || ! empty( $row['editable'] ) )
				)
			);
			if ( array() === $matches ) {
				return null;
			}
			$row                 = $matches[0];
			$label               = is_string( $row['label'] ?? null ) && '' !== $row['label'] ? $row['label'] : __( 'this credential', 'ran-booster' );
			$quoted_label        = sprintf( /* translators: %s: credential label. */ __( '“%s”', 'ran-booster' ), $label );
			$usage               = is_array( $row['usage'] ?? null ) ? $row['usage'] : array();
			$usage_available     = ! empty( $usage['available'] );
			$usage_total         = $usage_available ? max( 0, (int) ( $usage['total'] ?? 0 ) ) : -1;
			$in_use              = $usage_available && $usage_total > 0;
			$holds_public_lookup = ! empty( $row['public_lookup_default'] );
			$other_credentials   = $this->other_configured_credentials( $credential_rows, $id );
			if ( $is_swap && ( array() === $other_credentials || ( $usage_available && ! $in_use && ! $holds_public_lookup ) ) ) {
				return null;
			}
			$field_errors        = null !== $pending && '' !== $provider_code
				? ProviderProfileAdminController::take_field_errors( $provider_code )
				: array();
			$replacement_error   = $field_errors['replacement_id'] ?? '';
			$replacement_options = $is_swap
				? $other_credentials
				: ( $in_use
					? array_merge(
						array(
							array(
								'id'    => CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT,
								'label' => __( 'Default / public repository', 'ran-booster' ),
							),
						),
						$other_credentials
					)
					: array() );
			$descriptions        = array(
				$is_swap
					? ( $in_use
						? sprintf( /* translators: 1: credential label. */ __( 'Swap connected packages from %1$s to another credential. %1$s stays saved so you can verify access before removing it.', 'ran-booster' ), $quoted_label )
						: sprintf( /* translators: 1: provider label, 2: credential label. */ __( 'Transfer %1$s default public repository lookup from %2$s to another saved credential. %2$s stays saved until you remove it.', 'ran-booster' ), $provider_label, $quoted_label ) )
					: sprintf( /* translators: 1: credential label. */ __( 'You are about to delete %1$s from this site. This removes its saved secret and cannot be undone.', 'ran-booster' ), $quoted_label ),
			);
			if ( ! $usage_available ) {
				$descriptions[] = $is_swap
					? __( 'Booster could not verify which managed packages use this credential. Swapping consumers is disabled until usage can be verified.', 'ran-booster' )
					: __( 'Booster could not verify whether any managed package uses this credential. Deleting it is disabled until usage can be verified.', 'ran-booster' );
			} elseif ( $in_use ) {
				$descriptions[] = sprintf(
					/* translators: %d: number of managed packages using this credential. */
					_n( 'This credential is used by %d managed package.', 'This credential is used by %d managed packages.', $usage_total, 'ran-booster' ),
					$usage_total
				);
			} elseif ( ! $is_swap ) {
				$descriptions[] = __( 'Booster has verified that no managed package currently uses this credential.', 'ran-booster' );
			}
			$action_name      = $is_swap ? 'swap-access-profile' : 'delete-access-profile';
			$hidden_fields    = array(
				'ran_booster[action]'    => $action_name,
				'ran_booster[provider]'  => $provider_code,
				'ran_booster[id]'        => $id,
				'ran_booster[confirmed]' => '1',
			);
			$transfer_control = null;
			if ( $holds_public_lookup ) {
				if ( $in_use && ( $is_swap || array() !== $other_credentials ) ) {
					$transfer_control = array(
						'label'   => __( 'Transfer default public repository lookup to the replacement credential', 'ran-booster' ),
						'help'    => sprintf(
							$is_swap
								/* translators: 1: provider label. */
								? __( 'Uncheck to keep %1$s public lookup assigned to the current credential.', 'ran-booster' )
								/* translators: 1: provider label. */
								: __( 'Applies when you choose another saved credential above. Uncheck or choose Default / public repository to return %1$s public lookup to Anonymous.', 'ran-booster' ),
							$provider_label
						),
						'checked' => true,
					);
					if ( $is_swap && '' !== ( $field_errors['transfer_public_lookup'] ?? '' ) ) {
						$transfer_control['error'] = $field_errors['transfer_public_lookup'];
					}
				} elseif ( $is_swap ) {
					$hidden_fields['ran_booster[transfer_public_lookup]'] = '1';
				} else {
					$descriptions[] = sprintf(
						/* translators: 1: provider label. */
						__( 'This credential is the default for public repository lookup. Deleting it returns %1$s public lookup to Anonymous and the Git provider’s public API limits.', 'ran-booster' ),
						$provider_label
					);
				}
			}
			$result = array(
				'kind'                => $kind,
				'heading'             => sprintf(
					/* translators: %s: item label. */
					$is_swap ? __( 'Swap consumers for %s', 'ran-booster' ) : __( 'Delete %s?', 'ran-booster' ),
					$label
				),
				'descriptions'        => $descriptions,
				'packages'            => $in_use ? $this->confirm_packages( $usage ) : array(),
				'replacement_options' => $replacement_options,
				'replacement_error'   => $replacement_error,
				'can_confirm'         => $usage_available,
				'confirm_label'       => $is_swap ? __( 'Swap consumers', 'ran-booster' ) : __( 'Delete', 'ran-booster' ),
				'cancel_url'          => $credential_return_url,
				'form_action'         => $credential_return_url,
				'nonce_action'        => ProviderProfileAdminController::nonce_action( $action_name, $provider_code, $id ),
				'hidden_fields'       => $hidden_fields,
			);
			if ( $is_swap ) {
				$result['replacement_label'] = __( 'Target credential (required)', 'ran-booster' );
				$result['replacement_help']  = $in_use
					? __( 'All connected packages will switch to this selection. The current credential will remain saved.', 'ran-booster' )
					: __( 'Default public repository lookup will switch to this credential. The current credential will remain saved.', 'ran-booster' );
				$result['confirm_intent']    = 'primary';
			} elseif ( $in_use ) {
				$result['replacement_help'] = __( 'All connected packages will switch to this selection before the deleted credential is removed. Choosing Default / public repository leaves private packages without an explicit credential; they will not authenticate unless a deployment constant covers them.', 'ran-booster' );
			}
			if ( null !== $transfer_control ) {
				$result['transfer_public_lookup'] = $transfer_control;
			}

			return $result;
		}

		if ( 'delete-webhook-secret' === $kind ) {
			$matches = array_values( array_filter( $webhook_rows, static fn ( array $row ): bool => ( $row['id'] ?? null ) === $id && ! empty( $row['editable'] ) ) );
			if ( array() === $matches ) {
				return null;
			}
			$row   = $matches[0];
			$label = is_string( $row['label'] ?? null ) && '' !== $row['label'] ? $row['label'] : __( 'this webhook secret', 'ran-booster' );

			return array(
				'kind'          => 'delete-webhook-secret',
				/* translators: %s: item label. */
				'heading'       => sprintf( __( 'Delete %s?', 'ran-booster' ), $label ),
				'descriptions'  => array( (string) ( $row['delete_confirmation'] ?? __( 'Remove this local secret? Remote Git provider webhooks will not be removed.', 'ran-booster' ) ) ),
				'packages'      => array(),
				'can_confirm'   => true,
				'confirm_label' => __( 'Delete', 'ran-booster' ),
				'cancel_url'    => $webhook_return_url,
				'form_action'   => $webhook_return_url,
				'nonce_action'  => ProviderProfileAdminController::nonce_action( 'delete-webhook-profile', $provider_code, $id ),
				'hidden_fields' => array(
					'ran_booster[action]'    => 'delete-webhook-profile',
					'ran_booster[provider]'  => $provider_code,
					'ran_booster[id]'        => $id,
					'ran_booster[confirmed]' => '1',
				),
			);
		}

		return null;
	}

	/**
	 * @param callable(array<string,mixed>):string $provider_url
	 * @param array<string,mixed>                  $state
	 */
	private function list_return_url( callable $provider_url, string $view, array $state, int $current_page ): string {
		return $provider_url(
			$this->view_query_params(
				$view,
				$state,
				array(
					'per_page' => $state['per_page'],
					'paged'    => $current_page > 1 ? $current_page : '',
				),
				true
			)
		);
	}

	/**
	 * Build filtered non-empty list query parameters for a provider view.
	 *
	 * @param array<string, mixed> $state
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function view_query_params( string $view, array $state, array $extra = array(), bool $scoped_filters = false ): array {
		return array_filter(
			array(
				'view'    => $view,
				's'       => $state['search'],
				'kind'    => ! $scoped_filters || 'credentials' === $view ? $state['kind'] : '',
				'scope'   => $state['scope'],
				'status'  => ! $scoped_filters || 'signing-secrets' === $view ? $state['status'] : '',
				'orderby' => $state['orderby'],
				'order'   => $state['order'],
			) + $extra,
			static fn ( mixed $value ): bool => '' !== $value
		);
	}

	/**
	 * Collect configured credentials other than $exclude_id for delete/swap replacement selects.
	 *
	 * @param list<array<string, mixed>> $credential_rows
	 * @return list<array{id: string, label: string}>
	 */
	private function other_configured_credentials( array $credential_rows, string $exclude_id ): array {
		$options = array();
		foreach ( $credential_rows as $candidate ) {
			$candidate_id = is_string( $candidate['id'] ?? null ) ? $candidate['id'] : '';
			if ( '' === $candidate_id || $candidate_id === $exclude_id || empty( $candidate['configured'] ) ) {
				continue;
			}
			$options[] = array(
				'id'    => $candidate_id,
				'label' => is_string( $candidate['label'] ?? null ) && '' !== trim( $candidate['label'] )
					? $candidate['label']
					: $candidate_id,
			);
		}

		return $options;
	}

	/**
	 * Normalize display-safe connected package entries for server-rendered confirmation screens and expiry summaries.
	 *
	 * @param array<string, mixed> $usage
	 * @return list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>
	 */
	private function confirm_packages( array $usage, bool $require_type = false ): array {
		$packages = array();
		if ( ! is_array( $usage['packages'] ?? null ) ) {
			return $packages;
		}
		foreach ( $usage['packages'] as $package ) {
			if ( ! is_array( $package ) || ! is_string( $package['identifier'] ?? null ) || ( $require_type && ! is_string( $package['type'] ?? null ) ) ) {
				continue;
			}
			$display_name = is_string( $package['display_name'] ?? null ) && '' !== trim( $package['display_name'] )
				? trim( $package['display_name'] )
				: $package['identifier'];
			$packages[]   = array(
				'type'         => is_string( $package['type'] ?? null ) ? $package['type'] : 'plugin',
				'identifier'   => $package['identifier'],
				'display_name' => $display_name,
				'installed'    => ! empty( $package['installed'] ),
				'edit_url'     => is_string( $package['edit_url'] ?? null ) ? $package['edit_url'] : null,
			);
		}

		return $packages;
	}

	private function usage_label( bool $available, int $total ): string {
		return $available
			? sprintf( /* translators: %d: number of packages using the credential. */ _nx( '%d package', '%d packages', $total, 'Packages using a credential', 'ran-booster' ), $total )
			: /* translators: Label shown when package usage cannot be determined. */ __( 'Usage unavailable', 'ran-booster' );
	}

	/** @return list<mixed>|null */
	private function available_readiness_repositories( mixed $readiness ): ?array {
		if ( ! is_array( $readiness ) || ! is_array( $readiness['repositories'] ?? null ) ) {
			return null;
		}
		$reasons = is_array( $readiness['site']['reason_codes'] ?? null ) ? $readiness['site']['reason_codes'] : array();

		return array() === array_intersect( $reasons, array( 'database_unavailable', 'managed_packages_unavailable' ) )
			? array_values( $readiness['repositories'] )
			: null;
	}

	/**
	 * @param array<array-key, mixed> $profiles     Profile entries; non-array entries are skipped.
	 * @param array<string,string>    $kind_labels  Short credential kind labels shown in the table.
	 * @param array<string,string>    $kind_full    Full credential kind names that the table search still matches.
	 * @param array<string,string>    $field_labels
	 * @return array{rows:list<array<string,mixed>>,scopes:array<string,string>}
	 */
	private function credential_rows( array $profiles, array $kind_labels, array $kind_full, array $field_labels, string $owner_label ): array {
		$rows   = array();
		$scopes = array();
		foreach ( $profiles as $profile_index => $profile ) {
			if ( ! is_array( $profile ) ) {
				continue;
			}
			$configuration = is_array( $profile['configuration'] ?? null ) ? $profile['configuration'] : array();
			$summary       = array();
			$scope_value   = '';
			foreach ( $configuration as $key => $value ) {
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				$summary[] = ( $field_labels[ $key ] ?? ucfirst( (string) $key ) ) . ': ' . $value;
				if ( '' === $scope_value && in_array( $key, array( 'owner', 'workspace' ), true ) ) {
					$scope_value = $value;
				}
			}
			$scope_key            = '' === $scope_value ? 'account' : sanitize_key( $scope_value );
			$scope_label          = '' === $scope_value ? __( 'Account', 'ran-booster' ) : $owner_label . ' · ' . $scope_value;
			$scopes[ $scope_key ] = $scope_label;
			$usage                = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array(
				'available' => false,
				'total'     => null,
				'packages'  => array(),
			);
			$usage_total          = ! empty( $usage['available'] ) ? (int) ( $usage['total'] ?? 0 ) : -1;
			$usage_label          = $this->usage_label( ! empty( $usage['available'] ), $usage_total );
			$health_label         = ! empty( $profile['configured'] )
				? (string) ( $profile['expiry_status']['badge_label'] ?? __( 'Stored · Validity checked on use', 'ran-booster' ) )
				: __( 'Not configured', 'ran-booster' );
			$status_key           = ! empty( $profile['configured'] )
				&& ! in_array( $profile['expiry_status']['badge_tone'] ?? '', array( 'error', 'warning' ), true ) ? 'ready' : 'attention';
			$id                   = is_string( $profile['id'] ?? null ) ? $profile['id'] : '';
			$kind                 = is_string( $profile['kind'] ?? null ) ? $profile['kind'] : '';
			$label                = is_string( $profile['label'] ?? null ) ? $profile['label'] : '';
			$rows[]               = $profile + array(
				'profile_index'       => $profile_index,
				'provider_expires_on' => is_string( $profile['expiry']['provider_expires_at'] ?? null ) ? substr( $profile['expiry']['provider_expires_at'], 0, 10 ) : '',
				'kind_label'          => $kind_labels[ $kind ] ?? $kind,
				'configuration_label' => implode( ' · ', $summary ),
				'scope_key'           => $scope_key,
				'scope_label'         => $scope_label,
				'usage_total'         => $usage_total,
				'usage_label'         => $usage_label,
				'health_label'        => $health_label,
				'status_key'          => $status_key,
				'search_value'        => strtolower( implode( ' ', array_merge( array( $id, $label, $kind_labels[ $kind ] ?? $kind, $kind_full[ $kind ] ?? $kind, $scope_label, $health_label ), array_values( array_filter( $configuration, 'is_string' ) ) ) ) ),
			);
		}

		return array(
			'rows'   => $rows,
			'scopes' => $scopes,
		);
	}

	/**
	 * @param array<array-key, mixed> $profiles     Profile entries; non-array entries are skipped.
	 * @param array<string,string>    $scope_labels
	 * @param bool                    $refused      Saved secrets exceed the limit, so intake refuses every delivery and no secret is ready.
	 * @return list<array<string,mixed>>
	 */
	private function webhook_rows( array $profiles, array $scope_labels, bool $refused ): array {
		$rows = array();
		foreach ( $profiles as $profile ) {
			if ( ! is_array( $profile ) ) {
				continue;
			}
			$usage               = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array(
				'available'    => false,
				'total'        => null,
				'repositories' => array(),
			);
			$usage_total         = ! empty( $usage['available'] ) ? (int) ( $usage['total'] ?? 0 ) : -1;
			$usage_label         = $this->usage_label( ! empty( $usage['available'] ), $usage_total );
			$id                  = is_string( $profile['id'] ?? null ) ? $profile['id'] : '';
			$scope               = is_string( $profile['scope'] ?? null ) ? $profile['scope'] : '';
			$label               = is_string( $profile['label'] ?? null ) ? $profile['label'] : '';
			$target              = is_string( $profile['target'] ?? null ) ? $profile['target'] : '';
			$health              = $refused ? __( 'Deliveries refused: over the secret limit', 'ran-booster' ) : ( ! empty( $profile['configured'] ) ? __( 'Saved · Remote delivery not verified by Core', 'ran-booster' ) : __( 'Local secret not configured', 'ran-booster' ) );
			$delete_confirmation = ! empty( $usage['available'] ) && 0 < $usage_total
				? sprintf( /* translators: %d is the number of managed packages that use the local secret. */ _n( 'Remove this local secret? %d managed package may be affected. Remote Git provider webhooks will not be removed.', 'Remove this local secret? %d managed packages may be affected. Remote Git provider webhooks will not be removed.', $usage_total, 'ran-booster' ), $usage_total )
				: __( 'Remove this local secret? Remote Git provider webhooks will not be removed.', 'ran-booster' );
			$rows[]              = $profile + array(
				/* translators: %s: a Push-to-Deploy scope the Git provider no longer offers. */
				'scope_label'                => $scope_labels[ $scope ] ?? sprintf( __( '%s (no longer offered)', 'ran-booster' ), ucfirst( $scope ) ),
				'usage_total'                => $usage_total,
				'usage_label'                => $usage_label,
				'health_label'               => $health,
				'delete_confirmation'        => $delete_confirmation,
				'delete_confirmation_title'  => __( 'Delete webhook secret', 'ran-booster' ),
				'delete_confirmation_action' => __( 'Delete', 'ran-booster' ),
				'status_key'                 => ! $refused && ! empty( $profile['configured'] ) && ! empty( $usage['available'] ) && empty( $profile['retired'] ) ? 'ready' : 'attention',
				'search_value'               => strtolower( implode( ' ', array( $id, $label, $scope, $target, $usage_label, $health ) ) ),
			);
		}

		return $rows;
	}

	/**
	 * Give each secret the Branch repositories whose pushes it may sign (#1454)
	 * and mark any configured secret covering no Branch repository as unused (#1508).
	 *
	 * @param list<array<string,mixed>> $rows
	 * @param array<string,mixed>       $data
	 * @return list<array<string,mixed>>
	 */
	private function with_push_repositories( array $rows, array $data, bool $managed ): array {
		$readiness_projection   = $data['webhook_assistance_readiness'] ?? null;
		$available_repositories = $this->available_readiness_repositories( $readiness_projection );
		$coverage_available     = null !== $available_repositories;
		$readiness              = $available_repositories ?? array();
		$live                   = array();
		foreach ( is_array( $data['repository_table_rows'] ?? null ) ? $data['repository_table_rows'] : array() as $repository ) {
			if ( is_array( $repository ) && is_string( $repository['detail_url'] ?? null ) && '' !== $repository['detail_url'] && empty( $repository['historical'] ) ) {
				$live[ WebhookReadiness::repository_key( (string) ( $repository['repository'] ?? '' ) ) ][] = $repository;
			}
		}
		$default_card   = $managed ? 'ran-booster-repository-webhook-automation-heading' : 'ran-booster-repository-webhook-heading';
		$not_used_token = strtolower( __( 'Not used', 'ran-booster' ) );
		foreach ( $rows as $index => $row ) {
			$covered                             = $coverage_available ? WebhookReadiness::covered_repositories( $readiness, $row ) : array();
			$rows[ $index ]['push_repositories'] = array_map(
				static function ( array $covered_repository ) use ( $live, $default_card ): array {
					$matches = $live[ WebhookReadiness::repository_key( $covered_repository['repository'] ) ] ?? array();
					$match   = 1 === count( $matches ) && null !== $covered_repository['repository_id'] && ( $matches[0]['repository_id'] ?? null ) === $covered_repository['repository_id'] ? $matches[0] : null;
					// An incomplete package inventory replaces the Push-to-Deploy card with its own panel.
					$card = 0 < (int) ( $match['package_summaries_omitted'] ?? 0 ) ? 'ran-booster-repository-incomplete-inventory-heading' : $default_card;

					return array(
						'repository' => $covered_repository['repository'],
						'url'        => null === $match ? null : $match['detail_url'] . '#' . $card,
					);
				},
				$covered
			);
			$usage_available                     = is_array( $row['usage'] ?? null ) && ! empty( $row['usage']['available'] );
			$not_used                            = ! empty( $row['configured'] ) && (
				$coverage_available
					? array() === $covered
					: ( null === $readiness_projection && $usage_available && 0 === (int) ( $row['usage']['total'] ?? 0 ) )
			);
			$rows[ $index ]['not_used']          = $not_used;
			if ( $not_used ) {
				$rows[ $index ]['search_value'] = trim( (string) ( $rows[ $index ]['search_value'] ?? '' ) . ' ' . $not_used_token );
			}
		}

		return $rows;
	}

	/**
	 * The follow-up notice for a secret whose value this user just changed, named by signed query arguments.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @param array<string,mixed>       $data
	 * @return array{sections:list<array{message:string, repositories:list<array{repository:string, url:?string}>}>}|null
	 */
	private function rotation_notice( array $rows, array $data, string $provider_code, string $provider_label, bool $managed ): ?array {
		if ( ! CredentialAuthority::held() ) {
			return null;
		}
		$rotated = ( null !== $this->interaction ? $this->interaction->verified_rotated_webhook( $provider_code ) : null ) ?? '';
		$row     = array_values( array_filter( $rows, static fn ( array $row ): bool => '' !== $rotated && ( $row['id'] ?? null ) === $rotated ) )[0] ?? null;
		if ( null === $row ) {
			return null;
		}
		$readiness_repositories = $this->available_readiness_repositories( $data['webhook_assistance_readiness'] ?? null );
		if ( null === $readiness_repositories ) {
			return array(
				'sections' => array(
					array(
						'message'      => __( 'Booster could not list the repositories that use this secret. Pushes signed with the old value are rejected until each repository is updated.', 'ran-booster' ),
						'repositories' => array(),
					),
				),
			);
		}
		$links = array();
		foreach ( is_array( $row['push_repositories'] ?? null ) ? $row['push_repositories'] : array() as $repository ) {
			if ( is_array( $repository ) && is_string( $repository['repository'] ?? null ) ) {
				$links[ WebhookReadiness::repository_key( $repository['repository'] ) ] = is_string( $repository['url'] ?? null ) ? $repository['url'] : null;
			}
		}
		$definite = array();
		$possible = array();
		foreach ( $readiness_repositories as $entry ) {
			if ( ! is_array( $entry ) || array() === WebhookReadiness::covered_repositories( array( $entry ), $row ) ) {
				continue;
			}
			$repository_name = (string) ( $entry['repository'] ?? '' );
			$item            = array(
				'repository' => $repository_name,
				'url'        => $links[ WebhookReadiness::repository_key( $repository_name ) ] ?? null,
			);
			$other_secrets   = array();
			foreach ( $rows as $candidate ) {
				$candidate_id = is_string( $candidate['id'] ?? null ) ? $candidate['id'] : '';
				if ( '' === $candidate_id || hash_equals( $rotated, $candidate_id ) ) {
					continue;
				}
				if ( array() !== WebhookReadiness::covered_repositories( array( $entry ), $candidate ) ) {
					$other_secrets[] = $candidate_id;
				}
			}
			$verified_secret = is_string( $entry['last_verified_secret_id'] ?? null ) && '' !== $entry['last_verified_secret_id']
				? $entry['last_verified_secret_id']
				: null;
			if ( array() === $other_secrets || ( null !== $verified_secret && hash_equals( $rotated, $verified_secret ) ) ) {
				$definite[] = $item;
			} elseif ( null === $verified_secret || ! in_array( $verified_secret, $other_secrets, true ) ) {
				$possible[] = $item;
			}
		}

		$sections = array();
		if ( array() !== $definite ) {
			$definite_count = count( $definite );
			$sections[]     = array(
				'message'      => $managed
					? _n( 'Open Push-to-Deploy on this repository and run Set up. Pushes signed with the old value are rejected until its webhook is updated.', 'Open Push-to-Deploy on these repositories and run Set up. Pushes signed with the old value are rejected until their webhooks are updated.', $definite_count, 'ran-booster' )
					/* translators: %s: Git provider name. */
					: sprintf( _n( 'Update the webhook secret on %s for this repository. Pushes signed with the old value are rejected until its webhook is updated.', 'Update the webhook secret on %s for these repositories. Pushes signed with the old value are rejected until their webhooks are updated.', $definite_count, 'ran-booster' ), $provider_label ),
				'repositories' => $definite,
			);
		}
		if ( array() !== $possible ) {
			$possible_count = count( $possible );
			$sections[]     = array(
				'message'      => $managed
					? _n( 'Check Push-to-Deploy on this repository and run Set up if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.', 'Check Push-to-Deploy on these repositories and run Set up if their webhooks use this secret. Pushes signed with the old value are rejected until they are updated.', $possible_count, 'ran-booster' )
					/* translators: %s: Git provider name. */
					: sprintf( _n( 'Update the webhook secret on %s for this repository if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.', 'Update the webhook secret on %s for these repositories if their webhooks use this secret. Pushes signed with the old value are rejected until they are updated.', $possible_count, 'ran-booster' ), $provider_label ),
				'repositories' => $possible,
			);
		}

		return array() === $sections ? null : array( 'sections' => $sections );
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @param array<string,mixed>       $state
	 * @return array{rows:list<array<string,mixed>>,total:int,pages:int,current:int}
	 */
	private function filter_and_page( array $rows, string $view, array $state, string $replacement_credential = '' ): array {
		$search   = strtolower( trim( (string) $state['search'] ) );
		$rows     = array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $state, $search, $view ): bool {
					if ( '' !== $search && ! str_contains( (string) ( $row['search_value'] ?? '' ), $search ) ) {
						return false;
					}
					if ( 'credentials' === $view ) {
						return ( '' === $state['kind'] || ( $row['kind'] ?? null ) === $state['kind'] )
						&& ( '' === $state['scope'] || ( $row['scope_key'] ?? null ) === $state['scope'] );
					}

					$matches_status = '' === $state['status']
						|| ( 'not_used' === $state['status']
							? ! empty( $row['not_used'] )
							: ( $row['status_key'] ?? null ) === $state['status'] );

					return ( '' === $state['scope'] || ( $row['scope'] ?? null ) === $state['scope'] )
						&& $matches_status;
				}
			)
		);
		$sort_key = match ( $state['orderby'] ) {
			'kind' => 'kind_label', 'scope' => 'scope_label', 'usage' => 'usage_total', 'health' => 'health_label', default => 'label' };
		usort(
			$rows,
			static function ( array $left, array $right ) use ( $state, $sort_key ): int {
				$left_value  = $left[ $sort_key ] ?? '';
				$right_value = $right[ $sort_key ] ?? '';
				$comparison  = is_int( $left_value ) && is_int( $right_value ) ? $left_value <=> $right_value : strnatcasecmp( (string) $left_value, (string) $right_value );

				return 'desc' === $state['order'] ? -$comparison : $comparison;
			}
		);
		$total   = count( $rows );
		$pages   = max( 1, (int) ceil( $total / (int) $state['per_page'] ) );
		$current = min( (int) $state['paged'], $pages );
		foreach ( $rows as $index => $row ) {
			if ( 'credentials' === $view && ( $row['id'] ?? null ) === $replacement_credential && ! empty( $row['editable'] ) ) {
				$current = intdiv( $index, (int) $state['per_page'] ) + 1;
				break;
			}
		}

		return array(
			'rows'    => array_slice( $rows, ( $current - 1 ) * (int) $state['per_page'], (int) $state['per_page'] ),
			'total'   => $total,
			'pages'   => $pages,
			'current' => $current,
		);
	}

	/**
	 * @param list<array<string,mixed>> $credential_rows
	 * @param int                       $exceeded_limit The signing-secret limit when saved secrets exceed it, so intake refuses every delivery; 0 otherwise.
	 * @return array{
	 *   credential: array{
	 *     tone: string,
	 *     status: string,
	 *     heading: string,
	 *     description: string,
	 *     description_html?: string,
	 *     affected_packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
	 *     affected_packages_omitted: int
	 *   },
	 *   webhook: array{tone: string, status: string, heading: string, description: string, description_html?: string}
	 * }
	 */
	public function profile_summaries( bool $storage_unavailable, array $credential_rows, bool $webhook_attention, int $webhook_count, int $automatic_count, int $exceeded_limit = 0 ): array {
		$webhook_problem = $storage_unavailable || 0 < $exceeded_limit || $webhook_attention || ( 0 === $webhook_count && 0 < $automatic_count );
		$storage_url     = $storage_unavailable ? WebhookDisplayModel::storage_settings_url() : null;
		/* translators: 1: opening link tag to Secure credential storage; 2: closing link tag. */
		$webhook_storage_sentence = __( 'Restore %1$sencrypted credential storage%2$s before Push-to-Deploy can verify signed deliveries.', 'ran-booster' );
		$webhook_summary          = array(
			'tone'        => $webhook_problem ? 'attention' : ( 0 < $webhook_count ? 'ready' : 'pending' ),
			'status'      => $webhook_problem ? __( 'Needs attention', 'ran-booster' ) : ( 0 === $webhook_count ? __( 'No secret saved', 'ran-booster' ) : __( 'Ready locally', 'ran-booster' ) ),
			'heading'     => __( 'Webhook secrets', 'ran-booster' ),
			'description' => $storage_unavailable ? WebhookDisplayModel::link_sentence( $webhook_storage_sentence, null, false ) : ( 0 < $exceeded_limit ? sprintf( /* translators: %d: the Git provider's webhook-secret limit. */ __( 'Signed deliveries are refused while more than %d secrets are saved. Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', 'ran-booster' ), $exceeded_limit ) : ( $webhook_attention ? __( 'Review saved webhook secrets whose configuration or managed-package usage could not be confirmed.', 'ran-booster' ) : ( 0 === $webhook_count ? ( 0 < $automatic_count ? __( 'Automatic branch deployments require a webhook secret before Git provider webhooks can be used safely.', 'ran-booster' ) : __( 'Add a webhook secret before configuring a Git provider webhook.', 'ran-booster' ) ) : sprintf( /* translators: %d is the number of local secrets that can verify signed deliveries. */ _n( '%d local secret can verify signed deliveries. It does not prove a remote webhook exists.', '%d local secrets can verify signed deliveries. They do not prove a remote webhook exists.', $webhook_count, 'ran-booster' ), $webhook_count ) ) ) ),
		);
		if ( $storage_unavailable ) {
			$webhook_summary['description_html'] = WebhookDisplayModel::link_sentence( $webhook_storage_sentence, $storage_url, true, false );
		}

		return array(
			'credential' => $this->credential_expiry_summary( $storage_unavailable, $credential_rows, $storage_url ),
			'webhook'    => $webhook_summary,
		);
	}

	/**
	 * Build the Repository access summary from existing expiry observations and
	 * package usage records, replacing the generic "Ready" roll-up (#960).
	 *
	 * @param list<array<string,mixed>> $credential_rows
	 * @return array{
	 *   tone: string,
	 *   status: string,
	 *   heading: string,
	 *   description: string,
	 *   description_html?: string,
	 *   affected_packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
	 *   affected_packages_omitted: int
	 * }
	 */
	private function credential_expiry_summary( bool $storage_unavailable, array $credential_rows, ?string $storage_url = null ): array {
		if ( $storage_unavailable ) {
			/* translators: 1: opening link tag to Secure credential storage; 2: closing link tag. */
			$sentence                 = __( 'Restore %1$sencrypted credential storage%2$s before reviewing or changing saved repository access.', 'ran-booster' );
			$card                     = $this->expiry_summary_card( 'attention', __( 'Needs attention', 'ran-booster' ), __( 'Repository access needs attention', 'ran-booster' ), WebhookDisplayModel::link_sentence( $sentence, null, false ) );
			$card['description_html'] = WebhookDisplayModel::link_sentence( $sentence, $storage_url, true, false );

			return $card;
		}

		$credential_count = count( $credential_rows );
		if ( 0 === $credential_count ) {
			return $this->expiry_summary_card( 'pending', __( 'Not set up', 'ran-booster' ), __( 'No credential saved', 'ran-booster' ), __( 'Add a credential when repository access requires one.', 'ran-booster' ) );
		}

		$expired      = array();
		$expiring     = array();
		$unconfigured = array();
		foreach ( $credential_rows as $row ) {
			$stage = is_array( $row['expiry_status'] ?? null ) && is_string( $row['expiry_status']['stage'] ?? null )
				? $row['expiry_status']['stage']
				: '';
			if ( 'expired' === $stage ) {
				$expired[] = $row;
			} elseif ( in_array( $stage, array( 'urgent', 'warning' ), true ) ) {
				$expiring[] = $row;
			} elseif ( empty( $row['configured'] ) ) {
				$unconfigured[] = $row;
			}
		}

		$affected_rows = array_merge( $expired, $expiring );
		if ( array() !== $affected_rows ) {
			$packages          = array();
			$seen_credentials  = array();
			$usage_unavailable = false;
			$extra_unlisted    = 0;
			foreach ( $affected_rows as $row ) {
				$credential_id = is_string( $row['id'] ?? null ) ? $row['id'] : '';
				if ( '' !== $credential_id && isset( $seen_credentials[ $credential_id ] ) ) {
					continue;
				}
				if ( '' !== $credential_id ) {
					$seen_credentials[ $credential_id ] = true;
				}
				$usage = is_array( $row['usage'] ?? null ) ? $row['usage'] : array();
				if ( empty( $usage['available'] ) ) {
					$usage_unavailable = true;
					continue;
				}
				$row_keys = array();
				foreach ( $this->confirm_packages( $usage, true ) as $package ) {
					$key              = $package['type'] . ':' . $package['identifier'];
					$row_keys[ $key ] = true;
					$packages[ $key ] = $package;
				}
				// Each managed package row holds one credential_id, so distinct credentials partition overflow beyond the per-credential display limit.
				$extra_unlisted += max( 0, (int) ( $usage['total'] ?? 0 ) - count( $row_keys ) );
			}
			ksort( $packages, SORT_STRING );
			$all_packages   = array_values( $packages );
			$shown_packages = array_slice( $all_packages, 0, 3 );
			$omitted        = max( 0, count( $all_packages ) - count( $shown_packages ) ) + $extra_unlisted;
			$affected_total = count( $all_packages ) + $extra_unlisted;
			$expired_count  = count( $expired );
			$expiring_count = count( $expiring );
			$heading        = match ( true ) {
				0 < $expired_count && 0 < $expiring_count => sprintf( /* translators: 1: number of expired credentials, 2: number of credentials expiring within 30 days. */ __( '%1$d expired, %2$d expiring within 30 days', 'ran-booster' ), $expired_count, $expiring_count ),
				0 < $expired_count => sprintf( /* translators: %d is the number of expired credentials. */ _n( '%d credential expired', '%d credentials expired', $expired_count, 'ran-booster' ), $expired_count ),
				default => sprintf( /* translators: %d is the number of credentials expiring within 30 days. */ _n( '%d credential expiring within 30 days', '%d credentials expiring within 30 days', $expiring_count, 'ran-booster' ), $expiring_count ),
			};
			$description = 0 < $affected_total
				? sprintf( /* translators: %d is the number of managed packages using expired or expiring credentials. */ _n( '%d managed package affected.', '%d managed packages affected.', $affected_total, 'ran-booster' ), $affected_total )
				: ( $usage_unavailable ? __( 'Affected packages could not be verified.', 'ran-booster' ) : __( 'No managed packages currently use these credentials.', 'ran-booster' ) );

			return $this->expiry_summary_card( 'attention', 0 < $expired_count ? __( 'Expired', 'ran-booster' ) : __( 'Expiring soon', 'ran-booster' ), $heading, $description, $shown_packages, $omitted );
		}

		if ( array() !== $unconfigured ) {
			return $this->expiry_summary_card( 'attention', __( 'Needs attention', 'ran-booster' ), __( 'Repository access needs attention', 'ran-booster' ), __( 'Review saved credentials that are not configured.', 'ran-booster' ) );
		}

		return $this->expiry_summary_card(
			'neutral',
			__( 'No expiry alerts', 'ran-booster' ),
			sprintf( /* translators: %d is the number of saved credentials. */ _n( '%d credential saved', '%d credentials saved', $credential_count, 'ran-booster' ), $credential_count ),
			__( 'No saved credentials are expired or expiring within 30 days.', 'ran-booster' )
		);
	}

	/**
	 * @param list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}> $affected_packages
	 * @return array{
	 *   tone: string,
	 *   status: string,
	 *   heading: string,
	 *   description: string,
	 *   affected_packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
	 *   affected_packages_omitted: int
	 * }
	 */
	private function expiry_summary_card( string $tone, string $status, string $heading, string $description, array $affected_packages = array(), int $omitted = 0 ): array {
		return array(
			'tone'                      => $tone,
			'status'                    => $status,
			'heading'                   => $heading,
			'description'               => $description,
			'affected_packages'         => $affected_packages,
			'affected_packages_omitted' => $omitted,
		);
	}

	/**
	 * @param callable(array<string,mixed>):string $provider_url
	 * @param array<string,mixed>                  $state
	 * @param array<string,mixed>                  $credentials
	 * @param array<string,mixed>                  $secrets
	 * @return array<string,array<string,mixed>>
	 */
	private function list_urls( callable $provider_url, string $provider_code, array $state, array $credentials, array $secrets ): array {
		$result     = array();
		$action_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		foreach ( array(
			'credentials' => $credentials,
			'secrets'     => $secrets,
		) as $view => $list ) {
			$route_view = 'secrets' === $view ? 'signing-secrets' : $view;
			$sort       = array();
			foreach ( array( 'name', 'kind', 'scope', 'usage', 'health' ) as $orderby ) {
				$order            = $state['orderby'] === $orderby && 'asc' === $state['order'] ? 'desc' : 'asc';
				$sort[ $orderby ] = $provider_url(
					$this->view_query_params(
						$route_view,
						array(
							'orderby' => $orderby,
							'order'   => $order,
						) + $state,
						array( 'per_page' => $state['per_page'] )
					)
				);
			}
			$page_url        = fn ( int $page ): string => $provider_url(
				$this->view_query_params(
					$route_view,
					$state,
					array(
						'per_page' => $state['per_page'],
						'paged'    => max( 1, $page ),
					)
				)
			);
			$result[ $view ] = array(
				'sort'       => $sort,
				'pagination' => array(
					'item_count_label' => sprintf( /* translators: %d: item count. */ _n( '%d item', '%d items', $list['total'], 'ran-booster' ), $list['total'] ),
					'page_label'       => sprintf( /* translators: 1: current page number, 2: total page count. */ __( 'Page %1$d of %2$d', 'ran-booster' ), $list['current'], $list['pages'] ),
					'current'          => $list['current'],
					'pages'            => $list['pages'],
					'per_page'         => $state['per_page'],
					'action_url'       => $action_url,
					'hidden_fields'    => array(
						'page' => 'ran-booster',
						'tab'  => $provider_code,
					) + $this->view_query_params( $route_view, $state, array(), true ),
					'previous_url'     => $page_url( $list['current'] - 1 ),
					'next_url'         => $page_url( $list['current'] + 1 ),
				),
			);
		}

		return $result;
	}

	/**
	 * Project the latest bounded webhook intake rejection for this provider, if recorded.
	 *
	 * @return array{reason:string,label:string,description:string,description_html:string,rejected_at:string,time_label:string}|null
	 */
	private function webhook_last_rejected( string $provider_code ): ?array {
		$store = $this->webhook_state ?? ( function_exists( 'get_option' ) ? new WebhookStateStore() : null );
		if ( null === $store ) {
			return null;
		}
		try {
			$record = $store->find_rejection( $provider_code );
			if ( null === $record || WebhookStateStore::rejection_superseded( $store->all(), $provider_code, $record['rejected_at'] ) ) {
				return null;
			}
		} catch ( Throwable ) {
			return null;
		}

		$reason                                 = $record['reason'];
		list( $label, $sentence, $destination ) = self::describe_webhook_rejection( $reason );
		$destination_url                        = match ( $destination ) {
			'secrets'      => CredentialAuthority::held() ? AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code ) . '&view=signing-secrets' ) : null,
			'storage'      => WebhookDisplayModel::storage_settings_url(),
			'logging'      => current_user_can( 'manage_options' ) ? AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=logging' ) : null,
			'repositories' => current_user_can( 'manage_options' ) ? AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code ) . '&panel=repositories' ) : null,
			default        => null,
		};
		$description      = null !== $destination ? WebhookDisplayModel::link_sentence( $sentence, null, false ) : $sentence;
		$description_html = null !== $destination ? WebhookDisplayModel::link_sentence( $sentence, $destination_url, true, false ) : esc_html( $sentence );
		$iso_utc          = WebhookStateStore::utc_seconds( $record['rejected_at'] );

		return array(
			'reason'           => $reason,
			'label'            => $label,
			'description'      => $description,
			'description_html' => $description_html,
			'rejected_at'      => $iso_utc,
			'time_label'       => str_replace( array( 'T', 'Z' ), array( ' ', ' UTC' ), $iso_utc ),
		);
	}

	/**
	 * Map a closed WebhookRejected reason code to localized `[label, sentence, destination]` copy.
	 *
	 * @return array{0:string,1:string,2:'secrets'|'storage'|'logging'|'repositories'|null}
	 */
	private static function describe_webhook_rejection( string $reason ): array {
		return match ( $reason ) {
			'signature_missing'               => array( __( 'Signature header missing', 'ran-booster' ), __( 'An incoming webhook arrived without a signature header. Confirm a webhook secret is configured at the Git provider, or check whether a proxy, CDN, or firewall is stripping the header.', 'ran-booster' ), null ),
			'signature_malformed'             => array( __( 'Signature header malformed', 'ran-booster' ), __( 'An incoming webhook carried a malformed or duplicated signature header. Confirm the Git provider uses the expected webhook signature format and that no proxy modifies the header.', 'ran-booster' ), null ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'signature_mismatch'              => array( __( 'Signing secret mismatch', 'ran-booster' ), __( 'An incoming webhook signature did not match any saved signing secret for this provider. Confirm the secret configured at the Git provider matches a saved Booster %1$ssigning secret%2$s.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'scope_mismatch'                  => array( __( 'Signing secret scope mismatch', 'ran-booster' ), __( 'An incoming webhook matched a %1$ssaved secret%2$s whose repository or owner scope does not authorize the target repository.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'profiles_missing'                => array( __( 'No webhook signing secrets saved', 'ran-booster' ), __( 'An incoming webhook arrived, but no webhook signing secrets are saved for this provider. Add a %1$ssigning secret%2$s and configure the matching secret at the Git provider.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'profile_invalid'                 => array( __( 'Saved signing secret profile invalid', 'ran-booster' ), __( 'A saved webhook signing secret profile for this provider is invalid or incomplete. Review and re-save the %1$ssecret%2$s.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'profiles_over_limit'             => array( __( 'Signing secrets over limit', 'ran-booster' ), __( 'Saved webhook signing secrets exceed the provider limit, so incoming deliveries are refused until %1$sunused secrets%2$s are removed.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'secret_invalid'                  => array( __( 'Saved signing secret invalid', 'ran-booster' ), __( 'A saved webhook signing secret does not meet the provider verification requirements. Replace it with a valid %1$sgenerated secret%2$s.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Secure credential storage; 2: closing link tag. */
			'secret_store_unavailable'        => array( __( 'Credential storage unavailable', 'ran-booster' ), __( 'Booster could not read its credentials sidecar while verifying an incoming webhook. Review %1$sSecure credential storage%2$s.', 'ran-booster' ), 'storage' ),
			'timestamp_expired'               => array( __( 'Webhook timestamp expired', 'ran-booster' ), __( 'An incoming webhook delivery timestamp fell outside the allowed verification window. Check server clock synchronization and retry delivery.', 'ran-booster' ), null ),
			'delivery_replayed'               => array( __( 'Duplicate delivery rejected', 'ran-booster' ), __( 'An incoming webhook delivery ID was already processed and was rejected by replay protection. Trigger a fresh delivery instead of replaying an old one.', 'ran-booster' ), null ),
			'verification_scheme_unsupported' => array( __( 'Verification scheme unsupported', 'ran-booster' ), __( 'This provider declared a webhook verification scheme that Booster does not support. Update the provider integration plugin.', 'ran-booster' ), null ),
			/* translators: 1: opening link tag to Managed repositories; 2: closing link tag. */
			'request_too_large'               => array( __( 'Webhook payload too large', 'ran-booster' ), __( 'An incoming webhook delivery exceeded Booster’s 512 KiB payload limit, which can happen on very large pushes. Use Reinstall on the %1$saffected package%2$s to pull the latest commit.', 'ran-booster' ), 'repositories' ),
			'payload_invalid'                 => array( __( 'Webhook payload invalid', 'ran-booster' ), __( 'An incoming webhook payload could not be parsed. Confirm the Git provider webhook content type is set to application/json.', 'ran-booster' ), null ),
			'event_fanout_exceeded'           => array( __( 'Too many events in one delivery', 'ran-booster' ), __( 'An incoming webhook delivery contained more events than Booster allows in a single request.', 'ran-booster' ), null ),
			/* translators: 1: opening link tag to Logging; 2: closing link tag. */
			default                           => array( __( 'Webhook delivery rejected', 'ran-booster' ), __( 'An incoming webhook delivery was rejected by Booster. Enable temporary capture in %1$sLogging%2$s if you need to trace a fresh delivery.', 'ran-booster' ), 'logging' ),
		};
	}

	/** Build the provider webhook-secret capacity message shared across provider surfaces. */
	public static function webhook_capacity_note( int $limit, bool $has_owner_scope ): string {
		/* translators: %d: the Git provider's webhook-secret limit. */
		return sprintf( __( 'Limit of %d webhook secrets reached.', 'ran-booster' ), $limit ) . ' '
			. ( $has_owner_scope
				? __( 'One shared owner secret can verify several repositories.', 'ran-booster' )
				: __( 'Remove a secret before adding another.', 'ran-booster' ) );
	}

	/**
	 * Build the view context for `views/provider/manual-setup.php`, shared between the
	 * inline no-JS repository-detail surface and the declarative HTMX modal fragment.
	 *
	 * @param list<array{id: string, label: string, scope: string, scope_label: string, is_repository: bool}> $profiles
	 * @param ?array{id: string, label: string, target?: string}                                              $repository_profile
	 * @return array{
	 *     provider_code: string,
	 *     provider_label: string,
	 *     repository: string,
	 *     webhooks_url: ?string,
	 *     payload_url: string,
	 *     event: string,
	 *     profiles: list<array{id: string, label: string, scope: string, scope_label: string, is_repository: bool}>,
	 *     selected_profile_id: string,
	 *     repository_profile: ?array{id: string, label: string, target?: string},
	 *     can_save_secret: bool,
	 *     save_disabled_reason: string,
	 *     save_disabled_reason_html: string,
	 *     storage_setup_on_save: bool,
	 *     interaction_values: string,
	 *     field_prefix: string,
	 *     secret_error: string,
	 *     form_error: string,
	 *     webhook_verification_scheme: string
	 * }
	 */
	public static function manual_setup_context(
		string $provider_code,
		string $provider_label,
		string $repository,
		?string $webhooks_url,
		string $payload_url,
		string $event,
		array $profiles,
		?array $repository_profile,
		bool $credential_authority_held,
		bool $has_webhook_settings,
		bool $has_repository_scope,
		bool $file_mods_disabled,
		?string $file_mods_cause,
		bool $storage_unavailable,
		bool $storage_setup_on_save,
		bool $webhook_at_capacity,
		string $webhook_capacity_note,
		string $webhook_verification_scheme = '',
		string $secret_error = '',
		string $form_error = ''
	): array {
		$has_repo_profile          = array() !== array_filter( $profiles, static fn ( array $item ): bool => ! empty( $item['is_repository'] ) );
		$save_disabled_reason      = '';
		$save_disabled_reason_html = '';
		if ( ! $credential_authority_held ) {
			$save_disabled_reason = __( 'You do not have sufficient permissions to manage Booster credentials.', 'ran-booster' );
		} elseif ( $file_mods_disabled ) {
			$save_disabled_reason = __( 'This site does not allow file changes, so Booster cannot change saved credentials.', 'ran-booster' );
			$trimmed_cause        = is_string( $file_mods_cause ) ? trim( $file_mods_cause ) : '';
			if ( '' !== $trimmed_cause ) {
				$save_disabled_reason .= ' ' . $trimmed_cause;
			}
		} elseif ( $storage_unavailable ) {
			/* translators: 1: opening link tag to Secure credential storage; 2: closing link tag. */
			$sentence                  = __( '%1$sSaved credentials%2$s are unavailable.', 'ran-booster' );
			$save_disabled_reason      = WebhookDisplayModel::link_sentence( $sentence, null, false );
			$save_disabled_reason_html = WebhookDisplayModel::link_sentence( $sentence, WebhookDisplayModel::storage_settings_url(), true, false );
		} elseif ( null === $repository_profile && ! $has_repo_profile && $webhook_at_capacity ) {
			$save_disabled_reason = $webhook_capacity_note;
		}
		$interaction_values = wp_json_encode(
			array(
				'ran_booster_interaction[operation]' => 'core:save-webhook-profile',
				'ran_booster_interaction[target]'    => ProviderProfileAdminController::TARGET_KEY,
			)
		);

		return array(
			'provider_code'               => $provider_code,
			'provider_label'              => $provider_label,
			'repository'                  => $repository,
			'webhooks_url'                => $webhooks_url,
			'payload_url'                 => $payload_url,
			'event'                       => $event,
			'profiles'                    => $profiles,
			'selected_profile_id'         => $profiles[0]['id'] ?? '',
			'repository_profile'          => $repository_profile,
			'can_save_secret'             => $credential_authority_held && $has_webhook_settings && $has_repository_scope && '' === $save_disabled_reason && ( null !== $repository_profile || ! $has_repo_profile ),
			'save_disabled_reason'        => $save_disabled_reason,
			'save_disabled_reason_html'   => $save_disabled_reason_html,
			'storage_setup_on_save'       => $storage_setup_on_save,
			'interaction_values'          => is_string( $interaction_values ) ? $interaction_values : '{}',
			'field_prefix'                => 'ran-booster-manual-webhook',
			'secret_error'                => $secret_error,
			'form_error'                  => $form_error,
			'webhook_verification_scheme' => $webhook_verification_scheme,
		);
	}
}
