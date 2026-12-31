<?php
/**
 * Builds display-safe models and shared site-readiness copy for Core webhook management.
 *
 * @package RAN\Booster
 */

declare( strict_types = 1 );

namespace RAN\Admin\WebhookManagement\Display;

use RAN\Admin\AdminRoutes;
use RAN\Admin\Component\ExternalLinkMarker;
use RAN\Admin\Interaction\AdminInteractionRequest;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\CredentialAuthority;
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\PackageMutationGuard;

/**
 * Builds complete display-safe models without rendering or request access.
 *
 * @phpstan-type WebhookPanel array{
 *   disabled:bool,
 *   unavailable_reason:?string,
 *   file_mods_disabled:bool,
 *   webhook_profile_disabled:bool,
 *   webhook_profile_placeholder:string,
 *   webhook_profile_id:?string,
 *   credentials_url:string,
 *   secrets_url:string,
 *   form_action:string,
 *   admin_action:string,
 *   provider_code:string,
 *   provider_label:string,
 *   repository_id:string,
 *   repository:string,
 *   webhooks_url:?string,
 *   return_url:string,
 *   interaction_request:AdminInteractionRequest|null,
 *   result:array{class:string,message:string,key?:string,operation?:string,summary?:string,heading?:string,details?:list<string>,lines?:list<array{label:string,text:string,link_sentence?:string,link_destination?:string}>,link_sentence?:string,link_destination?:string,listen?:array{status:string,settle:string,label:string}}|null,
 *   management_credential_id:?string,
 *   credential_choices:list<array{id:string,label:string}>,
 *   webhook_profile_choices:list<array{id:string,label:string,scope:string}>,
 *   operations:list<array{key:string,label:string,description:string,url:string,primary:bool,destructive:bool,confirm:?string,confirm_title:?string,confirm_action:?string,busy_label:string,busy_message:string,disabled:bool,disabled_reason:string,novalidate:bool}>,
 *   action_help:?string
 * }
 */
final class WebhookDisplayModel {
	/** Upsert results awaiting an inbound signed delivery. */
	private const AWAITING_DELIVERY = array( 'configured_pending_delivery', 'repaired_pending_delivery' );

	/** Allowed HTML tags and attributes for inline links built with `link_sentence()`. */
	public const array LINK_ALLOWED_HTML = array(
		'a'    => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
		'span' => array(
			'aria-hidden' => true,
			'class'       => true,
		),
	);

	public function __construct(
		private readonly WebhookReadiness $readiness,
		private readonly WebhookStateStore $state
	) {
	}

	/** Shared wording when the site's webhook receiver passes its public HTTPS address check. */
	public static function receiver_ready_message(): string {
		return __( 'Webhook receiver: this site has a public HTTPS address.', 'ran-booster' );
	}

	/** Network-aware WordPress site address settings URL, gated on the destination screen capability. */
	public static function site_address_settings_url(): ?string {
		if ( is_multisite() ) {
			return current_user_can( 'manage_sites' ) ? network_admin_url( 'site-info.php?id=' . get_current_blog_id() ) : null;
		}

		return current_user_can( 'manage_options' ) ? admin_url( 'options-general.php' ) : null;
	}

	/** Network-aware Secure credential storage settings URL, gated on manage_options. */
	public static function storage_settings_url(): ?string {
		return current_user_can( 'manage_options' )
			? AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings' ) . '#ran-booster-storage'
			: null;
	}

	/** With $linked, escaped HTML whose link leads to the site address setting for a user who can change it. */
	public static function receiver_unavailable_message( bool $linked = false ): string {
		$url = $linked ? self::site_address_settings_url() : null;

		/* translators: 1: opening link tag to the site address setting; 2: closing link tag. */
		return self::link_sentence( __( 'This site needs a %1$spublic HTTPS URL%2$s to receive webhooks; manual updates still work.', 'ran-booster' ), $url, $linked );
	}

	/**
	 * The one site reason a webhook screen shows, most blocking first.
	 *
	 * @param array<array-key, mixed> $codes
	 */
	public static function primary_site_reason( array $codes ): ?string {
		foreach ( array( 'database_unavailable', 'managed_packages_unavailable', 'secrets_storage_unavailable', 'secrets_storage_not_configured', 'callback_requires_public_https' ) as $code ) {
			if ( in_array( $code, $codes, true ) ) {
				return $code;
			}
		}

		return null;
	}

	/** One sentence per site readiness code, shared by every webhook screen; null for a code without one. */
	public static function site_reason_message( string $code, bool $linked = false ): ?string {
		return match ( $code ) {
			'callback_requires_public_https' => self::receiver_unavailable_message( $linked ),
			'database_unavailable' => self::link_sentence(
				/* translators: 1: opening link tag to Troubleshooting; 2: closing link tag. */
				__( 'Webhook setup is paused while Booster\'s %1$sdatabase storage%2$s needs attention.', 'ran-booster' ),
				AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting' ),
				$linked
			),
			'secrets_storage_unavailable' => self::link_sentence(
				/* translators: 1: opening link tag to secure credential storage in Settings; 2: closing link tag. */
				__( 'Webhook setup is paused while %1$ssecure credential storage%2$s is unavailable; public repositories still update manually.', 'ran-booster' ),
				AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings' ) . '#ran-booster-storage',
				$linked
			),
			'secrets_storage_not_configured' => self::link_sentence(
				/* translators: 1: opening link tag to secure credential storage in Settings; 2: closing link tag. */
				__( 'Secure credential storage is not set up yet. Configure RAN_BOOSTER_ENCRYPTED_SECRETS_DIR in %1$sSettings%2$s to set up webhooks; public repositories still update manually.', 'ran-booster' ),
				AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings' ) . '#ran-booster-storage',
				$linked
			),
			'managed_packages_unavailable' => self::link_sentence(
				/* translators: 1: opening link tag to the managed plugin list; 2: closing link tag. */
				__( 'Webhook setup is paused because Booster couldn\'t read its %1$smanaged packages%2$s.', 'ran-booster' ),
				AdminRoutes::admin_url( 'admin.php?page=ran-booster-plugins' ),
				$linked
			),
			default => null,
		};
	}

	/** Neutral onboarding sentence when secure credential storage is not set up yet and automatic provisioning is available. */
	public static function storage_setup_available_message( bool $linked = false ): string {
		return self::link_sentence(
			/* translators: 1: opening link tag to secure credential storage in Settings; 2: closing link tag. */
			__( '%1$sSecure credential storage%2$s is not set up yet — saving your first secret creates secure storage.', 'ran-booster' ),
			AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings' ) . '#ran-booster-storage',
			$linked
		);
	}

	/**
	 * Fill a sentence's %1$s and %2$s link slots: plain text, or escaped HTML with one link when $linked and a URL is known.
	 * Off-site URLs open in a new tab with ExternalLinkMarker; internal wp-admin links stay in the same tab without one.
	 */
	public static function link_sentence( string $sentence, ?string $url, bool $linked, ?bool $external = null ): string {
		if ( ! $linked ) {
			return sprintf( $sentence, '', '' );
		}

		if ( null === $url ) {
			return sprintf( esc_html( $sentence ), '', '' );
		}

		if ( $external ?? self::is_off_site_url( $url ) ) {
			return sprintf(
				esc_html( $sentence ),
				'<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">',
				' ' . ExternalLinkMarker::markup() . '</a>'
			);
		}

		return sprintf( esc_html( $sentence ), '<a href="' . esc_url( $url ) . '">', '</a>' );
	}

	/**
	 * Render a result or validation-line sentence as escaped HTML with its destination link when allowed.
	 *
	 * @param array{link_sentence?:string,link_destination?:string} $entry
	 */
	public static function render_result_link_sentence(
		array $entry,
		?string $secrets_url,
		?string $webhooks_url,
		bool $has_webhook_settings = true
	): ?string {
		$sentence = is_string( $entry['link_sentence'] ?? null ) ? $entry['link_sentence'] : null;
		if ( null === $sentence ) {
			return null;
		}
		$destination = is_string( $entry['link_destination'] ?? null ) ? $entry['link_destination'] : 'webhooks';
		if ( 'secrets' === $destination ) {
			$url = $has_webhook_settings && CredentialAuthority::held() && is_string( $secrets_url ) && '' !== $secrets_url
				? $secrets_url
				: null;

			return self::link_sentence( $sentence, $url, true, false );
		}

		return self::link_sentence( $sentence, ProviderRegistry::canonical_https_web_url( $webhooks_url ), true, true );
	}

	private static function is_off_site_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$port   = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : ( 'http' === $scheme ? 80 : 0 ) ) );

		$site_urls = array( admin_url() );
		if ( is_multisite() ) {
			$site_urls[] = network_admin_url();
		}
		foreach ( $site_urls as $site_url ) {
			$site_parts = wp_parse_url( $site_url );
			if ( ! is_array( $site_parts ) ) {
				continue;
			}
			$site_scheme = strtolower( (string) ( $site_parts['scheme'] ?? '' ) );
			$site_host   = strtolower( (string) ( $site_parts['host'] ?? '' ) );
			$site_port   = (int) ( $site_parts['port'] ?? ( 'https' === $site_scheme ? 443 : ( 'http' === $site_scheme ? 80 : 0 ) ) );
			if ( '' !== $site_host && $scheme === $site_scheme && $host === $site_host && $port === $site_port ) {
				return false;
			}
		}

		return true;
	}

	/** Shared wording for the verified signed-delivery state. */
	public static function manual_status_label(): string {
		return __( 'Signed delivery received', 'ran-booster' );
	}

	/**
	 * Format an ISO-8601 UTC verification timestamp using the site's date and time format.
	 * Falls back to the raw ISO string when parsing or WordPress formatting is unavailable.
	 */
	public static function format_verified_at( string $iso ): string {
		$trimmed = trim( $iso );
		if ( '' === $trimmed ) {
			return $iso;
		}
		$has_wp_date    = function_exists( __NAMESPACE__ . '\\wp_date' ) || function_exists( 'wp_date' );
		$has_get_option = function_exists( __NAMESPACE__ . '\\get_option' ) || function_exists( 'get_option' );
		if ( ! $has_wp_date || ! $has_get_option ) {
			return $iso;
		}

		return \RAN\Admin\PackageStatusProjection::format_site_datetime(
			$trimmed,
			static fn ( string $format, int $timestamp ): string|false => wp_date( $format, $timestamp ),
			static fn ( string $option ): mixed => get_option( $option ),
			false
		);
	}

	/** Shared muted state line for a Releases-only repository with no webhook or secret to clean up. */
	public static function release_only_unused_line(): string {
		return __( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', 'ran-booster' );
	}

	/** Shared info notice for a Releases-only repository with a retained webhook or secret coverage. */
	public static function release_only_cleanup_notice(): string {
		return __( 'Published-release packages ignore pushes; no Branch package currently uses this repository webhook.', 'ran-booster' );
	}

	/** Shared delivery-state line for the Push-to-Deploy card. */
	public static function state_line( bool $has_branch_consumer, ?string $verified_at ): string {
		if ( null !== $verified_at ) {
			return sprintf(
				/* translators: %s: formatted date and time of the most recent verified signed webhook delivery. */
				__( 'Signed delivery received; last verified on %s.', 'ran-booster' ),
				self::format_verified_at( $verified_at )
			);
		}
		if ( ! $has_branch_consumer ) {
			return self::release_only_unused_line();
		}

		return __( 'No signed delivery recorded yet. Set up or Validate to test delivery.', 'ran-booster' );
	}

	/** Shared escaped delivery-state HTML for the Push-to-Deploy card with `<time datetime>` around the timestamp. */
	public static function state_line_html( bool $has_branch_consumer, ?string $verified_at ): string {
		if ( null !== $verified_at ) {
			$has_wp_date    = function_exists( __NAMESPACE__ . '\\wp_date' ) || function_exists( 'wp_date' );
			$has_get_option = function_exists( __NAMESPACE__ . '\\get_option' ) || function_exists( 'get_option' );
			$time_html      = \RAN\Admin\PackageStatusProjection::site_time_html(
				$verified_at,
				'',
				$has_wp_date ? static fn ( string $format, int $timestamp ): string|false => wp_date( $format, $timestamp ) : null,
				$has_get_option ? static fn ( string $option ): mixed => get_option( $option ) : null,
				false
			);

			return sprintf(
				/* translators: %s: formatted date and time of the most recent verified signed webhook delivery. */
				esc_html__( 'Signed delivery received; last verified on %s.', 'ran-booster' ),
				$time_html
			);
		}

		return esc_html( self::state_line( $has_branch_consumer, null ) );
	}

	/**
	 * Shared Push-to-Deploy state badge model (#931) used by the Push-to-Deploy
	 * card heading and the Repository summary sidebar.
	 *
	 * @return array{label: string, intent: string}
	 */
	public static function push_to_deploy_state(
		bool $has_branch_consumer,
		bool $receiver_ready,
		string $secret_coverage,
		?string $verified_at,
		bool $has_automatic_branch,
		bool $pending_created_secret = false
	): array {
		if ( ! $has_branch_consumer ) {
			return array(
				'label'  => __( 'Not in use', 'ran-booster' ),
				'intent' => 'none',
			);
		}
		if ( ! $receiver_ready || ! in_array( $secret_coverage, array( 'repository', 'shared' ), true ) || ( null === $verified_at && $pending_created_secret ) ) {
			return array(
				'label'  => __( 'Not ready', 'ran-booster' ),
				'intent' => 'medium',
			);
		}
		if ( null !== $verified_at && $has_automatic_branch ) {
			return array(
				'label'  => __( 'Active', 'ran-booster' ),
				'intent' => 'stable',
			);
		}
		if ( null !== $verified_at ) {
			return array(
				'label'  => self::manual_status_label(),
				'intent' => 'stable',
			);
		}

		return array(
			'label'  => __( 'Ready', 'ran-booster' ),
			'intent' => 'none',
		);
	}

	/**
	 * @param array<array-key, array<string, mixed>> $rows
	 * @param array<array-key, array<string, mixed>> $repository_projections
	 * @return array<array-key, array<string, mixed>>
	 */
	public function enrich_rows( array $rows, string $provider_code, array $repository_projections, string $return_url ): array {
		$readiness = $this->readiness_snapshot( $provider_code );
		if ( null === $readiness ) {
			return $rows;
		}

		$states = $this->state->all();
		foreach ( $repository_projections as $row_key => $projection ) {
			$repository_id = $this->projection_repository_id( $row_key, $projection );
			if ( null === $repository_id || ! isset( $rows[ $row_key ], $readiness['repositories'][ $repository_id ] ) ) {
				continue;
			}

			$record                      = $states[ WebhookStateStore::key( $provider_code, $repository_id ) ] ?? null;
			$verified_at                 = is_array( $record ) ? $record['last_verified_at'] : null;
			$existing_details            = is_array( $rows[ $row_key ]['details'] ?? null ) ? $rows[ $row_key ]['details'] : array();
			$rows[ $row_key ]['details'] = array_merge( $existing_details, $this->history_details( $verified_at ) );

			$actions = is_array( $rows[ $row_key ]['actions'] ?? null ) ? $rows[ $row_key ]['actions'] : array();
			if ( isset( $actions['core:webhook-management'] ) && is_array( $actions['core:webhook-management'] ) ) {
				if ( $readiness['repositories'][ $repository_id ]['eligible'] ) {
					$actions['core:webhook-management']['url']          = $this->panel_url( $return_url, $repository_id );
					$actions['core:webhook-management']['disabled']     = false;
					$actions['core:webhook-management']['described_by'] = '';
				}
				$rows[ $row_key ]['actions'] = $actions;
			}
		}

		return $rows;
	}

	/**
	 * Project passive delivery-verification details when automated lifecycle management is unavailable.
	 *
	 * @param array<array-key, array<string, mixed>> $rows
	 * @param array<array-key, array<string, mixed>> $repository_projections
	 * @return array<array-key, array<string, mixed>>
	 */
	public function enrich_historical_rows( array $rows, string $provider_code, array $repository_projections ): array {
		$states = $this->state->all();
		foreach ( $repository_projections as $row_key => $projection ) {
			$repository_id = $this->projection_repository_id( $row_key, $projection );
			if ( null === $repository_id || ! isset( $rows[ $row_key ] ) ) {
				continue;
			}

			$record = $states[ WebhookStateStore::key( $provider_code, $repository_id ) ] ?? null;
			if ( ! is_array( $record ) || null === $record['last_verified_at'] ) {
				continue;
			}

			$existing_details            = is_array( $rows[ $row_key ]['details'] ?? null ) ? $rows[ $row_key ]['details'] : array();
			$rows[ $row_key ]['details'] = array_merge( $existing_details, $this->history_details( $record['last_verified_at'] ) );
		}

		return $rows;
	}

	/**
	 * @return WebhookPanel|null
	 */
	public function panel(
		string $provider_code,
		string $provider_label,
		string $repository_id,
		string $return_url,
		?string $result_code,
		bool $can_manage,
		?string $remediation = null,
		?string $webhooks_url = null,
		?string $ping_code = null,
		?string $operation = null,
		string $state = 'failed',
		?string $ping_state = null,
		?string $since = null,
		?string $ping_remediation = null
	): ?array {
		if ( ! $can_manage || '' === trim( $repository_id ) ) {
			return null;
		}

		try {
			$target = $this->readiness->target( $provider_code, $repository_id );
		} catch ( \Throwable ) {
			return null;
		}
		if ( null === $target ) {
			return null;
		}

		$storage_setup_available = WebhookReadiness::STORAGE_SETUP_AVAILABLE === $this->readiness->storage_state( $provider_code );
		$record                  = $this->state->find( $provider_code, $repository_id );
		$credentials             = $this->credential_choices( $provider_code );
		$profile_choices         = $this->webhook_profile_choices( $provider_code, $repository_id );
		$file_mods_disabled      = PackageMutationGuard::file_mods_disabled();
		$has_credential          = array() !== $credentials;

		// Preselect Booster's created signing secret when it is still present among applicable choices.
		$preselected_profile = null;
		if ( null !== $record && null !== $record['created_secret_id'] ) {
			foreach ( $profile_choices as $choice ) {
				if ( hash_equals( $record['created_secret_id'], $choice['id'] ) ) {
					$preselected_profile = $choice['id'];
					break;
				}
			}
		}

		$available = array();
		if ( $has_credential ) {
			$available['upsert'] = true;
			if ( ! $storage_setup_available ) {
				$available['validate'] = true;
				if ( ! $file_mods_disabled ) {
					$available['remove'] = true;
				}
			}
		}

		$reasons = $this->disabled_reasons( $has_credential, $file_mods_disabled, $storage_setup_available );
		$ops     = $this->operation_models( $available, $provider_code, $provider_label, $repository_id, $reasons );
		$result  = $this->panel_result(
			$provider_code,
			$provider_label,
			$repository_id,
			$return_url,
			$result_code,
			$remediation,
			$ping_code,
			$operation,
			$state,
			$ping_state,
			$since,
			$ping_remediation
		);

		return array(
			'disabled'                    => false,
			'unavailable_reason'          => null,
			'file_mods_disabled'          => $file_mods_disabled,
			'webhook_profile_disabled'    => false,
			'webhook_profile_placeholder' => __( 'Choose a webhook secret', 'ran-booster' ),
			'webhook_profile_id'          => $preselected_profile,
			'credentials_url'             => $this->provider_settings_url( $provider_code, 'credentials' ),
			'secrets_url'                 => $this->provider_settings_url( $provider_code, 'signing-secrets' ),
			'form_action'                 => AdminRoutes::admin_url( 'admin-post.php' ),
			'admin_action'                => WebhookManagementController::ADMIN_POST_ACTION,
			'provider_code'               => $provider_code,
			'provider_label'              => $provider_label,
			'repository_id'               => $repository_id,
			'repository'                  => $target['repository'],
			'webhooks_url'                => $webhooks_url,
			'return_url'                  => $this->panel_url( $return_url, $repository_id ),
			'interaction_request'         => AdminInteractionRequest::provider_repositories(
				'repository-webhook-management:manage-webhook',
				$this->panel_url( $return_url, $repository_id ),
				'repository-webhook-management-error'
			),
			'result'                      => $result,
			'management_credential_id'    => $target['preselected_credential_id'],
			'credential_choices'          => $credentials,
			'webhook_profile_choices'     => $profile_choices,
			'operations'                  => $ops,
			'action_help'                 => null,
		);
	}

	/**
	 * Cleanup-only Push-to-Deploy panel for a Releases-only repository that still
	 * has a verified webhook or secret coverage: renders only Remove (no selectors,
	 * no Set up, Validate, or Manual setup).
	 *
	 * @param array{result:?string,operation:?string,state:string,ping:?string,ping_state:?string,since:?string,remediation:?string,ping_remediation:?string}|null $context
	 * @return WebhookPanel
	 */
	public function cleanup_panel(
		string $provider_code,
		string $provider_label,
		string $repository_id,
		string $repository,
		string $return_url,
		bool $can_manage,
		bool $managed_supported,
		bool $site_blocked,
		string $site_reason_text,
		?string $webhooks_url = null,
		?array $context = null
	): array {
		$file_mods_disabled = PackageMutationGuard::file_mods_disabled();
		$storage_state      = WebhookReadiness::STORAGE_UNAVAILABLE;
		if ( $managed_supported && $can_manage && ! $site_blocked ) {
			try {
				$storage_state = $this->readiness->storage_state( $provider_code );
			} catch ( \Throwable ) {
				$storage_state = WebhookReadiness::STORAGE_UNAVAILABLE;
			}
		}
		$storage_ready = WebhookReadiness::STORAGE_READY === $storage_state;
		$target        = null;
		if ( $managed_supported && $can_manage && ! $site_blocked && $storage_ready && '' !== trim( $repository_id ) ) {
			try {
				$target = $this->readiness->target( $provider_code, $repository_id, true );
			} catch ( \Throwable ) {
				$target = null;
			}
		}

		$credentials   = $managed_supported && $can_manage && ! $site_blocked && $storage_ready ? $this->credential_choices( $provider_code ) : array();
		$credential_id = null;
		if ( null !== $target ) {
			if ( is_string( $target['preselected_credential_id'] ) && '' !== $target['preselected_credential_id'] ) {
				$credential_id = $target['preselected_credential_id'];
			} elseif ( 1 === count( $credentials ) ) {
				$credential_id = $credentials[0]['id'];
			}
		}

		$available = array();
		$reasons   = array();
		if ( ! $managed_supported ) {
			/* translators: %s: provider name. */
			$reasons['remove'] = sprintf( __( '%s doesn\'t support webhook setup yet.', 'ran-booster' ), $provider_label );
		} elseif ( ! $can_manage ) {
			$reasons['remove'] = __( 'You are not permitted to manage this repository webhook.', 'ran-booster' );
		} elseif ( $site_blocked ) {
			$reasons['remove'] = $site_reason_text;
		} elseif ( ! $storage_ready ) {
			$reasons['remove'] = WebhookReadiness::STORAGE_UNAVAILABLE === $storage_state
				? (string) self::site_reason_message( 'secrets_storage_unavailable', false )
				: __( 'Secure credential storage is not set up yet.', 'ran-booster' );
		} elseif ( null === $target ) {
			$reasons['remove'] = __( 'Webhook removal is unavailable until Booster can confirm this managed repository.', 'ran-booster' );
		} elseif ( $file_mods_disabled ) {
			$reasons['remove'] = __( 'File modifications are disabled for this site.', 'ran-booster' );
		} elseif ( null === $credential_id ) {
			$reasons['remove'] = 0 === count( $credentials )
				/* translators: %s: repository provider name. */
				? sprintf( __( 'No saved credential is available to remove this webhook here. Add one or remove the webhook on %s.', 'ran-booster' ), $provider_label )
				/* translators: 1: repository provider name, 2: repository provider name (repeated). */
				: sprintf( __( 'Multiple saved credentials exist for %1$s. Remove the webhook on %2$s instead.', 'ran-booster' ), $provider_label, $provider_label );
		} else {
			$available['remove'] = true;
		}

		$result = is_array( $context )
			? $this->panel_result(
				$provider_code,
				$provider_label,
				$repository_id,
				$return_url,
				$context['result'],
				$context['remediation'],
				$context['ping'],
				$context['operation'],
				$context['state'],
				$context['ping_state'],
				$context['since'],
				$context['ping_remediation']
			)
			: null;

		$resolved_repository = null !== $target ? $target['repository'] : $repository;
		$panel_url           = $this->panel_url( $return_url, $repository_id );

		return array(
			'disabled'                    => false,
			'unavailable_reason'          => $reasons['remove'] ?? null,
			'file_mods_disabled'          => $file_mods_disabled,
			'webhook_profile_disabled'    => true,
			'webhook_profile_placeholder' => __( 'Choose a webhook secret', 'ran-booster' ),
			'webhook_profile_id'          => null,
			'credentials_url'             => $this->provider_settings_url( $provider_code, 'credentials' ),
			'secrets_url'                 => $this->provider_settings_url( $provider_code, 'signing-secrets' ),
			'form_action'                 => AdminRoutes::admin_url( 'admin-post.php' ),
			'admin_action'                => WebhookManagementController::ADMIN_POST_ACTION,
			'provider_code'               => $provider_code,
			'provider_label'              => $provider_label,
			'repository_id'               => $repository_id,
			'repository'                  => $resolved_repository,
			'webhooks_url'                => $webhooks_url,
			'return_url'                  => $panel_url,
			'interaction_request'         => isset( $available['remove'] )
				? AdminInteractionRequest::provider_repositories(
					'repository-webhook-management:manage-webhook',
					$panel_url,
					'repository-webhook-management-error'
				)
				: null,
			'result'                      => $result,
			'management_credential_id'    => $credential_id,
			'credential_choices'          => array(),
			'webhook_profile_choices'     => array(),
			'operations'                  => $this->operation_models( $available, $provider_code, $provider_label, $repository_id, $reasons, array( 'remove' ) ),
			'action_help'                 => null,
		);
	}

	/**
	 * Build a settled result notice for a Releases-only repository that just completed cleanup.
	 *
	 * @param array{result:?string,operation:?string,state:string,ping:?string,ping_state:?string,since:?string,remediation:?string,ping_remediation:?string} $context
	 * @return array{class:string,message:string,key?:string,operation?:string,summary?:string,heading?:string,details?:list<string>,lines?:list<array{label:string,text:string,link_sentence?:string,link_destination?:string}>,link_sentence?:string,link_destination?:string,listen?:array{status:string,settle:string,label:string}}|null
	 */
	public function panel_result_from_context(
		string $provider_code,
		string $provider_label,
		string $repository_id,
		string $return_url,
		array $context
	): ?array {
		return $this->panel_result(
			$provider_code,
			$provider_label,
			$repository_id,
			$return_url,
			$context['result'],
			$context['remediation'],
			$context['ping'],
			$context['operation'],
			$context['state'],
			$context['ping_state'],
			$context['since'],
			$context['ping_remediation']
		);
	}

	/**
	 * @return array{class:string,message:string,key?:string,operation?:string,summary?:string,heading?:string,details?:list<string>,lines?:list<array{label:string,text:string,link_sentence?:string,link_destination?:string}>,link_sentence?:string,link_destination?:string,listen?:array{status:string,settle:string,label:string}}|null
	 */
	private function panel_result(
		string $provider_code,
		string $provider_label,
		string $repository_id,
		string $return_url,
		?string $result_code,
		?string $remediation,
		?string $ping_code,
		?string $operation,
		string $state,
		?string $ping_state,
		?string $since,
		?string $ping_remediation
	): ?array {
		if ( null === $result_code ) {
			return null;
		}

		$delivered = null !== $since && $this->delivery_confirmed( $provider_code, $repository_id, $since );
		$result    = 'validate' === $operation && null !== $ping_code
			? $this->validation_presentation( $result_code, $ping_code, $provider_label, $remediation, $state, $ping_state, $delivered, $ping_remediation )
			: $this->settled_result( $result_code, $provider_label, $remediation, $operation, $state, $delivered, $ping_code, $ping_state, $ping_remediation );

		$result['key']       = $this->feedback_key( $result_code );
		$result['operation'] = $operation ?? 'upsert';

		if ( null !== $since && $this->listens( $result_code, $ping_code, $delivered ) ) {
			$result['listen'] = array(
				'status' => AdminRoutes::admin_url( 'admin-ajax.php' ) . '?' . http_build_query(
					array(
						'action'        => WebhookManagementController::DELIVERY_STATUS_ACTION,
						'provider_code' => $provider_code,
						'repository_id' => $repository_id,
						'since'         => $since,
						'_wpnonce'      => wp_create_nonce( WebhookManagementController::delivery_nonce_action( $provider_code, $repository_id, $since ) ),
					),
					'',
					'&',
					PHP_QUERY_RFC3986
				),
				'settle' => add_query_arg(
					array_map(
						'rawurlencode',
						array_filter(
							array(
								'webhook_management_result' => $result_code,
								'webhook_management_operation' => $operation ?? 'upsert',
								'webhook_management_state' => $state,
								'webhook_management_ping'  => $ping_code,
								'webhook_management_ping_state' => $ping_state,
								'webhook_management_since' => $since,
								'webhook_management_provider' => $provider_code,
								'webhook_management_repository' => $repository_id,
								'_ran_booster_webhook_result_nonce' => wp_create_nonce(
									WebhookManagementController::result_nonce_action(
										$provider_code,
										$repository_id,
										$result_code,
										$operation ?? 'upsert',
										$state,
										$ping_code,
										$ping_state,
										$since
									)
								),
							),
							static fn ( ?string $value ): bool => null !== $value && '' !== $value
						)
					),
					$this->panel_url( $return_url, $repository_id )
				),
				'label'  => __( 'Listening for webhook delivery…', 'ran-booster' ),
			);
		}

		return $result;
	}

	/**
	 * Three fixed slots (#733 / #1254 Decision 3 / #1495 Decision 3):
	 * 1. Set up -> `upsert`
	 * 2. Validate (check + conditional ping) -> `validate`
	 * 3. Remove (delete + local state/secret cleanup) -> `remove`
	 *
	 * @param array<string, true>   $available
	 * @param array<string, string> $reasons
	 * @param list<string>          $only_keys
	 * @return list<array{key:string,label:string,description:string,url:string,primary:bool,destructive:bool,confirm:?string,confirm_title:?string,confirm_action:?string,busy_label:string,busy_message:string,disabled:bool,disabled_reason:string,novalidate:bool}>
	 */
	private function operation_models(
		array $available,
		string $provider_code,
		string $provider_label,
		string $repository_id,
		array $reasons,
		array $only_keys = array( 'upsert', 'validate', 'remove' )
	): array {
		/* translators: %s: repository provider name. */
		$setup_description = sprintf( __( 'Create or update the webhook on %s, then send a ping.', 'ran-booster' ), $provider_label );
		/* translators: 1: repository provider name, 2: repository provider name (repeated). */
		$validate_description = sprintf( __( 'Compare the webhook on %1$s with this site\'s settings, then ask %2$s to send a ping. Delivery counts only when it arrives.', 'ran-booster' ), $provider_label, $provider_label );
		/* translators: %s: repository provider name. */
		$remove_description = sprintf( __( 'Delete the webhook from %s and clear its local verification state.', 'ran-booster' ), $provider_label );
		/* translators: %s: repository provider name. */
		$remove_confirm = self::remove_confirmation_message( $provider_label );
		/* translators: %s: repository provider name. */
		$validate_busy = sprintf( __( 'Comparing the webhook with this site\'s settings, then asking %s to send a ping. This can take a few seconds.', 'ran-booster' ), $provider_label );

		$slots = array(
			array(
				'key'            => 'upsert',
				'label'          => __( 'Set up', 'ran-booster' ),
				'description'    => $setup_description,
				'busy_label'     => __( 'Setting up…', 'ran-booster' ),
				'busy_message'   => __( 'Setting up the webhook, then sending a ping. This can take a few seconds.', 'ran-booster' ),
				'primary'        => true,
				'destructive'    => false,
				'confirm'        => null,
				'confirm_title'  => null,
				'confirm_action' => null,
			),
			array(
				'key'            => 'validate',
				'label'          => __( 'Validate', 'ran-booster' ),
				'description'    => $validate_description,
				'busy_label'     => __( 'Validating…', 'ran-booster' ),
				'busy_message'   => $validate_busy,
				'primary'        => false,
				'destructive'    => false,
				'confirm'        => null,
				'confirm_title'  => null,
				'confirm_action' => null,
			),
			array(
				'key'            => 'remove',
				'label'          => __( 'Remove', 'ran-booster' ),
				'description'    => $remove_description,
				'busy_label'     => __( 'Removing…', 'ran-booster' ),
				'busy_message'   => __( 'Deleting the webhook and clearing its local state. This can take a few seconds.', 'ran-booster' ),
				'primary'        => false,
				'destructive'    => true,
				'confirm'        => $remove_confirm,
				'confirm_title'  => __( 'Remove webhook', 'ran-booster' ),
				'confirm_action' => __( 'Remove', 'ran-booster' ),
			),
		);

		$operations = array();
		foreach ( $slots as $slot ) {
			$op = $slot['key'];
			if ( ! in_array( $op, $only_keys, true ) ) {
				continue;
			}
			$is_available = isset( $available[ $op ] );
			$operations[] = array(
				'key'             => $op,
				'label'           => $slot['label'],
				'description'     => $slot['description'],
				'url'             => $this->operation_url( $op, $provider_code, $repository_id ),
				'primary'         => $slot['primary'],
				'destructive'     => $slot['destructive'],
				'confirm'         => $slot['confirm'],
				'confirm_title'   => $slot['confirm_title'],
				'confirm_action'  => $slot['confirm_action'],
				'busy_label'      => $slot['busy_label'],
				'busy_message'    => $slot['busy_message'],
				'disabled'        => ! $is_available,
				'disabled_reason' => $is_available ? '' : ( $reasons[ $op ] ?? '' ),
				'novalidate'      => false,
			);
		}

		return $operations;
	}

	/**
	 * Resolve the empty-option label for the webhook secret selector so a disabled
	 * or blocked control reflects any already-resolved active secret instead of
	 * contradicting it with "Choose a webhook secret".
	 *
	 * @param array<string, mixed>|null $active_secret Display-safe resolved webhook secret metadata.
	 */
	public static function webhook_profile_placeholder(
		?array $active_secret,
		bool $disabled,
		?string $fallback = null
	): string {
		$default = null !== $fallback && '' !== $fallback
			? $fallback
			: __( 'Choose a webhook secret', 'ran-booster' );
		if ( ! $disabled || ! is_array( $active_secret ) ) {
			return $default;
		}
		$label = is_string( $active_secret['label'] ?? null ) ? trim( $active_secret['label'] ) : '';
		if ( '' === $label ) {
			return $default;
		}
		$scope = is_string( $active_secret['scope_label'] ?? null ) ? trim( $active_secret['scope_label'] ) : '';
		if ( '' === $scope && is_string( $active_secret['scope'] ?? null ) ) {
			$scope = trim( $active_secret['scope'] );
		}

		return '' !== $scope ? sprintf( '%1$s (%2$s)', $label, $scope ) : $label;
	}

	/**
	 * Build a disabled panel model when webhook management is blocked or unavailable.
	 *
	 * @param array<string, mixed>|null $active_secret Optional resolved active secret metadata for non-contradictory placeholder display.
	 * @return WebhookPanel
	 */
	public function unavailable_panel(
		string $provider_code,
		string $provider_label,
		string $repository_id,
		string $repository,
		string $return_url,
		string $reason,
		?string $webhooks_url = null,
		?array $active_secret = null
	): array {
		return array(
			'disabled'                    => true,
			'unavailable_reason'          => $reason,
			'file_mods_disabled'          => PackageMutationGuard::file_mods_disabled(),
			'webhook_profile_disabled'    => true,
			'webhook_profile_placeholder' => self::webhook_profile_placeholder( $active_secret, true ),
			'webhook_profile_id'          => null,
			'management_credential_id'    => null,
			'credentials_url'             => $this->provider_settings_url( $provider_code, 'credentials' ),
			'secrets_url'                 => $this->provider_settings_url( $provider_code, 'signing-secrets' ),
			'form_action'                 => AdminRoutes::admin_url( 'admin-post.php' ),
			'admin_action'                => WebhookManagementController::ADMIN_POST_ACTION,
			'provider_code'               => $provider_code,
			'provider_label'              => $provider_label,
			'repository_id'               => $repository_id,
			'repository'                  => $repository,
			'webhooks_url'                => $webhooks_url,
			'return_url'                  => $this->panel_url( $return_url, $repository_id ),
			'interaction_request'         => null,
			'result'                      => null,
			'credential_choices'          => $this->credential_choices( $provider_code ),
			'webhook_profile_choices'     => array(),
			'operations'                  => $this->operation_models( array(), $provider_code, $provider_label, $repository_id, array_fill_keys( array( 'upsert', 'validate', 'remove' ), $reason ) ),
			'action_help'                 => null,
		);
	}

	/** @return list<array{heading:?string,body:string}> */
	public function documentation( string $provider_label ): array {
		/* translators: %s: repository provider name. */
		$intro = sprintf( __( 'Booster can set up, validate and remove one %s webhook per managed repository by matching this site\'s callback URL. Manual webhook setup remains available.', 'ran-booster' ), $provider_label );
		/* translators: %s: repository provider name. */
		$credential_heading = sprintf( __( 'Saved %s access', 'ran-booster' ), $provider_label );
		/* translators: %s: repository provider name. */
		$readiness = sprintf( __( 'Current readiness checks Booster storage, a public HTTPS callback and stable repository identity without contacting %s. Verification is recorded only when a signed inbound delivery arrives.', 'ran-booster' ), $provider_label );
		/* translators: %s: repository provider name. */
		$lifecycle = sprintf( __( 'Webhook management never enables Automatic deployment. Blueprint import, plugin deactivation and plugin deletion do not contact %s or remove remote hooks.', 'ran-booster' ), $provider_label );
		/* translators: %s: repository provider name. */
		$cleanup = sprintf( __( 'Switching a package to Published releases does not remove the remote hook or webhook secret. Remove the webhook on %s first, then remove any unused webhook secrets in Booster.', 'ran-booster' ), $provider_label );

		return array(
			array(
				'heading' => null,
				'body'    => $intro,
			),
			array(
				'heading' => $credential_heading,
				'body'    => __( 'Select an eligible saved Booster credential for the selected repository. Booster resolves the saved credential inside the fixed Git provider operation; no credential material is returned to webhook management.', 'ran-booster' ),
			),
			array(
				'heading' => __( 'Readiness and verification', 'ran-booster' ),
				'body'    => $readiness,
			),
			array(
				'heading' => __( 'Deployment and lifecycle boundaries', 'ran-booster' ),
				'body'    => $lifecycle,
			),
			array(
				'heading' => __( 'Cleanup after switching package source', 'ran-booster' ),
				'body'    => $cleanup,
			),
		);
	}

	/** Whether a signed inbound delivery arrived at or after `$since`. */
	public function delivery_confirmed( string $provider_code, string $repository_id, string $since ): bool {
		$record = $this->state->find( $provider_code, $repository_id );

		return null !== $record
			&& null !== $record['last_verified_at']
			&& WebhookStateStore::compare_timestamps( $record['last_verified_at'], $since ) >= 0;
	}

	/**
	 * Map a webhook operation machine code to its approved user-facing sentence (#933 Option A).
	 */
	public function notice(
		string $code,
		string $provider_label = '',
		?string $remediation = null,
		?string $operation = null,
		string $state = 'failed'
	): string {
		if ( '' === $provider_label ) {
			$provider_label = __( 'Git provider', 'ran-booster' );
		}
		$is_remove = 'remove' === $operation;

		if ( 'classic_scope_insufficient' === $code ) {
			// Owner decision (#933 Decision 1): a classic token missing admin:repo_hook NEVER gets the manual-removal clause.
			return __( 'This classic token needs the admin:repo_hook scope. Nothing was changed.', 'ran-booster' );
		}

		if ( 'repository_identity_mismatch' === $code ) {
			return __( 'This credential is for a different repository. Nothing was changed.', 'ran-booster' );
		}

		if ( 'fine_grained_permission_denied' === $code ) {
			return $is_remove
				? sprintf(
					/* translators: %s: repository provider name. */
					__( 'This fine-grained token needs the Webhooks permission (read and write) on this repository. Add it and try again, or remove the webhook by hand on %s.', 'ran-booster' ),
					$provider_label
				)
				: __( 'This fine-grained token needs the Webhooks permission (read and write) on this repository.', 'ran-booster' );
		}

		if ( 'assessment_unavailable' === $code ) {
			return sprintf(
				/* translators: %s: repository provider name. */
				__( 'Couldn\'t reach %s. Nothing was changed; try again.', 'ran-booster' ),
				$provider_label
			);
		}

		if ( 'transport_other' === $code ) {
			return 'failed' === $state
				? sprintf(
					/* translators: %s: repository provider name. */
					__( 'Couldn\'t reach %s. Nothing was changed; try again.', 'ran-booster' ),
					$provider_label
				)
				: sprintf(
					/* translators: 1: repository provider name, 2: repository provider name (repeated). */
					__( 'Couldn\'t reach %1$s; the outcome is unknown. Validate or inspect the webhook on %2$s before retrying.', 'ran-booster' ),
					$provider_label,
					$provider_label
				);
		}

		if ( 'response_invalid' === $code ) {
			return sprintf(
				/* translators: %s: repository provider name. */
				__( '%s returned an invalid repository response. Nothing was changed; try again.', 'ran-booster' ),
				$provider_label
			);
		}

		if ( 'matching_hooks_ambiguous' === $code ) {
			return sprintf(
				/* translators: %s: repository provider name. */
				__( 'More than one webhook for this site exists on %s. Remove the duplicates there, then try again.', 'ran-booster' ),
				$provider_label
			);
		}

		if ( $is_remove && in_array( $code, array( 'permission_denied', 'credential_rejected', 'repository_not_found_or_no_access', 'remove_failed', 'remove_failed_ambiguous' ), true ) ) {
			return match ( $code ) {
				'permission_denied' => sprintf(
					/* translators: %s: repository provider name. */
					__( 'The selected credential cannot manage webhooks on this repository. Choose another credential, or remove the webhook by hand on %s.', 'ran-booster' ),
					$provider_label
				),
				'credential_rejected' => sprintf(
					/* translators: 1: repository provider name, 2: repository provider name (repeated). */
					__( '%1$s rejected the selected credential. Choose a valid credential and try again, or remove the webhook by hand on %2$s.', 'ran-booster' ),
					$provider_label,
					$provider_label
				),
				'repository_not_found_or_no_access' => sprintf(
					/* translators: 1: repository provider name, 2: repository provider name (repeated). */
					__( '%1$s could not find the repository, or the credential cannot manage its webhooks. Choose another credential, or remove the webhook by hand on %2$s.', 'ran-booster' ),
					$provider_label,
					$provider_label
				),
				default => sprintf(
					/* translators: 1: repository provider name, 2: repository provider name (repeated), 3: repository provider name (repeated). */
					__( 'The %1$s webhook removal request failed. Validate or inspect the hook on %2$s before retrying, or remove the webhook by hand on %3$s.', 'ran-booster' ),
					$provider_label,
					$provider_label,
					$provider_label
				),
			};
		}

		$template = $this->notice_link_template( $code );
		if ( null !== $template ) {
			return self::link_sentence( $template[0], null, false );
		}

		return match ( $code ) {
			'ping_requested' => __( 'Ping sent. Reload to check that it arrived.', 'ran-booster' ),
			/* translators: %s: repository provider name. */
			'ping_unsupported' => sprintf( __( '%s does not support test pings. Verification will update on the next push.', 'ran-booster' ), $provider_label ),
			'configured_pending_delivery', 'repaired_pending_delivery' => __( 'Webhook set up. Reload to check that its delivery arrived.', 'ran-booster' ),
			'configuration_confirmed' => __( 'Settings match', 'ran-booster' ),
			/* translators: %s: repository provider name. */
			'configuration_drift' => sprintf( __( 'The webhook settings on %s do not match this site. Run Set up to update them.', 'ran-booster' ), $provider_label ),
			/* translators: %s: repository provider name. */
			'hook_absent' => sprintf( __( 'No webhook for this site is configured on %s.', 'ran-booster' ), $provider_label ),
			/* translators: %s: repository provider name. */
			'removed' => sprintf( __( 'Webhook removed from %s.', 'ran-booster' ), $provider_label ),
			'forbidden' => __( 'You are not permitted to manage this repository webhook. Nothing was changed.', 'ran-booster' ),
			'invalid_request' => __( 'The webhook request was invalid or expired. Nothing was changed; reload this repository and try again.', 'ran-booster' ),
			'invalid_token' => __( 'Select one saved credential, then try again.', 'ran-booster' ),
			'missing_webhook_secret' => __( 'Select a webhook secret, then try again.', 'ran-booster' ),
			'operation_unauthorized' => __( 'Core could not authorize this repository webhook operation. Nothing was changed.', 'ran-booster' ),
			'operation_busy' => __( 'Another webhook operation is already in progress for this repository. Wait for it to finish, then try again.', 'ran-booster' ),
			'permission_denied' => __( 'The selected credential cannot manage webhooks on this repository. Nothing was changed.', 'ran-booster' ),
			/* translators: %s: repository provider name. */
			'credential_rejected' => sprintf( __( '%s rejected the selected credential. Choose a valid credential and try again.', 'ran-booster' ), $provider_label ),
			/* translators: %s: repository provider name. */
			'repository_not_found_or_no_access' => sprintf( __( '%s could not find the repository, or the credential cannot manage its webhooks. Nothing was changed.', 'ran-booster' ), $provider_label ),
			'rate_limited' => 'failed' === $state
				/* translators: %s: repository provider name. */
				? sprintf( __( '%s rate limited the request. Nothing was changed; try again.', 'ran-booster' ), $provider_label )
				/* translators: %s: repository provider name. */
				: sprintf( __( '%s rate limited the request. Wait, then validate; the outcome was not confirmed.', 'ran-booster' ), $provider_label ),
			/* translators: %s: repository provider name. */
			'http_4xx_other' => sprintf( __( '%s rejected the fixed webhook inputs. Nothing was changed.', 'ran-booster' ), $provider_label ),
			'setup_compensated' => __( 'Webhook management could not verify the new remote hook, so it removed it. No webhook was established; setup may be tried again.', 'ran-booster' ),
			'remove_readback_unavailable', 'remove_outcome_unknown' => sprintf(
				/* translators: 1: repository provider name, 2: repository provider name (repeated). */
				__( 'Webhook management could not confirm whether the remote hook was removed. Validate or inspect the hook on %1$s before retrying, or remove the webhook by hand on %2$s.', 'ran-booster' ),
				$provider_label,
				$provider_label
			),
			'ping_request_failed_ambiguous' => __( 'Webhook management could not confirm whether the ping was sent. Validate to try again.', 'ran-booster' ),
			'hook_inventory_unavailable', 'hook_inventory_invalid', 'hook_inventory_incomplete' => __( 'Couldn\'t list this repository\'s webhooks on the Git provider. Nothing was changed. Try again.', 'ran-booster' ),
			'hook_readback_invalid', 'configuration_readback_invalid', 'configuration_readback_mismatch' => __( 'The remote webhook readback did not match expected settings. Inspect the webhook or run Set up before relying on it.', 'ran-booster' ),
			'hook_ownership_mismatch' => __( 'The remote webhook does not match this site. Run Set up before sending a ping.', 'ran-booster' ),
			'record_update_failed' => __( 'The remote webhook operation completed, but Booster could not save its local state. Validate to confirm current state.', 'ran-booster' ),
			'operation_lock_release_failed' => __( 'The webhook operation completed, but Core could not release its coordination lock. Wait for the current request to end, then Validate before retrying.', 'ran-booster' ),
			default => null !== $remediation && strlen( $remediation ) <= 255
				? $remediation
				: __( 'Webhook management could not confirm that the remote webhook operation succeeded. Validate before retrying.', 'ran-booster' ),
		};
	}

	/**
	 * Single source of truth for notice codes carrying an inline recovery link.
	 *
	 * @return array{0:string,1:'secrets'|'webhooks'}|null
	 */
	private function notice_link_template( string $code ): ?array {
		return match ( $code ) {
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'local_profile_release_failed' => array( __( 'The remote webhook was removed, but Booster could not delete the webhook secret it created. Remove it in %1$sWebhook secrets%2$s if unused.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'profile_cleanup_failed' => array( __( 'Webhook setup failed and Booster could not delete the webhook secret it created. Inspect %1$sWebhook secrets%2$s before retrying.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'secret_rollback_failed' => array( __( 'Webhook setup failed and Booster could not restore the previous webhook secret. Inspect %1$sWebhook secrets%2$s before retrying.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'webhook_secret_exists' => array( __( 'A repository webhook secret already exists for this repository. Select it above, or delete it in %1$sWebhook secrets%2$s before creating a new one. Nothing was changed.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'webhook_secret_limit_reached' => array( __( 'This Git provider has reached its webhook secret limit. Select an existing secret, or remove an unused secret in %1$sWebhook secrets%2$s before creating a new one. Nothing was changed.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to Webhook secrets; 2: closing link tag. */
			'secret_preparation_failed' => array( __( 'Booster could not prepare the local webhook secret. Nothing was changed; review %1$sWebhook secrets%2$s and try again.', 'ran-booster' ), 'secrets' ),
			/* translators: 1: opening link tag to the repository webhooks page on the Git provider; 2: closing link tag. */
			'operation_failed' => array( __( 'Webhook management could not confirm the operation outcome. Check the webhook on the %1$sGit provider%2$s, then Validate.', 'ran-booster' ), 'webhooks' ),
			/* translators: 1: opening link tag to the repository webhooks page on the Git provider; 2: closing link tag. */
			'setup_compensation_incomplete' => array( __( 'Webhook management could not verify or safely remove the new remote hook. Check the webhook on the %1$sGit provider%2$s, then Validate.', 'ran-booster' ), 'webhooks' ),
			/* translators: 1: opening link tag to the repository webhooks page on the Git provider; 2: closing link tag. */
			'setup_failed_ambiguous', 'setup_outcome_unknown', 'setup_response_invalid' => array( __( 'Webhook management could not confirm whether setup changed the remote hook. Check the webhook on the %1$sGit provider%2$s, then Validate.', 'ran-booster' ), 'webhooks' ),
			/* translators: 1: opening link tag to the repository webhooks page on the Git provider; 2: closing link tag. */
			'reconfigure_failed_ambiguous', 'reconfigure_readback_unavailable' => array( __( 'Webhook management could not confirm the remote hook state after the update request. Validate or inspect the hook at the %1$sGit provider%2$s before retrying.', 'ran-booster' ), 'webhooks' ),
			default => null,
		};
	}

	public function is_successful_result( string $code ): bool {
		return in_array( $code, array( 'configured_pending_delivery', 'repaired_pending_delivery', 'configuration_confirmed', 'removed' ), true );
	}

	public function provider_settings_url( string $provider_code, string $view ): string {
		return AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code ) . '&view=' . rawurlencode( $view ) );
	}

	/**
	 * Minimal stateless history detail projection for the Management history sidebar
	 * and repository list, derived strictly from passive `last_verified_at`.
	 *
	 * @return list<array{key:string,label:string,value:string,tone?:string,recorded?:bool,state?:string,datetime?:string}>
	 */
	public function history_details( ?string $verified_at ): array {
		$verified = null !== $verified_at;

		return array(
			array(
				'key'      => 'core:webhook-recorded-status',
				'label'    => __( 'Webhook verification', 'ran-booster' ),
				'value'    => $verified ? self::manual_status_label() : __( 'Not verified', 'ran-booster' ),
				'tone'     => $verified ? 'ok' : 'warning',
				'recorded' => $verified,
				'state'    => $verified ? 'configured' : 'not_configured',
			),
			array(
				'key'      => 'core:webhook-last-verified',
				'label'    => __( 'Last verified', 'ran-booster' ),
				'value'    => $verified ? self::format_verified_at( $verified_at ) : __( 'Never', 'ran-booster' ),
				'tone'     => $verified ? '' : 'neutral',
				'datetime' => $verified ? $verified_at : '',
			),
		);
	}

	private function listens( string $code, ?string $ping_code, bool $delivered ): bool {
		if ( $delivered ) {
			return false;
		}

		return 'ping_requested' === $ping_code
			&& ( 'configuration_confirmed' === $code || in_array( $code, self::AWAITING_DELIVERY, true ) );
	}

	/** @return array{class:string,message:string,summary?:string,heading?:string,link_sentence?:string,link_destination?:string} */
	private function settled_result(
		string $code,
		string $provider_label,
		?string $remediation,
		?string $operation,
		string $state,
		bool $delivered,
		?string $ping_code,
		?string $ping_state,
		?string $ping_remediation = null
	): array {
		if ( $delivered && in_array( $code, self::AWAITING_DELIVERY, true ) ) {
			return array(
				'class'   => 'notice-success',
				'message' => self::manual_status_label(),
			);
		}

		if ( in_array( $code, self::AWAITING_DELIVERY, true ) && 'ping_unsupported' === $ping_code ) {
			return array(
				'class'   => 'notice-success',
				'message' => sprintf(
					/* translators: %s: repository provider name. */
					__( 'Webhook set up. %s does not support test pings, so verification will update on the next push.', 'ran-booster' ),
					$provider_label
				),
			);
		}

		if ( in_array( $code, self::AWAITING_DELIVERY, true ) && null !== $ping_code && 'ping_requested' !== $ping_code ) {
			$verb         = __( 'Webhook set up', 'ran-booster' );
			$ping_message = $ping_remediation ?? $remediation;
			$tail         = null !== $ping_message && strlen( $ping_message ) <= 255
				? $ping_message
				: ( 'hook_ownership_mismatch' === $ping_code || 'hook_absent' === $ping_code
					/* translators: %s: repository provider name. */
					? sprintf( __( 'it then changed on %s, so no ping was sent.', 'ran-booster' ), $provider_label )
					: __( 'the ping couldn\'t be sent. Validate to try again.', 'ran-booster' ) );

			return array(
				'class'   => 'notice-warning',
				'message' => sprintf( '%1$s, but %2$s', $verb, lcfirst( $tail ) ),
			);
		}

		unset( $ping_state );

		return $this->result_presentation( $code, $provider_label, $remediation, $operation, $state );
	}

	/** @return array{class:string,message:string,summary?:string,heading?:string,link_sentence?:string,link_destination?:string} */
	private function result_presentation(
		string $code,
		string $provider_label,
		?string $remediation,
		?string $operation,
		string $state
	): array {
		$result = array(
			'class'   => $this->result_notice_class( $code ),
			'message' => $this->notice( $code, $provider_label, $remediation, $operation, $state ),
		);
		if ( 'removed' === $code ) {
			$result['heading'] = __( 'Webhook removed', 'ran-booster' );
			$result['summary'] = $result['message'];
		}

		return $result + $this->link_fields( $code );
	}

	/** @return array{class:string,message:string,summary:string,lines:list<array{label:string,text:string,link_sentence?:string,link_destination?:string}>} */
	private function validation_presentation(
		string $check_code,
		string $ping_code,
		string $provider_label,
		?string $remediation,
		string $check_state,
		?string $ping_state,
		bool $delivered,
		?string $ping_remediation = null
	): array {
		$lines = $this->validation_lines( $check_code, $ping_code, $provider_label, $remediation, $check_state, $ping_state, $ping_remediation ?? $remediation, $delivered );
		$class = 'configuration_confirmed' === $check_code
			? ( 'ping_unsupported' === $ping_code ? 'notice-info' : 'notice-success' )
			: $this->result_notice_class( $check_code );
		if ( 'skipped' !== $ping_code && ! ( $delivered && 'configuration_confirmed' === $check_code && 'ping_requested' === $ping_code ) ) {
			$ping_class = $this->result_notice_class( $ping_code );
			if ( $this->notice_rank( $ping_class ) > $this->notice_rank( $class ) ) {
				$class = $ping_class;
			}
		}

		$summary = 'configuration_confirmed' === $check_code ? $lines[1]['text'] : $lines[0]['text'];

		return array(
			'class'   => $class,
			'message' => implode( ' ', array_column( $lines, 'text' ) ),
			'summary' => $summary,
			'lines'   => $lines,
		);
	}

	private function feedback_key( string $code ): string {
		$normalized = strtolower( (string) preg_replace( '/[^a-z0-9_]+/i', '_', $code ) );
		$normalized = trim( $normalized, '_' );

		return substr( 'webhook_management_' . ( '' !== $normalized ? $normalized : 'result' ), 0, 64 );
	}

	/** @return list<array{label:string,text:string,link_sentence?:string,link_destination?:string}> */
	private function validation_lines(
		string $check_code,
		string $ping_code,
		string $provider_label,
		?string $remediation,
		string $check_state,
		?string $ping_state,
		?string $ping_remediation,
		bool $delivered
	): array {
		$settings_line = array(
			'label' => __( 'Settings', 'ran-booster' ),
			'text'  => 'configuration_confirmed' === $check_code
				? _x( 'Match', 'webhook settings comparison result', 'ran-booster' )
				: $this->notice( $check_code, $provider_label, $remediation, 'validate', $check_state ),
		) + ( 'configuration_confirmed' !== $check_code ? $this->link_fields( $check_code ) : array() );

		$ping_line = array(
			'label' => __( 'Ping', 'ran-booster' ),
			'text'  => 'skipped' === $ping_code
				? ( 'configuration_drift' === $check_code
					? __( 'Skipped because the settings did not match.', 'ran-booster' )
					: __( 'Skipped because the settings were not confirmed.', 'ran-booster' ) )
				: ( 'ping_requested' === $ping_code
					? ( $delivered ? self::manual_status_label() : $this->notice( $ping_code, $provider_label ) )
					: $this->notice( $ping_code, $provider_label, $ping_remediation, 'validate', $ping_state ?? 'failed' ) ),
		) + ( 'skipped' !== $ping_code && 'ping_requested' !== $ping_code ? $this->link_fields( $ping_code ) : array() );

		return array( $settings_line, $ping_line );
	}

	/** @return array{link_sentence?:string,link_destination?:string} */
	private function link_fields( string $code ): array {
		$template = $this->notice_link_template( $code );

		return null === $template
			? array()
			: array(
				'link_sentence'    => $template[0],
				'link_destination' => $template[1],
			);
	}

	private function result_notice_class( string $code ): string {
		if ( 'ping_unsupported' === $code ) {
			return 'notice-info';
		}
		if ( 'ping_requested' === $code || in_array( $code, self::AWAITING_DELIVERY, true ) ) {
			return 'notice-warning';
		}

		return $this->is_successful_result( $code ) ? 'notice-success' : 'notice-error';
	}

	private function notice_rank( string $notice_class ): int {
		return match ( $notice_class ) {
			'notice-success', 'notice-info' => 0,
			'notice-warning' => 1,
			default          => 2,
		};
	}

	/** @return array<string, string> */
	private function disabled_reasons( bool $has_credential, bool $file_mods_disabled, bool $storage_setup_available = false ): array {
		if ( ! $has_credential ) {
			return array_fill_keys( array( 'upsert', 'validate', 'remove' ), __( 'Choose a saved credential', 'ran-booster' ) );
		}
		if ( $storage_setup_available ) {
			$reason = __( 'Secure credential storage is not set up yet.', 'ran-booster' );

			return array(
				'validate' => $reason,
				'remove'   => $reason,
			);
		}
		if ( $file_mods_disabled ) {
			return array(
				'remove' => __( 'File modifications are disabled for this site.', 'ran-booster' ),
			);
		}

		return array();
	}

	/** @return array{callback_url:string,repositories:array<string,array{eligible:bool}>}|null */
	private function readiness_snapshot( string $provider_code ): ?array {
		try {
			$projection = $this->readiness->evaluate( $provider_code );
		} catch ( \Throwable ) {
			return null;
		}
		if ( ! in_array( $projection['site']['status'], array( WebhookReadiness::READY, WebhookReadiness::BLOCKED ), true ) ) {
			return null;
		}

		$repositories = array();
		foreach ( $projection['repositories'] as $repository ) {
			if ( null !== $repository['repository_id'] ) {
				$repositories[ $repository['repository_id'] ] = array( 'eligible' => $repository['eligible'] );
			}
		}

		return array(
			'callback_url' => $projection['site']['callback_url'],
			'repositories' => $repositories,
		);
	}

	/** @return list<array{id:string,label:string}> */
	private function credential_choices( string $provider_code ): array {
		try {
			$choices = $this->readiness->credential_choices( $provider_code );
		} catch ( \Throwable ) {
			return array();
		}
		$normalized = array();
		foreach ( $choices as $choice ) {
			$label = $choice['label'] . ' (' . $choice['kind'] . ')';
			if ( is_string( $choice['destroy_on'] ) ) {
				/* translators: %s: credential removal date. */
				$label .= ' · ' . sprintf( __( 'removes after %s', 'ran-booster' ), $choice['destroy_on'] );
			}
			$normalized[] = array(
				'id'    => $choice['id'],
				'label' => $label,
			);
		}

		return $normalized;
	}

	/** @return list<array{id:string,label:string,scope:string}> */
	private function webhook_profile_choices( string $provider_code, string $repository_id ): array {
		try {
			return $this->readiness->webhook_profile_choices( $provider_code, $repository_id );
		} catch ( \Throwable ) {
			return array();
		}
	}

	/** @param array<string, mixed> $projection */
	private function projection_repository_id( string|int $row_key, array $projection ): ?string {
		$repository_id = $projection['repository_id'] ?? null;

		return is_string( $repository_id ) && '' !== trim( $repository_id )
			? $repository_id
			: ( is_string( $row_key ) && '' !== trim( $row_key ) ? $row_key : null );
	}

	private function panel_url( string $return_url, string $repository_id ): string {
		if ( 1 === preg_match( '/[?&]page=ran-booster-(?:plugins|themes)(?:&|$)/', $return_url ) ) {
			return $return_url;
		}

		return 1 === preg_match( '/[?&]repository=/', $return_url )
			? $return_url
			: $return_url . ( str_contains( $return_url, '?' ) ? '&' : '?' ) . 'repository=' . rawurlencode( $repository_id );
	}

	public static function remove_confirmation_message( string $provider_label ): string {
		/* translators: %s: repository provider name. */
		return sprintf( __( 'Remove this webhook from the repository? Booster will delete the webhook on %s and remove any webhook secret Booster created for it.', 'ran-booster' ), $provider_label );
	}

	public function remove_operation_url( string $provider_code, string $repository_id ): string {
		return $this->operation_url( 'remove', $provider_code, $repository_id );
	}

	private function operation_url( string $operation, string $provider_code, string $repository_id ): string {
		return AdminRoutes::admin_url(
			'admin-post.php?action=' . WebhookManagementController::ADMIN_POST_ACTION
			. '&_wpnonce=' . rawurlencode( wp_create_nonce( 'ran_booster_repository_webhook_' . implode( '_', array( $operation, $provider_code, $repository_id ) ) ) )
		);
	}
}
