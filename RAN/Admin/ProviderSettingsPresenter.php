<?php
/**
 * Presents provider settings, catalog metadata, and package form choices while delegating branch checks, repository inventory, and profile-list projections.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Extension\ExtensionMetadata;
use RAN\Package;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\CredentialAuthority;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;

/**
 * Builds display-only provider settings, package-form choices, and portability credential groups.
 *
 * Secret-bearing records are deliberately never requested from the sidecar.
 *
 * @phpstan-type PackageCredential array{id: string, label: string, kind: string, kind_label: string, detail: string, source: string, configured: bool}
 * @phpstan-type PackageProviderChoice array{
 *   code: string, label: string, owner_label: string, repository_url_base: string,
 *   credentials_url: string, available: bool, browse: bool, list_branches?: bool, credentialed_public_browse: bool,
 *   provider_default_public_lookup_profile: bool, deploy: bool, webhooks: bool,
 *   default_credential_id: string, credential_kind_labels?: array<string, string>,
 *   credential_example?: string, credential_permission_hint?: string,
 *   unavailable_message?: string, trust_notice?: ?string,
 *   credential_profiles: list<PackageCredential>,
 *   public_lookup: array{supports_default: bool, configured_id: string, configured_label: string, stale: bool}|null
 * }
 * @phpstan-type PackageProviderSettings array{default_provider: string, providers: list<PackageProviderChoice>, restore_args?: array<string, string>, unavailable_notice_html?: string}
 */
final readonly class ProviderSettingsPresenter {
	public const string TRUST_NOTICE_USER_META_KEY = '_ran_booster_provider_trust_notice_dismissed';
	public const string TRUST_NOTICE_STATE_PATTERN = '/\Aprovider-trust-v1:[a-f0-9]{64}\z/';

	private PublicRepositoryLookupProfileStore $public_lookup_profiles;
	private CredentialExpiryObservationStore $expiry_observations;
	private CredentialExpiryReminder $expiry_reminders;
	private RepositoryBranchCheckEvidenceStore $branch_check_evidence;
	private WordPressUpdaterLock $branch_check_lock;

	public function __construct(
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		private CredentialUsageReader $credential_usage,
		?PublicRepositoryLookupProfileStore $public_lookup_profiles = null,
		?CredentialExpiryObservationStore $expiry_observations = null,
		?CredentialExpiryReminder $expiry_reminders = null,
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null,
		private ?WebhookReadiness $webhook_assistance = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		?WordPressUpdaterLock $branch_check_lock = null,
		private ?GitHubSupplierNotice $github_supplier = null,
		private ?CoreAdminInteractionFacade $interaction = null,
		private ?DeploymentAttemptRepository $deployment_attempts = null,
		private ?SecretsStorageProvisioner $secrets_storage = null
	) {
		$this->public_lookup_profiles = $public_lookup_profiles ?? new PublicRepositoryLookupProfileStore();
		$this->expiry_observations    = $expiry_observations ?? new CredentialExpiryObservationStore();
		$this->expiry_reminders       = $expiry_reminders ?? new CredentialExpiryReminder(
			$this->providers,
			$this->secrets,
			$this->expiry_observations
		);
		$this->branch_check_evidence  = $branch_check_evidence ?? new RepositoryBranchCheckEvidenceStore();
		$this->branch_check_lock      = $branch_check_lock ?? new WordPressUpdaterLock();
	}

	/**
	 * Filter package form and picker choices to what the current user can save (#1350).
	 *
	 * With credential authority the settings are unchanged; without it each provider keeps only
	 * the package's exact own credential on its stored provider, and no default or lookup profile.
	 *
	 * @internal Shared between package forms, repository picker bootstrap, and view tests.
	 *
	 * @param PackageProviderSettings $settings
	 * @return PackageProviderSettings
	 */
	public static function package_choices( array $settings, string $own_provider = '', string $own_credential_id = '' ): array {
		if ( CredentialAuthority::held() ) {
			return $settings;
		}
		foreach ( $settings['providers'] as $index => $provider ) {
			$own                               = '' !== $own_credential_id && $provider['code'] === $own_provider;
			$provider['credential_profiles']   = array_values( array_filter( $provider['credential_profiles'], static fn ( array $profile ): bool => $own && $profile['id'] === $own_credential_id ) );
			$provider['default_credential_id'] = '';
			$provider['public_lookup']         = null;
			$provider['credentials_url']       = '';
			$settings['providers'][ $index ]   = $provider;
		}

		return $settings;
	}

	/**
	 * Build a non-blocking warning notice when WordPress reports a non-HTTPS admin request.
	 *
	 * Distinguishes plain-HTTP admin URLs from reverse-proxy TLS termination where admin_url()
	 * uses https:// while is_ssl() is false. Never blocks submissions or inbound webhooks.
	 *
	 * @param 'provider'|'transporter' $surface Screen wording context.
	 * @return array{mode: 'plain_http'|'reverse_proxy', message: string}|null
	 */
	public static function insecure_transport_notice(
		string $surface = 'provider',
		?bool $is_ssl = null,
		?string $admin_url = null
	): ?array {
		if ( ( null === $is_ssl && ! function_exists( 'is_ssl' ) ) || ( $is_ssl ?? is_ssl() ) ) {
			return null;
		}

		$resolved_admin_url = $admin_url ?? AdminRoutes::admin_url( '' );
		if ( 0 === stripos( trim( $resolved_admin_url ), 'https://' ) ) {
			return array(
				'mode'    => 'reverse_proxy',
				'message' => 'transporter' === $surface
					? __( 'WordPress did not detect HTTPS on this admin request, even though this site’s admin URL uses HTTPS. If this site sits behind a reverse proxy or load balancer, ensure HTTPS forwarding is configured for WordPress before entering Blueprint passwords.', 'ran-booster' )
					: __( 'WordPress did not detect HTTPS on this admin request, even though this site’s admin URL uses HTTPS. If this site sits behind a reverse proxy or load balancer, ensure HTTPS forwarding is configured for WordPress before entering provider tokens or webhook secrets.', 'ran-booster' ),
			);
		}

		return array(
			'mode'    => 'plain_http',
			'message' => 'transporter' === $surface
				? __( 'This admin page is loaded over plain HTTP. That is fine on a private local development site, but on a remote or shared network switch to HTTPS before entering Blueprint passwords or exporting credentials.', 'ran-booster' )
				: __( 'This admin page is loaded over plain HTTP. That is fine on a private local development site, but on a remote or shared network switch to HTTPS before entering provider tokens or webhook secrets.', 'ran-booster' ),
		);
	}

	private static function storage_settings_url(): string {
		return AdminRoutes::admin_url() . '?page=ran-booster-settings#ran-booster-storage';
	}

	public function provider_label( string $provider_code ): string {
		$metadata = $this->providers->metadata()[ $provider_code ] ?? null;

		return null !== $metadata && '' !== $metadata->label ? $metadata->label : $provider_code;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function build( ?string $selected_provider = null ): array {
		$available = $this->admin_providers();
		if ( ( null !== $this->providers->github_supplier() || $this->providers->bundled_github_failed() ) && ( 'gh' === $selected_provider || ( null === $selected_provider && array() === $available ) ) && ! isset( $available['gh'] ) ) {
			$recovery_html = $this->github_supplier?->recovery_html();
			return array(
				'selected_provider'            => 'gh',
				'providers'                    => $this->tabs( $available, 'gh' ),
				'provider'                     => array(
					'code'                        => 'gh',
					'label'                       => 'GitHub',
					'owner_label'                 => __( 'Owner', 'ran-booster' ),
					'trust_notice'                => null,
					'trust_notice_state'          => null,
					'trust_banner_dismissed'      => false,
					'invalid_constant_notice'     => null,
					'credential_kinds'            => array(),
					'webhook_scopes'              => array(),
					'webhook_setup'               => null,
					'webhook_verification_scheme' => WebhookVerificationSchemePolicy::HUB_HMAC_SHA256,
					'capabilities'                => array(),
				),
				'credential_profiles'          => array(),
				'webhook_profiles'             => array(),
				'managed_webhook_repositories' => array(),
				'provider_repositories'        => array(),
				'public_lookup_profile'        => null,
				'secrets_storage_unavailable'  => false,
				'storage_setup_on_save'        => false,
				'storage_manual_setup'         => null,
				'webhook_assistance_readiness' => null,
				'github_supplier'              => array(
					'message'   => $this->github_supplier?->sentence() ?? __( 'GitHub could not load.', 'ran-booster' ),
					'available' => false,
				) + ( null !== $recovery_html ? array( 'message_html' => $recovery_html ) : array() ),
			);
		}
		if ( array() === $available ) {
			throw new RuntimeException( 'No repository provider settings are available.' );
		}

		$selected_provider = is_string( $selected_provider ) ? trim( $selected_provider ) : '';
		if ( ! isset( $available[ $selected_provider ] ) ) {
			$selected_provider = array_key_first( $available );
		}

		$selected = $available[ $selected_provider ];
		$metadata = $selected->get_metadata();
		$admin    = $metadata->admin;
		if ( null === $admin ) {
			throw new RuntimeException( 'Repository provider settings metadata is unavailable.' );
		}

		$inventory             = $this->inventory();
		$packages              = $inventory->try_provider_packages( $selected_provider );
		$managed_repositories  = $inventory->managed_repositories( $selected_provider, $selected, true, $packages );
		$provider_repositories = $inventory->managed_repositories( $selected_provider, $selected, false, $packages );
		$webhook_readiness     = $inventory->webhook_assistance_readiness( $selected_provider, $selected );
		$storage_unavailable   = $this->secrets->is_runtime_unavailable();
		$credentials           = array();
		$webhooks              = array();
		$public_lookup_profile = null;
		if ( ! $storage_unavailable ) {
			try {
				$credentials           = $this->credential_profiles( $selected_provider, $admin, true, $packages );
				$webhooks              = $this->webhook_profiles( $selected_provider, $admin, $managed_repositories, $selected instanceof WebhookNormalizer );
				$provider_repositories = $inventory->with_retained_webhook_evidence(
					$provider_repositories,
					$managed_repositories,
					$selected_provider
				);
				$public_lookup_profile = $this->public_lookup_profile( $selected, $selected_provider, $credentials );
				if ( null !== $public_lookup_profile ) {
					$configured_id = $public_lookup_profile['configured_id'];
					$credentials   = array_map(
						static fn ( array $profile ): array => $profile + array(
							'public_lookup_default' => $configured_id === $profile['id'],
						),
						$credentials
					);
				}
			} catch ( SecretsStorageUnavailable ) {
				$webhooks              = array();
				$public_lookup_profile = null;
				$storage_unavailable   = true;
			}
		}
		if ( $storage_unavailable ) {
			$credentials = $this->constant_only_credential_profiles( $selected_provider, $admin, true, $packages );
		}
		$storage_setup_on_save = false;
		$storage_manual_setup  = null;
		if ( ! $storage_unavailable && null === $this->secrets->path() && ! PackageMutationGuard::file_mods_disabled() ) {
			try {
				$provisioner           = $this->secrets_storage ?? new SecretsStorageProvisioner( secrets: $this->secrets );
				$storage_status        = $provisioner->status();
				$storage_setup_on_save = $storage_status->can_provision_automatically();
				if ( ! $storage_setup_on_save && ! $storage_status->has_configured_path() ) {
					$storage_manual_setup = array(
						'message'      => $storage_status->message(),
						'settings_url' => self::storage_settings_url(),
					);
				}
			} catch ( Throwable ) {
				$storage_setup_on_save = false;
				$storage_manual_setup  = array(
					'message'      => __( 'Storage status is unavailable.', 'ran-booster' ),
					'settings_url' => self::storage_settings_url(),
				);
			}
		}

		$invalid_constant        = $this->secrets->invalid_constant_credential( $selected_provider );
		$invalid_constant_notice = null === $invalid_constant
			? null
			: $invalid_constant['message'] . ' ' . SecretsFile::invalid_constant_remediation( $invalid_constant['constant_names'] );
		$provider_fact           = $this->overview_provider_facts()[ $selected_provider ] ?? null;

		return array(
			'github_supplier'              => 'gh' === $selected_provider && null !== $this->github_supplier?->sentence() ? array(
				'message'   => (string) $this->github_supplier->sentence(),
				'available' => true,
			) : null,
			'selected_provider'            => $selected_provider,
			'providers'                    => $this->tabs( $available, $selected_provider ),
			'provider'                     => $this->provider( $selected, $metadata, $admin ) + array(
				'trust_notice'            => $this->provider_trust_notice( $selected_provider, $metadata->label, $provider_fact ),
				'trust_notice_state'      => $this->provider_trust_notice_state( $selected_provider, $provider_fact ),
				'trust_banner_dismissed'  => $this->is_provider_trust_banner_dismissed( $selected_provider, fact: $provider_fact ),
				'invalid_constant_notice' => $invalid_constant_notice,
			),
			'credential_profiles'          => $credentials,
			'webhook_profiles'             => $webhooks,
			'managed_webhook_repositories' => $managed_repositories,
			'provider_repositories'        => $provider_repositories,
			'public_lookup_profile'        => $public_lookup_profile,
			'secrets_storage_unavailable'  => $storage_unavailable,
			'storage_setup_on_save'        => $storage_setup_on_save,
			'storage_manual_setup'         => $storage_manual_setup,
			'webhook_assistance_readiness' => $webhook_readiness,
		);
	}

	/**
	 * Local admission and passive selected implementation.
	 *
	 * @phpstan-impure
	 * @return array<string, array{admitted:bool,message:?string,source_kind:?string,source_name:?string}>
	 */
	public function overview_provider_facts(): array {
		$metadata = $this->providers->metadata();
		$facts    = array();
		foreach ( $metadata as $code => $provider ) {
			$facts[ $code ] = array(
				'admitted'    => true,
				'message'     => null,
				'source_kind' => null,
				'source_name' => null,
			);
		}
		foreach ( \RAN\Booster::extension_declarations( false ) as $extension ) {
			$code              = $extension['provider_code'] ?? null;
			$file              = $extension['plugin'] ?? null;
			$implementation    = $extension['provider_implementation'] ?? null;
			$provider          = is_string( $code ) ? ( $this->providers->all()[ $code ] ?? null ) : null;
			$supplier          = is_string( $code ) ? $this->providers->provider_supplier( $code ) : null;
			$supplier_mismatch = null !== $supplier && is_string( $file ) && dirname( $file ) !== $supplier && defined( 'WP_PLUGIN_DIR' ) && ( is_dir( WP_PLUGIN_DIR . '/' . $supplier ) || ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR . '/' . $supplier ) ) );
			if ( is_string( $code ) && isset( $facts[ $code ] ) && null !== $provider && is_string( $file ) && is_string( $implementation ) && $provider::class === $implementation && ! $supplier_mismatch && defined( 'WP_PLUGIN_DIR' ) && is_file( WP_PLUGIN_DIR . '/' . $file ) && function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) && is_string( $extension['name'] ?? null ) ) {
				$facts[ $code ]['source_kind'] = 'extension';
				$facts[ $code ]['source_name'] = $extension['name'];
			}
		}
		$supplier = $this->providers->github_supplier();
		if ( null !== $supplier || $this->providers->bundled_github_failed() ) {
			$facts['gh'] = array(
				'admitted'    => isset( $metadata['gh'] ),
				'message'     => isset( $metadata['gh'] ) ? null : ( $this->github_supplier?->sentence() ?? __( 'GitHub could not load.', 'ran-booster' ) ),
				'source_kind' => isset( $metadata['gh'] ) ? ( ProviderRegistry::GITHUB_BUNDLED === $supplier ? 'bundled' : 'replacement' ) : null,
				'source_name' => isset( $metadata['gh'] ) && ProviderRegistry::GITHUB_BUNDLED !== $supplier ? $this->github_supplier?->supplier_name() : null,
			);
		}
		foreach ( array_keys( $this->providers->conflicted_providers() ) as $conflicted_code ) {
			if ( ! isset( $facts[ $conflicted_code ] ) ) {
				$facts[ $conflicted_code ] = array(
					'admitted'    => false,
					'message'     => $this->github_supplier?->conflict_sentence( $conflicted_code ) ?? sprintf(
						/* translators: %s: provider code. */
						__( 'Provider "%s" could not load.', 'ran-booster' ),
						$conflicted_code
					),
					'source_kind' => null,
					'source_name' => null,
				);
			}
		}
		return $facts;
	}

	/**
	 * The trust notice for third-party providers and external GitHub replacements, or null for bundled and verified first-party catalog extensions.
	 *
	 * @param array{admitted:bool,message:?string,source_kind:?string,source_name:?string}|null $fact
	 */
	public function provider_trust_notice( string $provider_code, ?string $provider_label = null, ?array $fact = null ): ?string {
		$fact ??= $this->overview_provider_facts()[ $provider_code ] ?? null;
		if ( null === $fact || ! $fact['admitted'] || in_array( $fact['source_kind'], array( 'bundled', 'extension' ), true ) ) {
			return null;
		}
		$provider_label = is_string( $provider_label ) && '' !== $provider_label
			? $provider_label
			: $this->provider_label( $provider_code );
		$source_name    = is_string( $fact['source_name'] ) ? trim( $fact['source_name'] ) : '';
		if ( '' !== $source_name ) {
			return sprintf(
				/* translators: 1: supplying plugin name, 2: Git provider label. */
				__( 'The %1$s plugin provides %2$s and can read its saved credentials. Only use Git provider plugins you trust.', 'ran-booster' ),
				$source_name,
				$provider_label
			);
		}

		return sprintf(
			/* translators: %s: Git provider label. */
			__( 'A separate plugin provides %s and can read its saved credentials. Only use Git provider plugins you trust.', 'ran-booster' ),
			$provider_label
		);
	}

	/**
	 * Deterministic supplier-bound dismissal token for a third-party or GitHub-replacement provider's top-of-page trust banner.
	 *
	 * Returns null for bundled providers and verified first-party catalog extensions.
	 *
	 * @param array{admitted:bool,message:?string,source_kind:?string,source_name:?string}|null $fact
	 */
	public function provider_trust_notice_state( string $provider_code, ?array $fact = null ): ?string {
		$fact ??= $this->overview_provider_facts()[ $provider_code ] ?? null;
		if ( null === $fact || ! $fact['admitted'] || in_array( $fact['source_kind'], array( 'bundled', 'extension' ), true ) ) {
			return null;
		}
		$provider = $this->providers->all()[ $provider_code ] ?? null;
		$parts    = array(
			$provider_code,
			is_string( $fact['source_kind'] ) ? trim( $fact['source_kind'] ) : '',
			is_string( $fact['source_name'] ) ? trim( $fact['source_name'] ) : '',
			is_object( $provider ) ? $provider::class : '',
			trim( $this->providers->provider_supplier( $provider_code ) ?? '' ),
		);

		return 'provider-trust-v1:' . hash( 'sha256', implode( '|', array_map( static fn ( string $part ): string => strlen( $part ) . ':' . $part, $parts ) ) );
	}

	/**
	 * Map admitted non-bundled provider codes to their current supplier-bound trust banner tokens.
	 *
	 * @return array<string, string>
	 */
	public function provider_trust_notice_states(): array {
		$states = array();
		foreach ( $this->overview_provider_facts() as $code => $fact ) {
			$state = $this->provider_trust_notice_state( $code, $fact );
			if ( null !== $state ) {
				$states[ $code ] = $state;
			}
		}

		return $states;
	}

	/**
	 * Whether the current administrator dismissed the trust banner for this provider's active supplier.
	 *
	 * @param array{admitted:bool,message:?string,source_kind:?string,source_name:?string}|null $fact
	 */
	public function is_provider_trust_banner_dismissed( string $provider_code, ?int $user_id = null, ?array $fact = null, ?NoticePreference $preferences = null ): bool {
		$state            = $this->provider_trust_notice_state( $provider_code, $fact );
		$resolved_user_id = $user_id ?? ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( null === $state || $resolved_user_id < 1 ) {
			return false;
		}

		return in_array( $provider_code, ( $preferences ?? new NoticePreference() )->suppressed_events( $resolved_user_id, self::TRUST_NOTICE_USER_META_KEY, array( $provider_code => $state ) ), true );
	}

	/** Whether a provider tab currently renders a dismissible non-bundled trust banner for this administrator. */
	public function should_show_provider_trust_banner( string $provider_code, ?int $user_id = null, ?NoticePreference $preferences = null ): bool {
		$fact = $this->overview_provider_facts()[ $provider_code ] ?? null;
		return null !== $this->provider_trust_notice_state( $provider_code, $fact ) && ! $this->is_provider_trust_banner_dismissed( $provider_code, $user_id, $fact, $preferences );
	}

	/**
	 * Map registered provider codes to their optional extension metadata for admin icon parity.
	 *
	 * @return array<string, ExtensionMetadata>
	 */
	public function provider_extensions(): array {
		$extensions = array();
		foreach ( $this->providers->metadata() as $provider_metadata ) {
			if ( null !== $provider_metadata->extension ) {
				$extensions[ $provider_metadata->code->value ] = $provider_metadata->extension;
			}
		}

		return $extensions;
	}

	/**
	 * Where an operator restores a Git provider that is not registered.
	 *
	 * Routes GitHub and curated Extensions catalog providers to Booster pages; third-party
	 * providers outside the catalog return an empty array so callers do not send operators to Extensions.
	 *
	 * @return array{page?: string, tab?: string}
	 */
	public function provider_restore_args( string $provider_code ): array {
		if ( 'gh' === $provider_code ) {
			return $this->providers->bundled_github_failed()
				|| in_array( $this->providers->github_supplier(), array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true )
				? array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
				)
				: array( 'page' => 'ran-booster-extensions' );
		}

		return self::is_catalogue_provider( $provider_code )
			? array( 'page' => 'ran-booster-extensions' )
			: array();
	}

	/** Whether the Extensions screen lists this provider, so an operator can restore it there. */
	public static function is_catalogue_provider( string $provider_code ): bool {
		return '' !== $provider_code
			&& in_array( $provider_code, array_column( \RAN\Booster::extension_declarations( false ), 'provider_code' ), true );
	}

	/**
	 * Who supplies GitHub, for Troubleshooting.
	 *
	 * @return array{message:?string}
	 */
	public function github_supplier_diagnostics(): array {
		return array( 'message' => $this->github_supplier?->sentence() );
	}

	/**
	 * Build provider and credential choices for package forms and the picker.
	 *
	 * @return PackageProviderSettings
	 */
	public function build_package_form( ?string $default_provider = null ): array {
		$providers              = $this->package_providers();
		$package_provider_codes = array_column(
			array_filter( $providers, static fn ( array $provider ): bool => true === $provider['deploy'] ),
			'code'
		);
		// With no provider the pages still load: the install form says so and a package's edit page shows its provider as unavailable.
		if ( ! is_string( $default_provider ) || ! in_array( $default_provider, $package_provider_codes, true ) ) {
			$default_provider = $package_provider_codes[0] ?? '';
		}

		$empty_provider_extra = array();
		if ( array() === $providers ) {
			$empty_provider_extra['restore_args'] = $this->provider_restore_args( 'gh' );
			$recovery_html                        = $this->github_supplier?->recovery_html(
				__( "No Git provider is available because Booster's GitHub module could not load.", 'ran-booster' )
			);
			if ( null !== $recovery_html ) {
				$empty_provider_extra['unavailable_notice_html'] = $recovery_html;
			}
		}

		return array(
			'default_provider' => $default_provider,
			'providers'        => $providers,
		) + $empty_provider_extra;
	}

	/**
	 * Build package controls without replacing an existing package's provider.
	 *
	 * @return PackageProviderSettings
	 */
	public function build_existing_package_form( string $stored_provider ): array {
		$providers = $this->package_providers();
		$codes     = array_column( $providers, 'code' );

		if ( ! in_array( $stored_provider, $codes, true ) ) {
			$unavailable = array(
				'code'                                   => $stored_provider,
				'label'                                  => $stored_provider,
				'owner_label'                            => '',
				'repository_url_base'                    => '',
				'credentials_url'                        => '',
				'available'                              => false,
				'browse'                                 => false,
				'list_branches'                          => false,
				'credentialed_public_browse'             => false,
				'provider_default_public_lookup_profile' => false,
				'deploy'                                 => false,
				'webhooks'                               => false,
				'default_credential_id'                  => '',
				'credential_example'                     => __( 'an access token', 'ran-booster' ),
				'credential_permission_hint'             => '',
				'credential_profiles'                    => array(),
				'public_lookup'                          => null,
			);

			$unavailable_message = 'gh' === $stored_provider
				? $this->github_supplier?->sentence()
				: $this->github_supplier?->conflict_sentence( $stored_provider );
			if ( null !== $unavailable_message ) {
				$unavailable['unavailable_message'] = $unavailable_message;
			}
			$providers[] = $unavailable;
		}

		return array(
			'default_provider' => $stored_provider,
			'providers'        => $providers,
		) + ( in_array( $stored_provider, $codes, true ) ? array() : array( 'restore_args' => $this->provider_restore_args( $stored_provider ) ) );
	}

	/**
	 * Build the provider capability summary used by managed-package lists.
	 *
	 * @return list<PackageProviderChoice>
	 */
	public function build_package_list(): array {
		return $this->package_providers();
	}

	/**
	 * Build the display-only credential candidates for Transporter export.
	 *
	 * @param array<string, array<string, list<array{index:int,name:string,type:string}>>> $associations
	 * @return list<array{code:string,label:string,credentials:list<array<string,mixed>>}>
	 */
	public function build_portability_credentials( array $associations ): array {
		$groups = array();
		foreach ( $this->providers->administration_metadata() as $metadata ) {
			$code       = $metadata->code->value;
			$candidates = $associations[ $code ] ?? array();
			$admin      = $metadata->admin;
			if ( null === $admin ) {
				continue;
			}

			$profiles    = $this->secrets->credential_profiles( $code );
			$lookup_id   = $this->public_lookup_profiles->get( $code );
			$profile_ids = array_values( array_unique( array_merge( array_keys( $candidates ), array_keys( $profiles ) ) ) );
			if ( array() === $profile_ids ) {
				continue;
			}
			$has_file      = array() !== array_filter( $profiles, static fn ( array $profile ): bool => 'file' === ( $profile['source'] ?? null ) );
			$non_canonical = $has_file ? array_flip( $this->secrets->non_canonical_credential_ids( $code ) ) : array();
			$credentials   = array();
			foreach ( $profile_ids as $id ) {
				$profile       = $profiles[ $id ] ?? null;
				$has_profile   = is_array( $profile );
				$record        = $has_profile ? $profile : array();
				$packages      = $candidates[ $id ] ?? array();
				$kind          = $has_profile ? $admin->get_credential_kind( (string) ( $record['kind'] ?? '' ) ) : null;
				$source        = is_string( $record['source'] ?? null ) ? $record['source'] : '';
				$self_destruct = ! empty( $record['self_destruct'] );
				$lookup        = $has_profile && (string) $id === $lookup_id;
				$reason        = match ( true ) {
					! $has_profile                     => 'missing',
					'file' !== $source                 => 'configuration',
					$self_destruct                     => 'self_destruct',
					array() === $packages && ! $lookup => 'unassociated',
					isset( $non_canonical[ $id ] )     => 'non_canonical',
					default                            => '',
				};
				$credentials[] = array(
					'id'            => $has_profile ? $id : '',
					'label'         => is_string( $record['label'] ?? null ) ? $record['label'] : '',
					'kind_label'    => null !== $kind ? $kind->short_label : ( $has_profile ? (string) ( $record['kind'] ?? '' ) : '' ),
					'available'     => '' === $reason && ! empty( $record['configured'] ),
					'reason'        => $reason,
					'destroy_on'    => is_string( $record['destroy_on'] ?? null ) ? $record['destroy_on'] : null,
					'packages'      => $packages,
					'public_lookup' => $lookup,
				);
			}
			$groups[] = array(
				'code'        => $code,
				'label'       => $metadata->label,
				'credentials' => $credentials,
			);
		}

		return $groups;
	}

	/** @internal Exposed for Core admin coordinators and tests. */
	public function branch_checks(): PackageRepositoryBranchCheckService {
		return new PackageRepositoryBranchCheckService(
			$this->providers,
			$this->public_lookup_profiles,
			$this->branch_check_evidence,
			$this->branch_check_lock,
			$this->deployment_attempts
		);
	}

	/** @internal Exposed for Core admin coordinators and tests. */
	public function inventory(): ProviderRepositoryInventoryPresenter {
		return new ProviderRepositoryInventoryPresenter(
			$this->providers,
			$this->secrets,
			$this->plugins,
			$this->themes,
			$this->webhook_assistance
		);
	}

	/** @internal Exposed for Core admin coordinators and tests. */
	public function profile_list(): ProviderProfileListPresenter {
		return new ProviderProfileListPresenter( $this->interaction );
	}

	/**
	 * @return list<array{
	 *   code: string, label: string, owner_label: string, repository_url_base: string,
	 *   credentials_url: string, available: bool, browse: bool, list_branches: bool, credentialed_public_browse: bool,
	 *   provider_default_public_lookup_profile: bool, deploy: bool, webhooks: bool,
	 *   default_credential_id: string, credential_kind_labels: array<string, string>,
	 *   credential_example: string, credential_permission_hint: string,
	 *   trust_notice: ?string,
	 *   credential_profiles: list<array{id: string, label: string, kind: string, kind_label: string, detail: string, source: string, configured: bool}>,
	 *   public_lookup: array{supports_default: bool, configured_id: string, configured_label: string, stale: bool}|null
	 * }>
	 */
	private function package_providers(): array {
		$providers = array();
		$facts     = $this->overview_provider_facts();

		foreach ( $this->providers->administration_metadata() as $metadata ) {
			$code        = $metadata->code->value;
			$provider    = $this->providers->get( $code );
			$admin       = $metadata->admin;
			$credentials = array();

			if ( null !== $admin ) {
				try {
					$profiles = $this->credential_profiles( $code, $admin );
				} catch ( SecretsStorageUnavailable ) {
					$profiles = $this->constant_only_credential_profiles( $code, $admin );
				}
				foreach ( $profiles as $profile ) {
					$kind    = $admin->get_credential_kind( $profile['kind'] );
					$details = array();

					if ( null !== $kind ) {
						foreach ( $kind->fields as $field ) {
							$value = $profile['configuration'][ $field->key ] ?? '';
							if ( '' !== $value ) {
								$details[] = $field->label . ': ' . $value;
							}
						}
					}

					$credentials[] = array(
						'id'         => $profile['id'],
						'label'      => $profile['label'],
						'kind'       => $profile['kind'],
						'kind_label' => null !== $kind ? $kind->short_label : $profile['kind'],
						'detail'     => implode( ' · ', $details ),
						'source'     => $profile['source'],
						'configured' => $profile['configured'],
					);
				}
			}

			$example     = $admin?->setup?->credential_example;
			$hint        = $admin?->setup?->credential_permission_hint;
			$providers[] = array(
				'code'                       => $code,
				'label'                      => $metadata->label,
				'owner_label'                => $metadata->owner_label,
				'repository_url_base'        => $metadata->repository_url_base,
				'credentials_url'            => null !== $admin && array() !== $admin->credential_kinds
					? 'admin.php?page=ran-booster&tab=' . rawurlencode( $code ) . '&view=credentials'
					: '',
				'available'                  => true,
				'deploy'                     => true,
				'default_credential_id'      => $this->default_credential_id( $credentials ),
				'credential_kind_labels'     => null === $admin ? array() : array_column( array_map( $this->credential_kind( ... ), $admin->credential_kinds ), 'short_label', 'code' ),
				'credential_example'         => is_string( $example ) && '' !== $example ? $example : __( 'an access token', 'ran-booster' ),
				'credential_permission_hint' => is_string( $hint ) ? $hint : '',
				'trust_notice'               => $this->provider_trust_notice( $code, $metadata->label, $facts[ $code ] ?? null ),
				'credential_profiles'        => $credentials,
				'public_lookup'              => $this->package_public_lookup( $provider, $code, $credentials ),
			) + $this->provider_capabilities( $provider );
		}

		return $providers;
	}

	/**
	 * @return array{browse: bool, list_branches: bool, credentialed_public_browse: bool, provider_default_public_lookup_profile: bool, webhooks: bool}
	 */
	private function provider_capabilities( RepositoryProvider $provider ): array {
		$browse_metadata = $provider instanceof RepositoryBrowser ? $provider->get_public_repository_browse_metadata() : null;

		return array(
			'browse'                                 => $provider instanceof RepositoryBrowser,
			'list_branches'                          => $provider instanceof RepositoryBranchLister,
			'credentialed_public_browse'             => null !== $browse_metadata,
			'provider_default_public_lookup_profile' => true === $browse_metadata?->supports_provider_default_profile,
			'webhooks'                               => $provider instanceof WebhookNormalizer,
		);
	}

	/**
	 * Resolve the implicit default credential ID for packages with no saved selection (deployment constant only).
	 *
	 * @param list<PackageCredential> $credentials Display-safe credential profiles.
	 */
	private function default_credential_id( array $credentials ): string {
		foreach ( $credentials as $credential ) {
			if ( 'constant' === $credential['source'] ) {
				return (string) $credential['id'];
			}
		}

		return '';
	}

	/**
	 * @param list<array<string, mixed>> $credentials Display-safe credential profiles.
	 * @return array{supports_default: bool, configured_id: string, configured_label: string, stale: bool}|null
	 */
	private function package_public_lookup( RepositoryProvider $provider, string $provider_code, array $credentials ): ?array {
		$browse_metadata = $provider instanceof RepositoryBrowser ? $provider->get_public_repository_browse_metadata() : null;
		if ( null === $browse_metadata ) {
			return null;
		}

		$supports_default = $browse_metadata->supports_provider_default_profile;
		$configured_id    = $supports_default ? $this->public_lookup_profiles->get( $provider_code ) ?? '' : '';
		$configured_label = '';
		$eligible_ids     = array();

		foreach ( $credentials as $credential ) {
			if ( false === ( $credential['configured'] ?? false ) ) {
				continue;
			}

			$eligible_ids[] = $credential['id'];
			if ( $configured_id === $credential['id'] ) {
				$configured_label = (string) $credential['label'];
			}
		}

		return array(
			'supports_default' => $supports_default,
			'configured_id'    => $configured_id,
			'configured_label' => $configured_label,
			'stale'            => '' !== $configured_id && ! in_array( $configured_id, $eligible_ids, true ),
		);
	}

	/**
	 * @param list<array<string, mixed>> $credentials Display-safe credential profiles.
	 * @return array{configured_id: string, stale: bool}|null
	 */
	private function public_lookup_profile( RepositoryProvider $provider, string $provider_code, array $credentials ): ?array {
		$lookup = $this->package_public_lookup( $provider, $provider_code, $credentials );
		if ( null === $lookup || ! $lookup['supports_default'] ) {
			return null;
		}

		return array(
			'configured_id' => $lookup['configured_id'],
			'stale'         => $lookup['stale'],
		);
	}

	/** @return array<string, RepositoryProvider> */
	private function admin_providers(): array {
		$providers = array();
		foreach ( $this->providers->administration_metadata() as $metadata ) {
			$providers[ $metadata->code->value ] = $this->providers->get( $metadata->code );
		}

		return $providers;
	}

	/**
	 * @param array<string, RepositoryProvider> $providers Providers with admin metadata.
	 * @return list<array{code: string, label: string, active: bool}>
	 */
	private function tabs( array $providers, string $selected_provider ): array {
		$tabs = array();
		foreach ( $providers as $code => $provider ) {
			$tabs[] = array(
				'code'   => $code,
				'label'  => $this->providers->metadata()[ $code ]->label,
				'active' => $code === $selected_provider,
			);
		}

		return $tabs;
	}

	/** @return array<string, mixed> */
	private function provider( RepositoryProvider $provider, ProviderMetadata $metadata, ProviderAdminMetadata $admin ): array {
		$setup = $admin->setup;

		return array(
			'code'                        => $metadata->code->value,
			'label'                       => $metadata->label,
			'owner_label'                 => $metadata->owner_label,
			'credential_kinds'            => array_map( $this->credential_kind( ... ), $admin->credential_kinds ),
			'webhook_scopes'              => array_map( $this->webhook_scope( ... ), $admin->webhook_scopes ),
			'webhook_setup'               => null === $setup ? null : array(
				'location'                   => $setup->webhook_location,
				'event'                      => $setup->webhook_event,
				'documentation_url'          => $setup->webhook_documentation_url,
				'delivery_documentation_url' => $setup->delivery_documentation_url,
			),
			'webhook_verification_scheme' => $this->webhook_verification_scheme( $provider ),
			'capabilities'                => $this->provider_capabilities( $provider ) + array(
				'archive'           => true,
				'webhook_lifecycle' => $provider instanceof RepositoryWebhookLifecycle,
				'package'           => true,
				'credentials'       => $provider instanceof CredentialValidator,
			),
		);
	}

	private function webhook_verification_scheme( RepositoryProvider $provider ): string {
		if ( $provider instanceof WebhookNormalizer ) {
			try {
				$policy = $provider->get_webhook_policy();
				$scheme = $policy instanceof WebhookVerificationSchemePolicy ? $policy->get_verification_scheme() : '';
				if ( in_array( $scheme, WebhookVerificationSchemePolicy::SCHEMES, true ) ) {
					return $scheme;
				}
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fall back to default HMAC scheme when policy lookup fails.
			}
		}

		return WebhookVerificationSchemePolicy::HUB_HMAC_SHA256;
	}

	/** @return array{code: string, label: string, short_label: string, secret_label: string, secret_placeholder: string, fields: list<array<string, mixed>>} */
	private function credential_kind( CredentialKindMetadata $kind ): array {
		return array(
			'code'               => $kind->code,
			'label'              => $kind->label,
			'short_label'        => $kind->short_label,
			'secret_label'       => $kind->secret_label,
			'secret_placeholder' => $kind->secret_placeholder,
			'fields'             => array_map( $this->credential_field( ... ), $kind->fields ),
		);
	}

	/** @return array{key: string, label: string, type: string, required: bool, placeholder: string, description: string, host_determining: bool} */
	private function credential_field( CredentialFieldMetadata $field ): array {
		return array(
			'key'              => $field->key,
			'label'            => $field->label,
			'type'             => $field->type,
			'required'         => $field->required,
			'placeholder'      => $field->placeholder,
			'description'      => $field->description,
			'host_determining' => $field->host_determining,
		);
	}

	/** @return array<string, mixed> */
	private function webhook_scope( WebhookScopeMetadata $scope ): array {
		return array(
			'code'               => $scope->code,
			'label'              => $scope->label,
			'requires_target'    => $scope->requires_target,
			'target_label'       => $scope->target_label,
			'target_placeholder' => $scope->target_placeholder,
			'description'        => $scope->description,
		);
	}

	/**
	 * Project only the read-only constant credential profile when encrypted storage is unavailable.
	 *
	 * @param list<array{package: Package, type: 'plugin'|'theme'}>|null $packages Optional preloaded provider packages.
	 * @return list<array{
	 *   id: string, provider: string, label: string, kind: string, configuration: array<string, string>,
	 *   source: string, immutable: bool, configured: bool, editable: bool, self_destruct: bool,
	 *   destroy_on: string|null, expiry: array<string, mixed>, expiry_status: array<string, mixed>,
	 *   usage: array{available: bool, total: int|null, packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: string|null}>}
	 * }>
	 */
	private function constant_only_credential_profiles( string $provider, ProviderAdminMetadata $admin, bool $include_details = false, ?array $packages = null ): array {
		try {
			return $this->credential_profiles( $provider, $admin, $include_details, $packages, true );
		} catch ( RuntimeException ) {
			return array();
		}
	}

	/**
	 * @param list<array{package: Package, type: 'plugin'|'theme'}>|null $packages Optional preloaded provider packages.
	 * @return list<array{
	 *   id: string, provider: string, label: string, kind: string, configuration: array<string, string>,
	 *   source: string, immutable: bool, configured: bool, editable: bool, self_destruct: bool,
	 *   destroy_on: string|null, expiry: array<string, mixed>, expiry_status: array<string, mixed>,
	 *   usage: array{available: bool, total: int|null, packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: string|null}>}
	 * }>
	 */
	private function credential_profiles( string $provider, ProviderAdminMetadata $admin, bool $include_details = false, ?array $packages = null, bool $constant_only = false ): array {
		if ( array() === $admin->credential_kinds ) {
			return array();
		}

		$inventory = $this->inventory();
		if ( $constant_only ) {
			$constant     = $this->secrets->constant_credential_profile( $provider );
			$raw_profiles = null === $constant ? array() : array( SecretsFile::CONSTANT_PROFILE => $constant );
		} else {
			$raw_profiles = $this->secrets->credential_profiles( $provider );
		}
		$display_names = $include_details && array() !== $raw_profiles
			? $inventory->package_display_names( $provider, $packages )
			: array();
		$profiles      = array();

		foreach ( $raw_profiles as $profile ) {
			$kind          = $admin->get_credential_kind( (string) ( $profile['kind'] ?? '' ) );
			$configuration = array();

			if ( null !== $kind ) {
				foreach ( $kind->fields as $field ) {
					$value = $profile['configuration'][ $field->key ] ?? '';
					if ( ! is_string( $value )
						|| ( 'url' === $field->type && ! CredentialProfileService::is_valid_credential_url( $value ) ) ) {
						$configuration[ $field->key ] = '';
					} else {
						$configuration[ $field->key ] = $value;
					}
				}
			}

			$id    = is_string( $profile['id'] ?? null ) ? $profile['id'] : '';
			$usage = array(
				'available' => false,
				'total'     => null,
				'packages'  => array(),
			);
			if ( $include_details ) {
				try {
					$usage = array( 'available' => true ) + $this->credential_usage->read( $provider, $id );
				} catch ( RuntimeException ) {
					$usage['available'] = false;
				}
			}
			$immutable          = ! empty( $profile['immutable'] );
			$source             = is_string( $profile['source'] ?? null ) ? $profile['source'] : 'file';
			$expiry_observation = array();
			if ( $include_details ) {
				try {
					$expiry_observation = $this->expiry_observations->get( $provider, $id );
				} catch ( RuntimeException ) {
					$expiry_observation = array();
				}
			}
			$profiles[] = array(
				'id'            => $id,
				'provider'      => $provider,
				'label'         => is_string( $profile['label'] ?? null ) ? $profile['label'] : '',
				'kind'          => is_string( $profile['kind'] ?? null ) ? $profile['kind'] : '',
				'configuration' => $configuration,
				'source'        => $source,
				'immutable'     => $immutable,
				'configured'    => ! empty( $profile['configured'] ),
				'editable'      => ! $immutable && 'constant' !== $source,
				'self_destruct' => ! empty( $profile['self_destruct'] ),
				'destroy_on'    => is_string( $profile['destroy_on'] ?? null ) ? $profile['destroy_on'] : null,
				'expiry'        => $expiry_observation,
				'expiry_status' => $include_details ? $this->expiry_reminders->status( $provider, $profile ) : array(),
				'usage'         => array(
					'available' => $usage['available'],
					'total'     => $usage['total'],
					'packages'  => array_map(
						static fn ( array $package ): array => $inventory->package_usage_link( $package, $display_names ),
						$usage['packages']
					),
				),
			);
		}

		return $profiles;
	}

	/**
	 * @param array{available:bool,owners:list<string>,repositories:list<array<string,mixed>&array{target: string, repository_id: string, package_count: int, package_references: list<string>}>} $managed_repositories
	 * @return list<array<string, mixed>>
	 */
	private function webhook_profiles(
		string $provider,
		ProviderAdminMetadata $admin,
		array $managed_repositories,
		bool $webhook_capable
	): array {
		if ( ! $webhook_capable ) {
			return array();
		}

		$profiles = array();
		foreach ( $this->secrets->webhook_profiles( $provider ) as $profile ) {
			$scope      = is_string( $profile['scope'] ?? null ) ? $profile['scope'] : '';
			$immutable  = ! empty( $profile['immutable'] );
			$source     = is_string( $profile['source'] ?? null ) ? $profile['source'] : 'file';
			$profiles[] = array(
				'id'           => is_string( $profile['id'] ?? null ) ? $profile['id'] : '',
				'provider'     => $provider,
				'label'        => is_string( $profile['label'] ?? null ) ? $profile['label'] : '',
				'scope'        => $scope,
				'target'       => is_string( $profile['target'] ?? null ) ? $profile['target'] : '',
				'authority_id' => is_string( $profile['authority_id'] ?? null ) ? $profile['authority_id'] : '',
				'revision'     => is_int( $profile['revision'] ?? null ) ? $profile['revision'] : 1,
				'origin'       => is_string( $profile['origin'] ?? null ) ? $profile['origin'] : 'manual',
				'source'       => $source,
				'immutable'    => $immutable,
				'configured'   => ! empty( $profile['configured'] ),
				'editable'     => ! $immutable && 'constant' !== $source,
				// A scope the provider no longer lists stays visible so it can be deleted, never edited.
				'retired'      => null === $admin->get_webhook_scope( $scope ),
				'usage'        => $this->webhook_profile_usage( $profile, $managed_repositories ),
			);
		}

		// A provider that lists no scopes keeps the list only while saved secrets remain to delete.
		$saved = array_filter( $profiles, static fn ( array $profile ): bool => 'constant' !== $profile['source'] );

		return array() !== $admin->webhook_scopes || array() !== $saved ? $profiles : array();
	}

	/**
	 * @param array<string, mixed> $profile
	 * @param array{
	 *   available: bool,
	 *   repositories: list<array{
	 *     target: string,
	 *     repository_id: string,
	 *     package_count: int,
	 *     package_references: list<string>
	 *   }>
	 * } $managed_repositories
	 * @return array{
	 *   available: bool,
	 *   total: int|null,
	 *   repositories: list<array{
	 *     target: string,
	 *     package_count: int,
	 *     package_references: list<string>
	 *   }>
	 * }
	 */
	private function webhook_profile_usage( array $profile, array $managed_repositories ): array {
		if ( empty( $managed_repositories['available'] ) ) {
			return array(
				'available'    => false,
				'total'        => null,
				'repositories' => array(),
			);
		}

		$scope        = is_string( $profile['scope'] ?? null ) ? strtolower( trim( $profile['scope'] ) ) : '';
		$target       = is_string( $profile['target'] ?? null ) ? WebhookReadiness::repository_key( $profile['target'] ) : '';
		$authority_id = is_string( $profile['authority_id'] ?? null ) ? $profile['authority_id'] : '';
		$matches      = array();
		$total        = 0;

		foreach ( $managed_repositories['repositories'] as $repository ) {
			$repository_target = WebhookReadiness::repository_key( (string) ( $repository['target'] ?? '' ) );
			if ( '' === $repository_target ) {
				continue;
			}

			$repository_id   = $repository['repository_id'];
			$owner           = explode( '/', $repository_target, 2 )[0];
			$matches_profile = match ( $scope ) {
				'repository' => ( '' !== $authority_id && hash_equals( $authority_id, $repository_id ) )
					|| ( '' === $authority_id && '' !== $target && hash_equals( $target, $repository_target ) ),
				'owner'      => '' !== $target && hash_equals( $target, $owner ),
				default      => false,
			};

			if ( ! $matches_profile ) {
				continue;
			}

			$package_count = max( 0, (int) ( $repository['package_count'] ?? 0 ) );
			$total        += $package_count;
			$matches[]     = array(
				'target'             => (string) ( $repository['target'] ?? '' ),
				'package_count'      => $package_count,
				'package_references' => is_array( $repository['package_references'] ?? null )
					? array_values( array_filter( $repository['package_references'], 'is_string' ) )
					: array(),
			);
		}

		return array(
			'available'    => true,
			'total'        => $total,
			'repositories' => $matches,
		);
	}
}
