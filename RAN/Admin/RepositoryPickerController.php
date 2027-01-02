<?php
/**
 * Admin AJAX/HTMX controller for bounded provider repository browsing in the package picker.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\AdminNotice;
use RAN\Admin\Component\NoticeIcon;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Secrets\CredentialAuthority;
use InvalidArgumentException;
use RAN\Internal\AnonymousLookupCooldown;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLocator;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RuntimeException;
use Throwable;

final class RepositoryPickerController {

	const AJAX_ACTION  = 'ran_booster_list_repositories';
	const NONCE_ACTION = 'ran-booster-repository-picker';

	/** @var (\Closure(): \DateTimeImmutable)|null */
	private ?\Closure $clock;

	/**
	 * @param (callable(): \DateTimeImmutable)|null $clock Testable current UTC time for expiry checks.
	 */
	public function __construct(
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		private PublicRepositoryLookupProfileStore $public_lookup_profiles,
		private ?CredentialExpiryObservationStore $expiry_observations = null,
		?callable $clock = null,
		private ?ProviderSettingsPresenter $provider_settings = null,
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null
	) {
		$this->clock = null === $clock ? null : \Closure::fromCallable( $clock );
	}

	public function handle(): mixed {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->send_picker_response(
				array(
					'success' => false,
					'status'  => 403,
					'data'    => array(
						'message' => __( 'You are not allowed to browse Git providers.', 'ran-booster' ),
					),
				),
				'lookup'
			);
		}

		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			return $this->send_picker_response(
				array(
					'success' => false,
					'status'  => 403,
					'data'    => array(
						'message' => __( 'The repository picker session expired. Reload this page and try again.', 'ran-booster' ),
					),
				),
				'lookup'
			);
		}

		$post_str = static function ( string $field ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() verified self::NONCE_ACTION above.
			return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';
		};
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() verified self::NONCE_ACTION above.
		$provider_input = isset( $_POST['provider'] ) ? wp_unslash( $_POST['provider'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() verified self::NONCE_ACTION above.
		$mode_input = isset( $_POST['mode'] ) ? wp_unslash( $_POST['mode'] ) : 'authenticated';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() verified self::NONCE_ACTION above.
		$owner_input = isset( $_POST['owner'] ) ? wp_unslash( $_POST['owner'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() verified self::NONCE_ACTION above.
		$repository_input = isset( $_POST['repository'] ) ? wp_unslash( $_POST['repository'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() verified self::NONCE_ACTION above.
		$credential_input = isset( $_POST['credential_id'] ) ? wp_unslash( $_POST['credential_id'] ) : '';
		$mode_key         = is_string( $mode_input ) ? sanitize_key( $mode_input ) : 'lookup';

		if ( 'provider_switch' === $mode_key ) {
			$provider_str = is_string( $provider_input ) ? $provider_input : '';
			$switch       = $this->render_provider_switch_response( $provider_str, sanitize_text_field( $post_str( 'selected_credential_id' ) ) );
			if ( AdminHttpTransport::is_htmx_request() ) {
				AdminHttpTransport::send_htmx_ajax_html( $switch['status'], $switch['html'] );
			}

			return $switch['status'] >= 200 && $switch['status'] < 300
				? wp_send_json_success( array( 'provider' => $provider_str ), $switch['status'] )
				: wp_send_json_error( array( 'message' => __( 'The selected Git provider is not available.', 'ran-booster' ) ), $switch['status'] );
		}

		$result       = $this->dispatch( $provider_input, $mode_input, $owner_input, $repository_input, $credential_input );
		$package_type = sanitize_key( $post_str( 'package_type' ) );

		return $this->send_picker_response(
			$result,
			$mode_key,
			array(
				'provider'          => is_string( $provider_input ) ? $provider_input : '',
				'repository'        => is_string( $repository_input ) ? trim( $repository_input ) : '',
				'return_page'       => sanitize_key( $post_str( 'return_page' ) ),
				'return_connect'    => sanitize_text_field( $post_str( 'return_connect' ) ),
				'return_relink'     => sanitize_text_field( $post_str( 'return_relink' ) ),
				'update_uri_locked' => '1' === $post_str( 'update_uri_locked' ),
				'package_type'      => in_array( $package_type, array( 'plugin', 'theme' ), true ) ? $package_type : '',
				'subdirectory'      => trim( $post_str( 'subdirectory' ), " \t/" ),
				'connect'           => $post_str( 'connect' ),
			)
		);
	}

	/**
	 * Render the repository "not found or private" field error inner HTML shared by no-JS and HTMX flows.
	 */
	public static function render_not_found_error_html( string $add_credential_url, bool $update_uri_locked ): string {
		$not_found_lead         = '<strong>' . esc_html__( 'Not found, or private.', 'ran-booster' ) . '</strong>';
		$repository_access_link = '<a href="#ran-booster-credential-id" data-ran-booster-focus-credential>' . esc_html__( 'Repository access', 'ran-booster' ) . '</a>';
		if ( '' !== $add_credential_url ) {
			$add_credential_link = '<a href="' . esc_url( $add_credential_url ) . '" data-ran-booster-credential-return-link="add">' . esc_html__( 'add a credential', 'ran-booster' ) . '</a>';
			$template            = $update_uri_locked
				/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
				? esc_html__( '%1$s Choose or %2$s in %3$s.', 'ran-booster' )
				/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
				: esc_html__( '%1$s Check the name, or choose or %2$s in %3$s.', 'ran-booster' );

			return wp_kses_post( sprintf( $template, $not_found_lead, $add_credential_link, $repository_access_link ) );
		}

		$template = $update_uri_locked
			/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
			? esc_html__( '%1$s Choose a credential in %2$s.', 'ran-booster' )
			/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
			: esc_html__( '%1$s Check the name, or choose a credential in %2$s.', 'ran-booster' );

		return wp_kses_post( sprintf( $template, $not_found_lead, $repository_access_link ) );
	}

	/**
	 * Render the credential field error inner HTML shared by no-JS and HTMX flows.
	 */
	public static function render_credential_error_html(
		string $reason,
		string $message,
		string $replace_credential_url,
		string $credential_id,
		string $credential_label,
		string $expired_on
	): string {
		if ( '' === $replace_credential_url || ! in_array( $reason, array( 'credential_rejected', 'credential_expired' ), true ) ) {
			return esc_html( $message );
		}
		$replace_link = '<a href="' . esc_url( $replace_credential_url ) . '" data-ran-booster-credential-return-link="replace" data-credential-id="' . esc_attr( $credential_id ) . '">' . esc_html__( 'Replace it', 'ran-booster' ) . '</a>';
		if ( 'credential_expired' === $reason ) {
			$lead = '' !== $expired_on
				? '<strong>' . sprintf(
					/* translators: 1: credential label, 2: expiry date in YYYY-MM-DD format. */
					esc_html__( '%1$s expired %2$s.', 'ran-booster' ),
					esc_html( $credential_label ),
					esc_html( $expired_on )
				) . '</strong>'
				: '<strong>' . sprintf(
					/* translators: %s: credential label. */
					esc_html__( '%s has expired.', 'ran-booster' ),
					esc_html( $credential_label )
				) . '</strong>';
		} else {
			$lead = '<strong>' . sprintf(
				/* translators: %s: credential label. */
				esc_html__( '%s was rejected.', 'ran-booster' ),
				esc_html( $credential_label )
			) . '</strong>';
		}

		return wp_kses_post(
			sprintf(
				/* translators: 1: bold credential failure lead, 2: "Replace it" link. */
				esc_html__( '%1$s %2$s, or choose another.', 'ran-booster' ),
				$lead,
				$replace_link
			)
		);
	}

	/**
	 * Render repository browse list buttons shared by no-JS and HTMX picker flows.
	 *
	 * @param array<mixed> $repositories
	 */
	public static function render_repository_list_items_html( array $repositories, bool $enhanced_buttons = false ): string {
		$items = '';
		foreach ( $repositories as $listed_repository ) {
			if ( ! is_array( $listed_repository ) || ! is_string( $listed_repository['locator'] ?? null ) ) {
				continue;
			}
			$locator         = $listed_repository['locator'];
			$is_private      = ! empty( $listed_repository['private'] );
			$default_branch  = is_string( $listed_repository['default_branch'] ?? null ) ? $listed_repository['default_branch'] : '';
			$cred_id         = is_string( $listed_repository['credential_id'] ?? null ) ? $listed_repository['credential_id'] : '';
			$cred_label      = is_string( $listed_repository['credential_label'] ?? null ) ? $listed_repository['credential_label'] : '';
			$repo_id         = is_string( $listed_repository['provider_repository_id'] ?? null ) ? $listed_repository['provider_repository_id'] : '';
			$identity_source = is_string( $listed_repository['identity_source'] ?? null ) ? $listed_repository['identity_source'] : '';
			$details_parts   = array( $is_private ? __( 'Private', 'ran-booster' ) : __( 'Public', 'ran-booster' ) );
			if ( '' !== $default_branch ) {
				$details_parts[] = $default_branch;
			}
			if ( '' !== $cred_label ) {
				$details_parts[] = $cred_label;
			}
			$package_slug = is_string( $listed_repository['package_slug'] ?? null ) ? $listed_repository['package_slug'] : '';
			$filter_text  = strtolower(
				'' !== $package_slug && ! str_contains( strtolower( $locator ), strtolower( $package_slug ) )
					? $locator . ' ' . $package_slug
					: $locator
			);
			$attrs        = $enhanced_buttons
				? 'type="button"'
				: 'type="submit" name="ran_booster[select_repository]" value="' . esc_attr( $locator ) . '" formnovalidate';
			$items       .= '<button ' . $attrs
				. ' class="ran-booster-repository-picker__repository"'
				. ' data-ran-booster-repo-locator="' . esc_attr( $locator ) . '"'
				. ' data-ran-booster-repo-id="' . esc_attr( $repo_id ) . '"'
				. ' data-ran-booster-repo-identity-source="' . esc_attr( $identity_source ) . '"'
				. ' data-ran-booster-repo-default-branch="' . esc_attr( $default_branch ) . '"'
				. ' data-ran-booster-repo-credential-id="' . esc_attr( $cred_id ) . '"'
				. ' data-ran-booster-repo-credential-label="' . esc_attr( $cred_label ) . '"'
				. ' data-ran-booster-repo-private="' . ( $is_private ? '1' : '0' ) . '"'
				. ' data-ran-booster-repo-filter-text="' . esc_attr( $filter_text ) . '">'
				. '<span class="ran-booster-repository-picker__repository-name">' . esc_html( $locator ) . '</span>'
				. '<span class="ran-booster-repository-picker__repository-details">' . esc_html( implode( ' · ', $details_parts ) ) . '</span>'
				. '</button>';
		}

		return $items;
	}

	/**
	 * Render the "Already managed by Booster" lookup match notice shared by no-JS and HTMX flows.
	 */
	public static function render_managed_match_notice_html( string $name, string $url ): string {
		$body = '<p>' . esc_html__( 'Already managed by Booster.', 'ran-booster' )
			. ' <a href="' . esc_url( $url ) . '">'
			. esc_html( sprintf( /* translators: %s: plugin or theme name. */ _x( 'Manage %s', 'package name', 'ran-booster' ), $name ) )
			. '</a></p>'
			. '<p>'
			. esc_html__( 'Installing from a subdirectory?', 'ran-booster' ) . ' '
			. '<a href="#ran-booster-repository-subdirectory" data-ran-booster-managed-match-subfolder>'
			. esc_html__( 'Open Advanced: branch and subdirectory', 'ran-booster' )
			. '</a>, '
			. esc_html__( 'enter a repository subdirectory, then select Look up again before installing.', 'ran-booster' )
			. '</p>';

		return AdminNotice::markup( 'info', $body, array( 'classes' => array( 'ran-booster-repository-lookup__match' ) ) );
	}

	/**
	 * Render a declarative HTMX OOB fragment set for switching the Git provider on the Create form.
	 *
	 * @internal
	 * @return array{status: int, html: string}
	 */
	public function render_provider_switch_response( string $provider_input, string $selected_id = '' ): array {
		try {
			$provider_code    = ProviderCode::parse( $provider_input );
			$provider_options = $this->resolve_provider_switch_options( $provider_code );
		} catch ( InvalidProviderCode | UnknownProvider ) {
			$provider_code    = null;
			$provider_options = array();
		}

		$selected_option = null;
		foreach ( $provider_options as $option ) {
			if ( null !== $provider_code && ( $option['code'] ?? '' ) === $provider_code->value ) {
				$selected_option = $option;
				break;
			}
		}
		if ( null === $provider_code || null === $selected_option ) {
			return array(
				'status' => 400,
				'html'   => $this->render_htmx_response(
					array(
						'success' => false,
						'status'  => 400,
						'data'    => array(
							'reason'  => 'provider_unavailable',
							'message' => __( 'The selected Git provider is not available.', 'ran-booster' ),
						),
					),
					'provider_switch',
					array( 'provider' => $provider_input )
				),
			);
		}

		$resolved_id = '';
		foreach ( is_array( $selected_option['credential_profiles'] ?? null ) ? $selected_option['credential_profiles'] : array() as $profile ) {
			if ( '' !== $selected_id && ( $profile['id'] ?? '' ) === $selected_id ) {
				$resolved_id = $selected_id;
				break;
			}
		}

		$attrs        = array(
			'data-ran-booster-picker-response'        => '1',
			'data-ran-booster-picker-ok'              => '1',
			'data-ran-booster-picker-mode'            => 'provider_switch',
			'data-ran-booster-picker-field'           => 'provider_switch',
			'data-ran-booster-provider-code'          => $provider_code->value,
			'data-ran-booster-provider-available'     => ! empty( $selected_option['available'] ) ? '1' : '0',
			'data-ran-booster-provider-browse'        => ! empty( $selected_option['browse'] ) ? '1' : '0',
			'data-ran-booster-provider-webhooks'      => ! empty( $selected_option['webhooks'] ) ? '1' : '0',
			'data-ran-booster-provider-list-branches' => ! empty( $selected_option['list_branches'] ) ? '1' : '0',
		);
		$trust_notice = is_string( $selected_option['trust_notice'] ?? null ) ? $selected_option['trust_notice'] : '';
		$oob          = $this->render_credential_field_oob( $provider_code->value, $provider_options, $selected_option, $resolved_id )
			. AdminNotice::markup(
				'info',
				'<p data-ran-booster-provider-trust-notice-text>' . esc_html( $trust_notice ) . '</p>',
				array(
					'id'         => 'ran-booster-provider-trust-notice',
					'classes'    => array( 'ran-booster-settings-fields__notice' ),
					'attributes' => array(
						'data-ran-booster-provider-trust-notice' => true,
						'hidden'      => '' === $trust_notice,
						'hx-swap-oob' => 'outerHTML',
					),
				)
			)
			. self::oob_field_error( 'ran-booster-repository-name-error', 'repository', false )
			. '<div id="ran-booster-repository-picker-list" class="ran-booster-repository-picker__list" aria-busy="false" hx-swap-oob="innerHTML"></div>';

		return array(
			'status' => 200,
			'html'   => '<div' . self::format_html_attributes( $attrs ) . '></div>' . $oob,
		);
	}

	/**
	 * Render a declarative HTMX HTML fragment (with OOB updates) for repository lookup or browse outcomes.
	 *
	 * @internal
	 * @param array{success: bool, status: int, data: array<string, mixed>} $result
	 * @param array<string, mixed>                                          $context
	 */
	public function render_htmx_response( array $result, string $mode, array $context = array() ): string {
		$data     = $result['data'];
		$success  = $result['success'];
		$reason   = is_string( $data['reason'] ?? null ) ? $data['reason'] : '';
		$message  = is_string( $data['message'] ?? null ) ? $data['message'] : '';
		$attrs    = array(
			'data-ran-booster-picker-response' => '1',
			'data-ran-booster-picker-ok'       => $success ? '1' : '0',
			'data-ran-booster-picker-mode'     => $mode,
			'data-ran-booster-picker-reason'   => $reason,
		);
		$body     = '';
		$repo_oob = self::oob_field_error( 'ran-booster-repository-name-error', 'repository', false );
		$cred_oob = self::oob_field_error( 'ran-booster-credential-id-error', 'credential', false );
		$list_oob = '<div id="ran-booster-repository-picker-list" class="ran-booster-repository-picker__list" aria-busy="false" hx-swap-oob="innerHTML"></div>';

		if ( $success && 'lookup' === $mode ) {
			$repo                                   = is_array( $data['repository'] ?? null ) ? $data['repository'] : array();
			$repo_provider                          = is_string( $repo['provider'] ?? null ) && '' !== $repo['provider']
				? $repo['provider']
				: ( is_string( $context['provider'] ?? null ) ? $context['provider'] : '' );
			$repo_id                                = is_string( $repo['provider_repository_id'] ?? null ) ? $repo['provider_repository_id'] : '';
			$attrs['data-ran-booster-picker-field'] = 'status';
			$attrs['data-ran-booster-picker-announcement']   = __( 'Repository found.', 'ran-booster' );
			$attrs['data-ran-booster-repo-locator']          = is_string( $repo['locator'] ?? null ) ? $repo['locator'] : '';
			$attrs['data-ran-booster-repo-id']               = $repo_id;
			$attrs['data-ran-booster-repo-identity-source']  = is_string( $repo['identity_source'] ?? null ) ? $repo['identity_source'] : '';
			$attrs['data-ran-booster-repo-default-branch']   = is_string( $repo['default_branch'] ?? null ) ? $repo['default_branch'] : '';
			$attrs['data-ran-booster-repo-credential-id']    = is_string( $repo['credential_id'] ?? null ) ? $repo['credential_id'] : '';
			$attrs['data-ran-booster-repo-credential-label'] = is_string( $repo['credential_label'] ?? null ) ? $repo['credential_label'] : '';
			$attrs['data-ran-booster-repo-private']          = ! empty( $repo['private'] ) ? '1' : '0';
			$body = '<p class="ran-booster-repository-lookup__found">' . esc_html__( 'Repository found.', 'ran-booster' ) . '</p>';

			$managed_match = $this->resolve_managed_match(
				is_string( $context['package_type'] ?? null ) ? $context['package_type'] : '',
				$repo_provider,
				$repo_id,
				is_string( $context['subdirectory'] ?? null ) ? $context['subdirectory'] : '',
				is_string( $context['connect'] ?? null ) ? $context['connect'] : ''
			);
			if ( null !== $managed_match ) {
				$attrs['data-ran-booster-match-kind'] = 'managed';
				$attrs['data-ran-booster-match-name'] = $managed_match['name'];
				$attrs['data-ran-booster-match-url']  = $managed_match['url'];
				$body                                .= self::render_managed_match_notice_html( $managed_match['name'], $managed_match['url'] );
			}
		} elseif ( $success ) {
			$repositories = is_array( $data['repositories'] ?? null ) ? $data['repositories'] : array();
			$count        = count( $repositories );
			$partial      = ! empty( $data['partial'] ) && '' !== $message ? $message : '';
			$count_text   = sprintf(
				/* translators: %d is the number of repositories. */
				_n( '%d repository', '%d repositories', $count, 'ran-booster' ),
				$count
			);
			$status_text                                      = '' !== $partial ? $count_text . '. ' . $partial : $count_text;
			$attrs['data-ran-booster-picker-field']           = 'list';
			$attrs['data-ran-booster-picker-count']           = (string) $count;
			$attrs['data-ran-booster-picker-status-text']     = $status_text;
			$attrs['data-ran-booster-picker-partial-message'] = $partial;
			$attrs['data-ran-booster-picker-announcement']    = $status_text;
			$list_html                                        = 0 === $count
				? '<p class="ran-booster-repository-picker__empty">' . esc_html__( 'No repositories were found for that filter.', 'ran-booster' ) . '</p>'
				: self::render_repository_list_items_html( $repositories, true );
			$list_oob = '<p id="ran-booster-repository-picker-status" class="ran-booster-repository-picker__status" hx-swap-oob="innerHTML">' . esc_html( $status_text ) . '</p>'
				. '<div id="ran-booster-repository-picker-list" class="ran-booster-repository-picker__list" aria-busy="false" hx-swap-oob="innerHTML">' . $list_html . '</div>';
		} else {
			$field                                  = is_string( $data['field'] ?? null ) ? $data['field'] : '';
			$attrs['data-ran-booster-picker-field'] = '' !== $field ? $field : 'status';
			$provider_str                           = is_string( $context['provider'] ?? null ) ? $context['provider'] : '';
			if ( 'repository' === $field && 'repository_not_found_or_no_access' === $reason ) {
				$error_html                                    = self::render_not_found_error_html(
					$this->build_credential_return_url( $provider_str, 'add', '', $context ),
					! empty( $context['update_uri_locked'] )
				);
				$attrs['data-ran-booster-picker-announcement'] = wp_strip_all_tags( $error_html );
				$repo_oob                                      = self::oob_field_error( 'ran-booster-repository-name-error', 'repository', true, '', $error_html );
			} elseif ( 'repository' === $field ) {
				$text = '' !== $message ? $message : __( 'Enter a repository in owner/repo format.', 'ran-booster' );
				$attrs['data-ran-booster-picker-announcement'] = $text;
				$repo_oob                                      = self::oob_field_error( 'ran-booster-repository-name-error', 'repository', true, $text );
			} elseif ( 'credential' === $field ) {
				$cred_id                                       = is_string( $data['credential_id'] ?? null ) ? $data['credential_id'] : '';
				$replace_url                                   = ! empty( $data['credential_editable'] ) && '' !== $cred_id
					? $this->build_credential_return_url( $provider_str, 'replace', $cred_id, $context )
					: '';
				$error_html                                    = self::render_credential_error_html(
					$reason,
					$message,
					$replace_url,
					$cred_id,
					is_string( $data['credential_label'] ?? null ) ? $data['credential_label'] : '',
					is_string( $data['expired_on'] ?? null ) ? $data['expired_on'] : ''
				);
				$attrs['data-ran-booster-picker-announcement'] = wp_strip_all_tags( $error_html );
				$cred_oob                                      = self::oob_field_error( 'ran-booster-credential-id-error', 'credential', true, '', $error_html );
			} else {
				$text = '' !== $message
					? $message
					: ( 'lookup' === $mode
						? __( 'Repository lookup failed. Please try again.', 'ran-booster' )
						: __( 'Repository browsing failed. Please try again.', 'ran-booster' ) );
				$body = AdminNotice::markup( 'error', '<p>' . esc_html( $text ) . '</p>', array( 'classes' => array( 'ran-booster-repository-lookup__error-notice' ) ) );
				$attrs['data-ran-booster-picker-announcement'] = $text;
			}
		}

		return '<div' . self::format_html_attributes( $attrs ) . '>' . $body . '</div>' . $repo_oob . $cred_oob . $list_oob;
	}

	/** @param array<string, string> $attrs */
	private static function format_html_attributes( array $attrs ): string {
		$html = '';
		foreach ( $attrs as $name => $value ) {
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}

		return $html;
	}

	private static function oob_field_error( string $id, string $field, bool $visible, string $message = '', ?string $message_html = null ): string {
		return NoticeIcon::validity_indicator_markup(
			$id,
			$visible ? $message : '',
			field: $field,
			hidden: ! $visible,
			message_html: $visible ? $message_html : null,
			attributes: array( 'hx-swap-oob' => 'outerHTML' )
		);
	}

	/**
	 * Resolve a unique already-managed package match for the looked-up repository and subdirectory.
	 *
	 * @return array{name: string, url: string}|null
	 */
	private function resolve_managed_match(
		string $package_type,
		string $provider_code,
		string $repository_id,
		string $subdirectory,
		string $connect
	): ?array {
		if ( '' !== $connect || '' === $repository_id || '' === $provider_code ) {
			return null;
		}
		$folder = trim( $subdirectory, " \t/" );
		try {
			$packages = match ( $package_type ) {
				'plugin' => $this->plugins?->all_booster_plugins(),
				'theme'  => $this->themes?->all_booster_themes(),
				default  => null,
			};
		} catch ( Throwable ) {
			return null;
		}
		if ( null === $packages ) {
			return null;
		}
		$matches = array_values(
			array_filter(
				$packages,
				static fn ( \RAN\Package $package ): bool => (string) $package->get_provider_code() === $provider_code
					&& (string) $package->get_provider_repository_id() === $repository_id
					&& trim( (string) $package->get_subdirectory(), " \t/" ) === $folder
			)
		);
		if ( 1 !== count( $matches ) || '' === (string) $matches[0]->get_identifier() ) {
			return null;
		}
		$package_view = 'theme' === $package_type ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();

		return array(
			'name' => $matches[0]->get_display_name(),
			'url'  => add_query_arg(
				array(
					'page'    => $package_view->get_page_slug(),
					'package' => rawurlencode( (string) $matches[0]->get_identifier() ),
				),
				$package_view->get_admin_url()
			),
		);
	}

	/**
	 * Build display-safe provider options for provider switch OOB fragments.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function resolve_provider_switch_options( ProviderCode $provider_code ): array {
		if ( null !== $this->provider_settings ) {
			return ProviderSettingsPresenter::package_choices(
				$this->provider_settings->build_package_form( $provider_code->value )
			)['providers'];
		}

		$provider = $this->providers->get( $provider_code );
		$metadata = $this->providers->metadata()[ $provider_code->value ] ?? null;
		$admin    = $metadata?->admin;
		$profiles = array();
		if ( null !== $admin && CredentialAuthority::held() ) {
			try {
				$raw_profiles = $this->secrets->credential_profiles( $provider_code );
			} catch ( SecretsStorageUnavailable ) {
				$raw_profiles = array();
			}
			foreach ( $raw_profiles as $profile ) {
				$kind       = $admin->get_credential_kind( $profile['kind'] );
				$profiles[] = array(
					'id'         => $profile['id'],
					'label'      => $profile['label'],
					'kind'       => $profile['kind'],
					'kind_label' => null !== $kind ? $kind->short_label : $profile['kind'],
					'detail'     => '',
					'source'     => $profile['source'],
					'configured' => $profile['configured'],
				);
			}
		}
		$example = $admin?->setup?->credential_example;

		return array(
			array(
				'code'                       => $provider_code->value,
				'available'                  => true,
				'browse'                     => $provider instanceof RepositoryBrowser,
				'webhooks'                   => $provider instanceof WebhookNormalizer,
				'list_branches'              => $provider instanceof RepositoryBranchLister,
				'credential_example'         => is_string( $example ) && '' !== $example ? $example : __( 'an access token', 'ran-booster' ),
				'credential_permission_hint' => is_string( $admin?->setup?->credential_permission_hint ) ? $admin->setup->credential_permission_hint : '',
				'trust_notice'               => null,
				'credential_profiles'        => $profiles,
			),
		);
	}

	/**
	 * Render `#ran-booster-credential-field` as an OOB fragment by reusing the canonical credential field view.
	 *
	 * @param list<array<string, mixed>> $provider_options
	 * @param array<string, mixed>       $selected_provider_option
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Caller-bound variables read by views/packages/fields/credential.php.
	private function render_credential_field_oob(
		string $provider_code,
		array $provider_options,
		array $selected_provider_option,
		string $selected_id
	): string {
		$selected_credential_id = $selected_id;
		$repository_read_only   = false;
		$credential_field_oob   = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/credential.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param array{success: bool, status: int, data: array<string, mixed>} $result
	 * @param array<string, mixed>                                          $context
	 */
	private function send_picker_response( array $result, string $mode, array $context = array() ): mixed {
		if ( ! AdminHttpTransport::is_htmx_request() ) {
			return $result['success']
				? wp_send_json_success( $result['data'], $result['status'] )
				: wp_send_json_error( $result['data'], $result['status'] );
		}

		AdminHttpTransport::send_htmx_ajax_html(
			$result['status'],
			$this->render_htmx_response( $result, $mode, $context )
		);
	}

	/** @param array<string, mixed> $context */
	private function build_credential_return_url( string $provider_input, string $action, string $credential_id, array $context ): string {
		if ( ! CredentialAuthority::held() ) {
			return '';
		}
		try {
			$provider_code = ProviderCode::parse( $provider_input );
		} catch ( InvalidProviderCode ) {
			return '';
		}
		$admin = ( $this->providers->metadata()[ $provider_code->value ] ?? null )?->admin;
		if ( null === $admin || array() === $admin->credential_kinds ) {
			return '';
		}
		$base = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
			. '?page=ran-booster&tab=' . rawurlencode( $provider_code->value ) . '&view=credentials';
		$args = 'replace' === $action
			? array( 'replace_credential' => rawurlencode( $credential_id ) )
			: array( 'add_credential' => '1' );
		if ( is_string( $context['return_page'] ?? null ) && '' !== $context['return_page'] ) {
			$args['return_page'] = rawurlencode( $context['return_page'] );
		}
		$repo = is_string( $context['repository'] ?? null ) ? trim( $context['repository'] ) : '';
		if ( '' !== $repo && self::is_valid_lookup_locator( $repo ) ) {
			$args['return_repository'] = rawurlencode( $repo );
		}
		if ( is_string( $context['return_relink'] ?? null ) && '' !== $context['return_relink'] ) {
			$args['return_relink'] = rawurlencode( $context['return_relink'] );
		} elseif ( is_string( $context['return_connect'] ?? null ) && '' !== $context['return_connect'] ) {
			$args['return_connect'] = rawurlencode( $context['return_connect'] );
		}

		return add_query_arg( $args, $base ) . '#ran-booster-credential-editor';
	}

	/**
	 * Execute a single-repository lookup or browse for either the AJAX endpoint or no-JS fallback.
	 *
	 * Lookup credential order:
	 * 1. Chosen credential in Repository access (no fallback to anonymous on 404 or any failure).
	 * 2. Site's optional Lookup credential (public repositories only, when user holds credential authority).
	 * 3. Anonymous.
	 *
	 * @internal
	 * @return array{success: bool, status: int, data: array<string, mixed>}
	 */
	public function dispatch(
		mixed $provider_input,
		mixed $mode_input,
		mixed $owner_input = '',
		mixed $repository_input = '',
		mixed $credential_input = ''
	): array {
		$provider_name     = '';
		$mode              = '';
		$active_credential = null;
		$anonymous         = true;
		$operation         = 'repository_browse';

		try {
			$provider_code = ProviderCode::parse( is_string( $provider_input ) ? $provider_input : '' );
			$provider_name = $provider_code->value;
			$mode          = is_string( $mode_input ) ? sanitize_key( $mode_input ) : '';

			if ( 'lookup' === $mode ) {
				$operation = 'repository_lookup';
				return $this->run_lookup( $provider_code, $repository_input, $credential_input, $active_credential, $anonymous );
			}

			if ( 'public' === $mode ) {
				$owner                = is_string( $owner_input ) ? trim( $owner_input ) : '';
				$chosen_credential_id = $this->credential_id( $credential_input, true );
				$credential_id        = null;
				$provider_instance    = $this->providers->get( $provider_code );
				$supports_cred_public = $provider_instance instanceof RepositoryBrowser
					&& null !== $provider_instance->get_public_repository_browse_metadata();

				if ( '' !== $chosen_credential_id && $supports_cred_public ) {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return $this->refuse_credential_authority( $provider_name, 'repository_browse' );
					}
					$profile = $this->credential_profile_for_request( $provider_code, $chosen_credential_id );
					if ( null === $profile || empty( $profile['profile']['configured'] ) ) {
						return array(
							'success' => false,
							'status'  => 400,
							'data'    => array(
								'reason'  => 'credential_missing',
								'field'   => 'credential',
								'message' => __( 'The selected credential is no longer available. Choose another.', 'ran-booster' ),
							),
						);
					}
					$active_credential = $profile;
					$expired           = $this->expired_credential_result( $provider_code, $profile );
					if ( null !== $expired ) {
						return $expired;
					}
					$credential_id = $chosen_credential_id;
				} elseif ( '' === $chosen_credential_id ) {
					$site_lookup = $this->resolve_site_lookup_profile( $provider_code );
					if ( null !== $site_lookup ) {
						$active_credential = $site_lookup;
						$expired           = $this->expired_credential_result( $provider_code, $site_lookup );
						if ( null !== $expired ) {
							return $expired;
						}
						$credential_id = $site_lookup['id'];
					}
				}

				$anonymous = null === $credential_id;
				if ( $anonymous ) {
					$cooldown = $this->anonymous_cooldown_result( $provider_name, 'repository_browse' );
					if ( null !== $cooldown ) {
						return $cooldown;
					}
				}
				$browser = $this->providers->require_capability( $provider_code, RepositoryBrowser::class );
				if ( null !== $credential_id && null === $browser->get_public_repository_browse_metadata() ) {
					throw UnsupportedProviderCapability::for_provider();
				}
				$result = $browser->browse_repositories(
					RepositoryBrowseRequest::public_owner(
						$owner,
						$credential_id
					)
				);
			} elseif ( 'accessible' === $mode ) {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return $this->refuse_credential_authority( $provider_name, 'repository_browse' );
				}
				$browser       = $this->providers->require_capability( $provider_code, RepositoryBrowser::class );
				$credential_id = $this->credential_id( $credential_input, false );
				$anonymous     = false;
				$profile       = $this->credential_profile_for_request( $provider_code, $credential_id );
				if ( null === $profile || empty( $profile['profile']['configured'] ) ) {
					return array(
						'success' => false,
						'status'  => 400,
						'data'    => array(
							'reason'  => 'credential_missing',
							'field'   => 'credential',
							'message' => __( 'The selected credential is no longer available. Choose another.', 'ran-booster' ),
						),
					);
				}
				$active_credential = $profile;
				$expired           = $this->expired_credential_result( $provider_code, $profile );
				if ( null !== $expired ) {
					return $expired;
				}
				$owner  = is_string( $owner_input ) ? trim( $owner_input ) : '';
				$result = $this->browse_accessible_repositories(
					$browser,
					$provider_code,
					$credential_id,
					$owner
				);
			} else {
				throw new RuntimeException( 'Unknown repository picker mode.', 400 );
			}

			$repositories = $result->repositories;
			foreach ( $repositories as $repository ) {
				if ( ! $repository->provider->equals( $provider_code ) ) {
					throw new RuntimeException( 'Repository provider returned mismatched repository identity.', 502 );
				}

				if ( 'public' === $mode && ( $repository->private || null !== $repository->credential_id ) ) {
					throw new RuntimeException( 'Repository provider returned a non-public repository.', 502 );
				}
			}

			return array(
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'repositories' => array_map(
						static fn ( RepositoryDescriptor $repository ): array => $repository->to_array(),
						$repositories
					),
					'partial'      => $result->is_partial(),
					'message'      => $this->partial_message( $result, $this->providers->metadata()[ $provider_name ]->label ?? '' ),
				),
			);
		} catch ( SecretsStorageUnavailable ) {
			return array(
				'success' => false,
				'status'  => 409,
				'data'    => array(
					'reason'  => 'credential_store_unavailable',
					'message' => __( 'Encrypted credential storage is unavailable. Restore the matching sidecar and site key, then try again.', 'ran-booster' ),
				),
			);
		} catch ( InvalidProviderCode | UnknownProvider ) {
			return array(
				'success' => false,
				'status'  => 400,
				'data'    => array(
					'reason'  => 'provider_unavailable',
					'message' => __( 'The selected Git provider is not available.', 'ran-booster' ),
				),
			);
		} catch ( UnsupportedProviderCapability ) {
			return array(
				'success' => false,
				'status'  => 501,
				'data'    => array(
					'reason'  => 'unsupported_capability',
					'message' => __( 'The selected Git provider does not support repository browsing.', 'ran-booster' ),
				),
			);
		} catch ( InvalidArgumentException $exception ) {
			$status = (int) $exception->getCode();
			if ( $status < 400 || $status > 599 ) {
				$status = 400;
			}

			return array(
				'success' => false,
				'status'  => $status,
				'data'    => array(
					'reason'  => 'invalid_request',
					'message' => $this->error_message_for_status( $status ),
				),
			);
		} catch ( RuntimeException $exception ) {
			return $this->classify_runtime_failure( $exception, $operation, $provider_name, $mode, $anonymous, $active_credential );
		} catch ( Throwable $exception ) {
			BoosterLogger::log_provider_failure(
				'repository_lookup' === $operation ? 'repository lookup failed' : 'repository browse failed',
				$exception,
				array(
					'operation' => $operation,
					'provider'  => $provider_name,
				)
			);

			return array(
				'success' => false,
				'status'  => 500,
				'data'    => array(
					'reason'  => 'provider_failed',
					'message' => 'repository_lookup' === $operation
						? __( 'Repository lookup failed. Please try again.', 'ran-booster' )
						: __( 'Repository browsing failed. Please try again.', 'ran-booster' ),
				),
			);
		}
	}

	/**
	 * @param array{id: string, label: string, editable: bool, profile: array<string, mixed>}|null $active_credential
	 * @return array{success: bool, status: int, data: array<string, mixed>}
	 */
	private function run_lookup(
		ProviderCode $provider_code,
		mixed $repository_input,
		mixed $credential_input,
		?array &$active_credential,
		bool &$anonymous
	): array {
		$provider_name = $provider_code->value;
		$repository    = is_string( $repository_input ) ? trim( $repository_input ) : '';
		if ( ! self::is_valid_lookup_locator( $repository ) ) {
			return self::invalid_repository_format_result();
		}

		$chosen_credential_id = $this->credential_id( $credential_input, true );
		$public_only          = false;

		if ( '' !== $chosen_credential_id ) {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return $this->refuse_credential_authority( $provider_name, 'repository_lookup' );
			}
			$profile = $this->credential_profile_for_request( $provider_code, $chosen_credential_id );
			if ( null === $profile || empty( $profile['profile']['configured'] ) ) {
				return array(
					'success' => false,
					'status'  => 400,
					'data'    => array(
						'reason'  => 'credential_missing',
						'field'   => 'credential',
						'message' => __( 'The selected credential is no longer available. Choose another.', 'ran-booster' ),
					),
				);
			}
			$active_credential = $profile;
			$anonymous         = false;
			$expired           = $this->expired_credential_result( $provider_code, $profile );
			if ( null !== $expired ) {
				return $expired;
			}
			$verification_credential_id = $chosen_credential_id;
		} else {
			$site_lookup = $this->resolve_site_lookup_profile( $provider_code );
			if ( null !== $site_lookup ) {
				$active_credential = $site_lookup;
				$anonymous         = false;
				$expired           = $this->expired_credential_result( $provider_code, $site_lookup );
				if ( null !== $expired ) {
					return $expired;
				}
				$verification_credential_id = $site_lookup['id'];
				$public_only                = true;
			} else {
				$verification_credential_id = null;
				$anonymous                  = true;
				$cooldown                   = $this->anonymous_cooldown_result( $provider_name, 'repository_lookup' );
				if ( null !== $cooldown ) {
					return $cooldown;
				}
			}
		}

		$provider = $this->providers->get( $provider_code );
		try {
			$descriptor = $provider->resolve_repository(
				new RepositoryLookupRequest(
					$repository,
					$verification_credential_id,
					$public_only
				)
			);
		} catch ( InvalidArgumentException ) {
			return self::invalid_repository_format_result();
		}

		if ( ! $descriptor->provider->equals( $provider_code )
			|| $verification_credential_id !== $descriptor->credential_id ) {
			throw new RuntimeException( 'Repository provider returned mismatched repository identity.', 502 );
		}

		// The site-wide Lookup credential is strictly for public repositories; never leak a private repository through it.
		if ( $public_only && $descriptor->private ) {
			return array(
				'success' => false,
				'status'  => 404,
				'data'    => array(
					'reason'  => 'repository_not_found_or_no_access',
					'field'   => 'repository',
					'message' => __( 'Not found, or private. Check the name, or choose or add a credential in Repository access.', 'ran-booster' ),
				),
			);
		}

		return array(
			'success' => true,
			'status'  => 200,
			'data'    => array(
				'mode'       => 'lookup',
				'repository' => $descriptor->to_array(),
				'message'    => __( 'Repository found.', 'ran-booster' ),
			),
		);
	}

	/**
	 * Browse accessible repositories for a chosen credential, optionally scoped to an owner
	 * and merged with credentialed public repositories for that owner.
	 */
	private function browse_accessible_repositories(
		RepositoryBrowser $browser,
		ProviderCode $provider_code,
		string $credential_id,
		string $owner
	): RepositoryBrowseResult {
		$accessible_result = $browser->browse_repositories(
			RepositoryBrowseRequest::accessible( $credential_id )
		);
		foreach ( $accessible_result->repositories as $repository ) {
			if ( ! $repository->provider->equals( $provider_code ) ) {
				throw new RuntimeException( 'Repository provider returned mismatched repository identity.', 502 );
			}
		}

		if ( '' === $owner ) {
			return $accessible_result;
		}

		$matched_accessible = array();
		$owner_prefix       = strtolower( trim( $owner, '/' ) ) . '/';
		if ( '/' !== $owner_prefix ) {
			foreach ( $accessible_result->repositories as $repository ) {
				if ( str_starts_with( strtolower( $repository->locator ), $owner_prefix ) ) {
					$matched_accessible[] = $repository;
				}
			}
		}

		$public_repositories   = array();
		$public_partial_reason = null;

		if ( null !== $browser->get_public_repository_browse_metadata() ) {
			$public_result = null;
			try {
				$public_result = $browser->browse_repositories(
					RepositoryBrowseRequest::public_owner( $owner, $credential_id )
				);
			} catch ( InvalidArgumentException | RuntimeException $public_exception ) {
				if ( array() === $matched_accessible ) {
					throw $public_exception;
				}
				$public_partial_reason = $this->handle_secondary_public_browse_failure(
					$public_exception,
					$provider_code->value
				);
			}

			if ( null !== $public_result ) {
				foreach ( $public_result->repositories as $repository ) {
					if ( ! $repository->provider->equals( $provider_code ) ) {
						throw new RuntimeException( 'Repository provider returned mismatched repository identity.', 502 );
					}
					if ( $repository->private || null !== $repository->credential_id ) {
						throw new RuntimeException( 'Repository provider returned a non-public repository.', 502 );
					}
				}
				$public_repositories   = $public_result->repositories;
				$public_partial_reason = $public_result->partial_reason;
			}
		}

		$merged        = array();
		$seen_ids      = array();
		$seen_locators = array();

		foreach ( $matched_accessible as $repository ) {
			$merged[] = $repository;
			if ( '' !== $repository->provider_repository_id ) {
				$seen_ids[ $repository->provider_repository_id ] = true;
			}
			$seen_locators[ strtolower( $repository->locator ) ] = true;
		}

		foreach ( $public_repositories as $repository ) {
			$locator_key = strtolower( $repository->locator );
			if ( ( '' !== $repository->provider_repository_id && isset( $seen_ids[ $repository->provider_repository_id ] ) )
				|| isset( $seen_locators[ $locator_key ] ) ) {
				continue;
			}
			$merged[] = $repository;
			if ( '' !== $repository->provider_repository_id ) {
				$seen_ids[ $repository->provider_repository_id ] = true;
			}
			$seen_locators[ $locator_key ] = true;
		}

		usort(
			$merged,
			static function ( RepositoryDescriptor $left, RepositoryDescriptor $right ): int {
				$cmp = strcasecmp( $left->locator, $right->locator );
				return 0 !== $cmp ? $cmp : strcmp( $left->locator, $right->locator );
			}
		);

		$partial_reason = $accessible_result->partial_reason ?? $public_partial_reason;
		if ( count( $merged ) > RepositoryBrowseRequest::MAX_RESULTS ) {
			$merged           = array_slice( $merged, 0, RepositoryBrowseRequest::MAX_RESULTS );
			$partial_reason ??= RepositoryBrowseResult::LIMIT;
		}

		return new RepositoryBrowseResult( $merged, $partial_reason );
	}

	/**
	 * Classify a public-owner browse failure when accessible matches already exist for the owner.
	 *
	 * Auth failures rethrow so a revoked or denied credential never silently succeeds.
	 * Missing or invalid public profiles (400/404) are ignored; rate-limit and transient
	 * errors downgrade to a partial result.
	 *
	 * @throws InvalidArgumentException|RuntimeException
	 */
	private function handle_secondary_public_browse_failure(
		InvalidArgumentException|RuntimeException $exception,
		string $provider_name
	): ?string {
		if ( $exception instanceof InvalidArgumentException ) {
			return null;
		}

		$status  = (int) $exception->getCode();
		$failure = ProviderFailure::from_throwable( $exception );

		if ( ( null !== $failure && in_array( $failure->reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) )
			|| 429 === $status ) {
			BoosterLogger::log_provider_failure(
				'repository browse failed',
				$exception,
				array(
					'operation' => 'repository_browse',
					'provider'  => $provider_name,
				)
			);
			return RepositoryBrowseResult::RATE_LIMIT;
		}

		if ( ( null !== $failure && in_array( $failure->reason, array( 'credential_rejected', 'credential_expired', 'credential_missing', 'credential_format_invalid', 'permission_denied' ), true ) )
			|| in_array( $status, array( 401, 403 ), true ) ) {
			throw $exception;
		}

		if ( in_array( $status, array( 400, 404 ), true )
			|| ( null !== $failure && in_array( $failure->reason, array( 'owner_not_found', 'repository_not_found', 'repository_not_found_or_no_access', 'http_4xx_other' ), true ) ) ) {
			return null;
		}

		BoosterLogger::log_provider_failure(
			'repository browse failed',
			$exception,
			array(
				'operation' => 'repository_browse',
				'provider'  => $provider_name,
			)
		);
		return RepositoryBrowseResult::PROVIDER;
	}

	/**
	 * @param array{id: string, label: string, editable: bool, profile: array<string, mixed>}|null $active_credential
	 * @return array{success: false, status: int, data: array<string, mixed>}
	 */
	private function classify_runtime_failure(
		RuntimeException $exception,
		string $operation,
		string $provider_name,
		string $mode,
		bool $anonymous,
		?array $active_credential
	): array {
		BoosterLogger::log_provider_failure(
			'repository_lookup' === $operation ? 'repository lookup failed' : 'repository browse failed',
			$exception,
			array(
				'operation' => $operation,
				'provider'  => $provider_name,
			)
		);
		$status = (int) $exception->getCode();
		if ( $status < 400 || $status > 599 ) {
			$status = 500;
		}

		$carried        = ProviderFailure::carried( $exception );
		$failure        = ProviderFailure::from_throwable( $exception );
		$provider_label = $this->providers->metadata()[ $provider_name ]->label ?? '';
		$rate_limit     = $failure?->rate_limit( $provider_label, time() );
		if ( null !== $rate_limit ) {
			if ( $anonymous ) {
				AnonymousLookupCooldown::record( $provider_name, $rate_limit );
			}

			return $this->rate_limited_payload( $rate_limit, $status, $failure->reason );
		}

		if ( null !== $failure && null !== $active_credential ) {
			if ( 'credential_expired' === $failure->reason ) {
				$expired_on = is_string( $failure->credential_expires_at )
					? substr( $failure->credential_expires_at, 0, 10 )
					: '';
				return $this->credential_error_payload(
					'credential_expired',
					$active_credential,
					$expired_on
				);
			}

			if ( 'credential_rejected' === $failure->reason ) {
				return $this->credential_error_payload(
					'credential_rejected',
					$active_credential
				);
			}
		}

		if ( 'lookup' === $mode
			&& null !== $failure
			&& in_array( $failure->reason, array( 'repository_not_found_or_no_access', 'repository_not_found', 'owner_not_found' ), true ) ) {
			return array(
				'success' => false,
				'status'  => 404,
				'data'    => array(
					'reason'        => 'repository_not_found_or_no_access',
					'field'         => 'repository',
					'credential_id' => $active_credential['id'] ?? '',
					'message'       => __( 'Not found, or private. Check the name, or choose or add a credential in Repository access.', 'ran-booster' ),
				),
			);
		}

		if ( 'lookup' === $mode && 400 === $status && null === $carried ) {
			return self::invalid_repository_format_result();
		}

		$data = array(
			// A provider's own reason is worded by Core; a plain exception keeps the status copy.
			'message' => $carried?->message() ?? $this->error_message_for_status( $status ),
		);
		if ( null !== $failure ) {
			$data['reason'] = $failure->reason;
		}

		return array(
			'success' => false,
			'status'  => $status,
			'data'    => $data,
		);
	}

	/**
	 * @return array{success: false, status: int, data: array<string, mixed>}
	 */
	private function refuse_credential_authority( string $provider_name, string $operation ): array {
		BoosterLogger::log(
			'Repository browse refused.',
			array(
				'operation'    => $operation,
				'provider'     => $provider_name,
				'outcome_code' => 'credential_authority_missing',
			)
		);

		return array(
			'success' => false,
			'status'  => 403,
			'data'    => array(
				'reason'  => 'credential_authority_missing',
				'message' => __( 'You are not allowed to browse with saved credentials.', 'ran-booster' ),
			),
		);
	}

	/**
	 * @return array{success: false, status: int, data: array<string, mixed>}|null
	 */
	private function anonymous_cooldown_result( string $provider_name, string $operation ): ?array {
		$retry_at = AnonymousLookupCooldown::until( $provider_name );
		if ( null === $retry_at ) {
			return null;
		}
		BoosterLogger::log(
			'anonymous repository browse skipped during rate limit',
			array(
				'event'     => 'anonymous_lookup_cooldown',
				'operation' => $operation,
				'provider'  => $provider_name,
			)
		);

		return $this->rate_limited_payload(
			array(
				'provider' => $this->providers->metadata()[ $provider_name ]->label ?? '',
				'retry_at' => $retry_at,
			),
			429,
			'rate_limited'
		);
	}

	/**
	 * The provider-named rate-limit sentence, with its facts so the browser can show the time on the
	 * visitor's clock.
	 *
	 * @param array{provider:string,retry_at:int|null} $rate_limit
	 * @return array{success: false, status: int, data: array<string, mixed>}
	 */
	private function rate_limited_payload( array $rate_limit, int $status = 429, string $reason = 'rate_limited' ): array {
		return array(
			'success' => false,
			'status'  => $status,
			'data'    => array(
				'reason'     => $reason,
				'message'    => ProviderFailure::rate_limit_message( $rate_limit ),
				'rate_limit' => $rate_limit,
			),
		);
	}

	/**
	 * @param array{id: string, label: string, editable: bool, profile: array<string, mixed>} $credential
	 * @return array{success: false, status: int, data: array<string, mixed>}|null
	 */
	private function expired_credential_result( ProviderCode $provider_code, array $credential ): ?array {
		if ( null === $this->expiry_observations ) {
			return null;
		}

		$reminder = new CredentialExpiryReminder( $this->providers, $this->secrets, $this->expiry_observations, $this->clock );
		$status   = $reminder->status( $provider_code->value, $credential['profile'] );
		if ( 'expired' !== $status['stage'] ) {
			return null;
		}

		$expired_on = is_string( $status['effective_expires_at'] )
			? substr( $status['effective_expires_at'], 0, 10 )
			: '';

		return $this->credential_error_payload( 'credential_expired', $credential, $expired_on );
	}

	/**
	 * @param array{id: string, label: string, editable: bool, profile: array<string, mixed>} $credential
	 * @return array{success: false, status: int, data: array<string, mixed>}
	 */
	private function credential_error_payload( string $reason, array $credential, string $expired_on = '' ): array {
		$label = $credential['label'];
		if ( 'credential_expired' === $reason ) {
			$message = '' !== $expired_on
				? sprintf(
					/* translators: 1: credential label, 2: expiry date in YYYY-MM-DD format. */
					__( '%1$s expired %2$s. Replace it, or choose another.', 'ran-booster' ),
					$label,
					$expired_on
				)
				: sprintf(
					/* translators: %s: credential label. */
					__( '%s has expired. Replace it, or choose another.', 'ran-booster' ),
					$label
				);
		} else {
			$message = sprintf(
				/* translators: %s: credential label. */
				__( '%s was rejected. Replace it, or choose another.', 'ran-booster' ),
				$label
			);
		}

		return array(
			'success' => false,
			'status'  => 401,
			'data'    => array(
				'reason'              => $reason,
				'field'               => 'credential',
				'credential_id'       => $credential['id'],
				'credential_label'    => $label,
				'credential_editable' => $credential['editable'],
				'expired_on'          => $expired_on,
				'message'             => $message,
			),
		);
	}

	/**
	 * Resolve the site-wide optional Lookup credential for public lookups when configured and authorized.
	 *
	 * @return array{id: string, label: string, editable: bool, profile: array<string, mixed>}|null
	 */
	private function resolve_site_lookup_profile( ProviderCode $provider ): ?array {
		if ( ! CredentialAuthority::held() ) {
			return null;
		}

		$instance = $this->providers->get( $provider );
		if ( ! $instance instanceof RepositoryBrowser
			|| true !== $instance->get_public_repository_browse_metadata()?->supports_provider_default_profile ) {
			return null;
		}

		$profile_id = $this->public_lookup_profiles->get( $provider->value );
		if ( null === $profile_id || '' === $profile_id ) {
			return null;
		}

		$profile = $this->credential_profile_for_request( $provider, $profile_id );
		if ( null === $profile || empty( $profile['profile']['configured'] ) ) {
			return null;
		}

		return $profile;
	}

	/**
	 * Resolve a requested credential profile, falling back to constant-only readback when sidecar storage is unavailable.
	 *
	 * @return array{id: string, label: string, editable: bool, profile: array<string, mixed>}|null
	 */
	private function credential_profile_for_request( ProviderCode $provider, string $credential_id ): ?array {
		try {
			$profiles = $this->secrets->credential_profiles( $provider );
		} catch ( SecretsStorageUnavailable $failure ) {
			if ( SecretsFile::CONSTANT_PROFILE !== $credential_id ) {
				throw $failure;
			}
			$constant = $this->secrets->constant_credential_profile( $provider );
			if ( null === $constant ) {
				throw $failure;
			}
			$profiles = array( SecretsFile::CONSTANT_PROFILE => $constant );
		}

		return $this->find_profile( $profiles, $credential_id );
	}

	/**
	 * @param array<string, array<string, mixed>> $profiles
	 * @return array{id: string, label: string, editable: bool, profile: array<string, mixed>}|null
	 */
	private function find_profile( array $profiles, string $credential_id ): ?array {
		foreach ( $profiles as $profile ) {
			if ( ( $profile['id'] ?? null ) !== $credential_id ) {
				continue;
			}
			$label    = is_string( $profile['label'] ?? null ) && '' !== trim( $profile['label'] )
				? trim( $profile['label'] )
				: $credential_id;
			$editable = empty( $profile['immutable'] ) && 'constant' !== ( $profile['source'] ?? null );

			return array(
				'id'       => $credential_id,
				'label'    => $label,
				'editable' => $editable,
				'profile'  => $profile,
			);
		}

		return null;
	}

	private function error_message_for_status( int $status ): string {
		return match ( $status ) {
			400 => __( 'The repository request is invalid. Check the selected Git provider and repository details.', 'ran-booster' ),
			401 => __( 'The Git provider rejected the saved credentials.', 'ran-booster' ),
			403 => __( 'The Git provider denied this request. Check repository access and credential permissions.', 'ran-booster' ),
			404 => __( 'The requested repository owner could not be found.', 'ran-booster' ),
			413 => __( 'The Git provider returned too much data. Enter the repository manually or narrow the account.', 'ran-booster' ),
			422 => __( 'The Git provider returned an invalid response. Try again or enter the repository manually.', 'ran-booster' ),
			503, 504 => __( 'Repository browsing took too long. Try again or enter the repository manually.', 'ran-booster' ),
			default => __( 'Repository browsing failed. Please try again.', 'ran-booster' ),
		};
	}

	/** Validate Core's provider-neutral lookup locator bounds (2+ safe slash-separated segments). */
	private static function is_valid_lookup_locator( string $repository ): bool {
		try {
			RepositoryLocator::require_valid( $repository );
		} catch ( InvalidArgumentException ) {
			return false;
		}
		return 1 === preg_match( '/\A(?!\.\.?(?:\/|\z))[A-Za-z0-9._-]+(?:\/(?!\.\.?(?:\/|\z))[A-Za-z0-9._-]+)+\z/D', $repository );
	}

	/** @return array{success: false, status: int, data: array{reason: string, field: string, message: string}} */
	private static function invalid_repository_format_result(): array {
		return array(
			'success' => false,
			'status'  => 400,
			'data'    => array(
				'reason'  => 'invalid_repository_format',
				'field'   => 'repository',
				'message' => __( 'Enter a repository in owner/repo format.', 'ran-booster' ),
			),
		);
	}

	private function credential_id( mixed $value, bool $allow_anonymous ): string {
		if ( $allow_anonymous && '' === $value ) {
			return '';
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', $value ) ) {
			throw new InvalidArgumentException( 'Credential ID is invalid.' );
		}

		return $value;
	}

	private function partial_message( RepositoryBrowseResult $result, string $provider_label ): ?string {
		return match ( $result->partial_reason ) {
			RepositoryBrowseResult::AUTHORIZATION => __( 'Some repositories are shown, but the selected credential stopped authorizing the request.', 'ran-booster' ),
			RepositoryBrowseResult::RATE_LIMIT => sprintf(
				/* translators: %s: Git provider name, such as GitHub. */
				__( 'Some repositories are shown. %s is limiting lookups from this site. Try again later for a complete list.', 'ran-booster' ),
				'' !== $provider_label ? $provider_label : __( 'The Git provider', 'ran-booster' )
			),
			RepositoryBrowseResult::LIMIT => __( 'The first available repositories are shown. Enter a repository manually if it is not listed.', 'ran-booster' ),
			RepositoryBrowseResult::PROVIDER => __( 'Some repositories are shown, but the Git provider could not complete the list.', 'ran-booster' ),
			default => null,
		};
	}
}
