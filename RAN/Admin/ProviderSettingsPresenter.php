<?php
/**
 * Presents provider settings, branch check evidence, and package readiness state.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use DateTimeImmutable;
use DateTimeZone;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;

/**
 * Builds a display-only provider settings payload.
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
 * @phpstan-type PackageProviderSettings array{default_provider: string, providers: list<PackageProviderChoice>, restore_args?: array<string, string>}
 * @phpstan-import-type StoredBranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 * @phpstan-import-type BranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 */
final readonly class ProviderSettingsPresenter {
	private const MAX_REPOSITORY_PACKAGE_SUMMARIES = 20;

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

		$this->expiry_observations = $expiry_observations ?? new CredentialExpiryObservationStore();

		$this->expiry_reminders = $expiry_reminders ?? new CredentialExpiryReminder(
			$this->providers,
			$this->secrets,
			$this->expiry_observations
		);

		$this->branch_check_evidence = $branch_check_evidence ?? new RepositoryBranchCheckEvidenceStore();

		$this->branch_check_lock = $branch_check_lock ?? new WordPressUpdaterLock();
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
			return array(
				'selected_provider'            => 'gh',
				'providers'                    => $this->tabs( $available, 'gh' ),
				'provider'                     => array(
					'code'                        => 'gh',
					'label'                       => 'GitHub',
					'owner_label'                 => 'Owner',
					'trust_notice'                => null,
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
				'webhook_assistance_readiness' => null,
				'github_supplier'              => array(
					'message'   => $this->github_supplier?->sentence() ?? __( 'GitHub could not load.', 'ran-booster' ),
					'available' => false,
				),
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

		$managed_repositories = $this->managed_repositories( $selected_provider, $selected, true );

		$provider_repositories = $this->managed_repositories( $selected_provider, $selected, false );

		$webhook_readiness   = $this->webhook_assistance_readiness( $selected_provider, $selected );
		$storage_unavailable = false;
		try {

			$credentials = $this->credential_profiles( $selected_provider, $admin, true );

			$webhooks              = $this->webhook_profiles( $selected_provider, $admin, $managed_repositories, $selected instanceof WebhookNormalizer );
			$provider_repositories = $this->with_retained_webhook_evidence(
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
			$credentials           = array();
			$webhooks              = array();
			$public_lookup_profile = null;
			$storage_unavailable   = true;
		}
		$storage_setup_on_save = false;
		if ( ! $storage_unavailable && null === $this->secrets->path() && ! PackageMutationGuard::file_mods_disabled() ) {
			try {
				$provisioner           = $this->secrets_storage ?? new SecretsStorageProvisioner( secrets: $this->secrets );
				$storage_setup_on_save = $provisioner->status()->can_provision_automatically();
			} catch ( Throwable ) {
				$storage_setup_on_save = false;
			}
		}

		return array(

			'github_supplier'              => 'gh' === $selected_provider && null !== $this->github_supplier?->sentence() ? array(
				'message'   => (string) $this->github_supplier->sentence(),
				'available' => true,
			) : null,
			'selected_provider'            => $selected_provider,

			'providers'                    => $this->tabs( $available, $selected_provider ),
			'provider'                     => $this->provider( $selected, $metadata, $admin ) + array(
				'trust_notice' => $this->provider_trust_notice( $selected_provider, $metadata->label ),
			),
			'credential_profiles'          => $credentials,
			'webhook_profiles'             => $webhooks,
			'managed_webhook_repositories' => $managed_repositories,
			'provider_repositories'        => $provider_repositories,
			'public_lookup_profile'        => $public_lookup_profile,
			'secrets_storage_unavailable'  => $storage_unavailable,
			'storage_setup_on_save'        => $storage_setup_on_save,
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
			$code           = $extension['provider_code'] ?? null;
			$file           = $extension['plugin'] ?? null;
			$implementation = $extension['provider_implementation'] ?? null;
			$provider       = is_string( $code ) ? ( $this->providers->all()[ $code ] ?? null ) : null;
			if ( is_string( $code ) && isset( $facts[ $code ] ) && null !== $provider && is_string( $file ) && is_string( $implementation ) && $provider::class === $implementation && defined( 'WP_PLUGIN_DIR' ) && is_file( WP_PLUGIN_DIR . '/' . $file ) && function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) && is_string( $extension['name'] ?? null ) ) {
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
	 * The trust notice for a provider not bundled with Booster, or null for the bundled provider.
	 *
	 * @param array{admitted:bool,message:?string,source_kind:?string,source_name:?string}|null $fact
	 */
	public function provider_trust_notice( string $provider_code, ?string $provider_label = null, ?array $fact = null ): ?string {
		$fact ??= $this->overview_provider_facts()[ $provider_code ] ?? null;
		if ( null === $fact || ! $fact['admitted'] || 'bundled' === $fact['source_kind'] ) {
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
	 * Where an operator restores a Git provider that is not registered: the GitHub provider page while a
	 * plugin's claim on GitHub failed or conflicts, or the bundled module failed to load, otherwise Extensions,
	 * which lists the providers to install or activate.
	 *
	 * @return array{page: string, tab?: string}
	 */
	public function provider_restore_args( string $provider_code ): array {
		return 'gh' === $provider_code && ( $this->providers->bundled_github_failed() || in_array( $this->providers->github_supplier(), array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT ), true ) )
			? array(
				'page' => 'ran-booster',
				'tab'  => 'gh',
			)
			: array( 'page' => 'ran-booster-extensions' );
	}

	/**
	 * Who supplies GitHub, for Troubleshooting.
	 *
	 * @return array{message:?string}
	 */
	public function github_supplier_diagnostics(): array {
		return array( 'message' => $this->github_supplier?->sentence() );
	}

	/** @return array<string, mixed>|null */
	private function webhook_assistance_readiness( string $provider_code, RepositoryProvider $provider ): ?array {

		if ( null === $this->webhook_assistance || ! $provider instanceof WebhookNormalizer ) {
			return null;
		}

		try {
			$endpoint = rest_url( 'ran-booster/v1/webhooks/' . rawurlencode( $provider_code ) );

			return $this->webhook_assistance->evaluate( $provider_code, $endpoint );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Build provider and credential choices for package forms and the picker.
	 *
	 * @return PackageProviderSettings
	 */

	public function build_package_form( ?string $default_provider = null ): array {
		$providers = $this->package_providers();

		$package_provider_codes = array_column(
			array_filter( $providers, static fn ( array $provider ): bool => true === $provider['deploy'] ),
			'code'
		);
		// With no provider the pages still load: the install form says so and a package's edit page shows its provider as unavailable.
		if ( ! is_string( $default_provider ) || ! in_array( $default_provider, $package_provider_codes, true ) ) {
			$default_provider = $package_provider_codes[0] ?? '';
		}

		return array(

			'default_provider' => $default_provider,
			'providers'        => $providers,
		) + ( array() === $providers ? array( 'restore_args' => $this->provider_restore_args( 'gh' ) ) : array() );
	}

	/**
	 * Build package controls without replacing an existing package's provider.
	 *
	 * An unavailable provider is represented as inert display data so the saved
	 * identity remains visible and can become operational again if that provider
	 * is registered later.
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
	 * Build display-only branch readiness for one managed package.
	 *
	 * This proves only Booster's local receiver, saved repository identity and
	 * local secret coverage. A remote provider webhook is deliberately not
	 * inferred from this projection.
	 *
	 * @return array{
	 *     provider_code: string,
	 *     retained: bool,
	 *     site: array{status: string, reason_codes: list<string>, callback_url: string},
	 *     repository: array<string, mixed>|null,
	 *     webhook_settings_url: string,
	 *     identity_conflicts?: list<array{display_name: string, settings_url: string}>
	 * }|null
	 */
	public function build_package_branch_readiness( Package $package ): ?array {

		if ( ! in_array( $package->get_source(), array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ), true ) || null === $this->webhook_assistance ) {
			return null;
		}

		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		if ( '' === $provider_code ) {
			return null;
		}

		try {
			$provider = $this->providers->get( $provider_code );
			if ( ! $provider instanceof WebhookNormalizer ) {
				return null;
			}
			$readiness = $this->webhook_assistance_readiness( $provider_code, $provider );
			if ( null === $readiness ) {
				return null;
			}
			if ( PackageSource::RELEASE_ASSET === $package->get_source() ) {
				$retention = $this->build_package_webhook_retention( $package );
				if ( null === $retention ) {
					return null;
				}
				$repo_key           = WebhookReadiness::repository_key( (string) $package->get_repository() );
				$has_conflict       = '' !== $repo_key && in_array( $repo_key, $readiness['conflicting_repository_keys'] ?? array(), true );
				$identity_conflicts = $has_conflict ? $this->identity_conflict_packages( $provider_code, $package ) : array();

				return array(
					'provider_code'        => $provider_code,
					'retained'             => true,
					'site'                 => $readiness['site'],
					'repository'           => array(
						'repository_id'         => $has_conflict ? null : $retention['repository_id'],
						'repository'            => $retention['repository'],
						'reason_codes'          => $has_conflict ? array( 'repository_identity_conflict' ) : array(),
						'local_secret_coverage' => $retention['local_secret_coverage'],
					),
					'webhook_settings_url' => $retention['provider_webhooks_url'],
					'identity_conflicts'   => $identity_conflicts,
				);
			}

			$repository_id = $package->get_provider_repository_id();
			$repository    = WebhookReadiness::repository_key( (string) $package->get_repository() );
			$match         = null;
			foreach ( $readiness['repositories'] as $candidate ) {
				if ( ! is_array( $candidate ) ) {
					continue;
				}
				$candidate_id = $candidate['repository_id'] ?? null;
				if ( is_string( $repository_id ) && '' !== $repository_id && $repository_id === $candidate_id ) {
					$match = $candidate;
					break;
				}
				if ( WebhookReadiness::repository_key( (string) ( $candidate['repository'] ?? '' ) ) === $repository ) {
					$match = $candidate;
				}
			}

			return array(
				'provider_code'        => $provider_code,
				'retained'             => false,
				'site'                 => $readiness['site'],
				'repository'           => $match,
				'webhook_settings_url' => (string) ( $this->repository_webhook_settings_url(
					$provider,
					(string) $package->get_repository()
				) ?? '' ),
				'identity_conflicts'   => $this->identity_conflict_packages( $provider_code, $package ),
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Whether another managed package on the same provider disagrees with this package's saved repository identity.
	 */
	public function has_repository_identity_conflict( Package $package ): bool {
		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		if ( '' === $provider_code ) {
			return false;
		}

		try {
			return array() !== $this->identity_conflict_packages( $provider_code, $package );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * @param string|null $checked_at Populated with the exact UTC ISO-8601 timestamp bound to this check.
	 * @return BranchCheckOutcome
	 */
	public function check_package_repository_branch( string $type, Package $package, ?string &$checked_at = null ): string {
		$checked_at = gmdate( 'Y-m-d\\TH:i:s\\Z' );
		if ( PackageSource::BRANCH !== $package->get_source() ) {
			return 'unable_to_check';
		}
		$began               = false;
		$profile_id          = null;
		$profile_fingerprint = '';
		try {
			$profile_id          = $this->effective_branch_check_profile( $package );
			$profile_fingerprint = $this->branch_check_evidence->profile_fingerprint_for( $package, $profile_id );
			$result              = $this->branch_check_lock->run(
				function () use ( $type, $package, $profile_id, &$began ): string {
					$progress = $this->branch_check_evidence->begin_check( $type, $package, $profile_id );
					$began    = true;
					return $this->check_package_repository_branch_while_locked( $package, $profile_id, $progress );
				},
				'Another package operation is in progress.',
				'The package operation lock could not be released.',
				'branch_check'
			);
		} catch ( Throwable $failure ) {
			$this->log_branch_check_exception( 'repository branch check failed', $failure, $package, 'branch_check' );
			$result = 'unable_to_check';
		}
		// A ran_booster_activity_recorded listener runs after the check's result is settled, never inside its recording.
		return $began ? \RAN\Activity\ActivityStore::announce_after(
			function () use ( $type, $package, $profile_id, $result, $profile_fingerprint, &$checked_at ): string {
				return $this->record_package_repository_branch_check( $type, $package, $profile_id, $result, $profile_fingerprint, $checked_at );
			}
		) : 'unable_to_check';
	}

	/** @return BranchCheckOutcome */
	private function check_package_repository_branch_while_locked( Package $package, ?string $profile_id, \RAN\Activity\ActivityProgress $progress ): string {
		try {
			$provider = $this->providers->get( (string) $package->get_provider_code() );
		} catch ( UnknownProvider ) {
			return 'provider_unavailable';
		} catch ( Throwable $failure ) {
			$this->log_branch_check_exception( 'repository branch check provider lookup failed', $failure, $package, 'provider_lookup' );
			return 'unable_to_check';
		}

		$archive = null;
		$result  = 'unable_to_check';
		try {
			$repository = $package->get_repository()->reference;
			if ( ! $repository->private && null === $repository->credential_id ) {
				$credential_id = $provider instanceof RepositoryBrowser
					&& true === $provider->get_public_repository_browse_metadata()?->supports_provider_default_profile
						? $profile_id
						: null;

				$repository = new RepositoryReference(
					$repository->locator,
					$repository->provider_repository_id,
					false,
					$credential_id
				);
			}

			$archive      = $provider->prepare_archive( new ArchiveRequest( $repository, (string) $package->get_branch(), progress: $progress ) );
			$resolved_ref = $archive->get_resolved_ref();
			if ( '' !== trim( $resolved_ref )
				&& strlen( $resolved_ref ) <= 191
				&& ! preg_match( '/[\x00-\x1F\x7F]/', $resolved_ref )
			) {
				$subdirectory = $package->get_subdirectory();
				if ( is_string( $subdirectory ) && '' !== $subdirectory
					&& $provider instanceof RepositoryPathInspector
				) {
					try {
						$result = $provider->repository_path_exists( $repository, $resolved_ref, $subdirectory )
							? 'verified'
							: 'subdirectory_unavailable';
					} catch ( Throwable $failure ) {
						$this->log_branch_check_exception( 'repository branch check subdirectory inspection failed', $failure, $package, 'subdirectory_check' );
						$result = 'subdirectory_unverified';
					}
				} elseif ( is_string( $subdirectory ) && '' !== $subdirectory ) {
					$result = 'subdirectory_deferred';
				} else {
					$result = 'verified';
				}
			}
		} catch ( Throwable $failure ) {
			$this->log_branch_check_exception( 'repository branch check failed', $failure, $package, 'prepare_archive' );
			$result = RepositoryBranchCheckEvidenceStore::outcome_from_failure( ProviderFailure::from_throwable( $failure ) );
		} finally {
			if ( null !== $archive ) {
				try {
					$archive->cleanup();
				} catch ( Throwable $failure ) {
					$this->log_branch_check_exception( 'repository branch check archive cleanup failed', $failure, $package, 'archive_cleanup' );
					$result = 'unable_to_check';
				}
			}
		}

		return $result;
	}

	/**
	 * @param BranchCheckOutcome $outcome
	 * @param string|null        $checked_at
	 * @return BranchCheckOutcome
	 */
	private function record_package_repository_branch_check(
		string $type,
		Package $package,
		?string $profile_id,
		string $outcome,
		string $profile_fingerprint,
		?string &$checked_at = null
	): string {
		try {
			$this->branch_check_evidence->record( $type, $package, $profile_id, $outcome, $profile_fingerprint );
			$exact_at = $this->branch_check_evidence->last_recorded_checked_at();
			if ( null !== $exact_at ) {
				$checked_at = $exact_at;
			}
		} catch ( Throwable $failure ) {
			$this->log_branch_check_exception( 'repository branch check evidence recording failed', $failure, $package, 'record_evidence' );
			return 'unable_to_check';
		}

		return $outcome;
	}

	private function log_branch_check_exception( string $message, Throwable $failure, Package $package, string $step ): void {
		BoosterLogger::log_exception(
			$message,
			$failure,
			array_filter(
				array(
					'operation' => 'branch_check',
					'provider'  => (string) ( $package->get_provider_code() ?? '' ),
					'step'      => $step,
				)
			)
		);
	}

	/**
	 * Confirm repository: look the saved address up on the provider, with the access the branch check
	 * uses, and compare its ID with the saved one. Read-only: a package stays bound to the repository
	 * ID it was adopted with (AdoptionIdentity), so a different ID is reported, never recorded.
	 *
	 * @return array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}
	 */
	public function confirm_package_repository( Package $package ): array {
		$provider_code = (string) $package->get_provider_code();
		$request       = array(
			'provider'          => $provider_code,
			'repository'        => (string) $package->get_repository(),
			'credential_id'     => $package->get_credential_id(),
			'deployment_policy' => DeploymentPolicy::MANUAL->value,
		);
		try {
			$provider = $this->providers->get( $provider_code );
			$profile  = $package->is_private() || '' !== $package->get_credential_id() ? null : $this->effective_branch_check_profile( $package );
			$trusted  = null !== $profile && $provider instanceof RepositoryBrowser
				&& true === $provider->get_public_repository_browse_metadata()?->supports_provider_default_profile
				? array( 'profile_id' => $profile )
				: null;
			$resolved = ( new PackageRepositoryRequestResolver( $this->providers ) )->resolve( $request, $trusted );
			$id       = (string) $resolved['provider_repository_id'];
			$locator  = (string) $resolved['repository'];
			$result   = match ( true ) {
				! hash_equals( (string) $package->get_provider_repository_id(), $id ) => array(
					'outcome'       => 'different',
					'repository'    => $locator,
					'repository_id' => $id,
				),
				WebhookReadiness::repository_key( $locator ) !== WebhookReadiness::repository_key( $request['repository'] ) => array(
					'outcome'    => 'renamed',
					'repository' => $locator,
				),
				default => array( 'outcome' => 'current' ),
			};
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'repository identity confirmation failed',
				$failure,
				array(
					'operation' => 'repository_confirm',
					'provider'  => $provider_code,
					'step'      => 'repository_confirm',
				)
			);
			return array( 'outcome' => 'unavailable' );
		}
		BoosterLogger::log(
			'repository identity confirmed',
			array(
				'event'        => 'repository_identity_confirmed',
				'operation'    => 'repository_confirm',
				'outcome_code' => $result['outcome'],
				'package_slug' => (string) $package->get_slug(),
				'provider'     => $provider_code,
				'step'         => 'repository_confirm',
			)
		);

		return $result;
	}

	/**
	 * Returns the current non-secret access state for a one-time branch-check result.
	 *
	 * The dashboard may cache that result briefly, but credential replacement and
	 * default public-profile changes must require a fresh remote check.
	 */
	public function package_repository_branch_check_access_fingerprint( Package $package ): string {
		return $this->branch_check_evidence->profile_fingerprint_for( $package, $this->effective_branch_check_profile( $package ) );
	}

	/**
	 * @return array{
	 *   outcome?: StoredBranchCheckOutcome,
	 *   checked_at?: string,
	 *   update_attempt?: array{outcome: StoredBranchCheckOutcome, at: string}
	 * }|null
	 */
	public function package_repository_branch_evidence( string $type, Package $package ): ?array {
		$check   = $this->branch_check_evidence->find( $type, $package, $this->effective_branch_check_profile( $package ) );
		$attempt = $this->latest_matching_update_attempt_evidence( $type, $package );
		if ( null === $check && null === $attempt ) {
			return null;
		}
		$evidence = $check ?? array();
		if ( null !== $attempt ) {
			$evidence['update_attempt'] = $attempt;
		}

		return $evidence;
	}

	/**
	 * The newest eligible terminal branch-update attempt matching this package's current repository,
	 * branch, credential, and credential-access generation, when its outcome describes repository or
	 * provider reachability.
	 *
	 * @return array{outcome: StoredBranchCheckOutcome, at: string}|null
	 */
	private function latest_matching_update_attempt_evidence( string $type, Package $package ): ?array {
		if ( ! isset( $this->deployment_attempts ) || PackageSource::BRANCH !== $package->get_source() ) {
			return null;
		}
		$adoption_token = AdoptionIdentity::of( $package );
		$slug           = (string) $package->get_slug();
		if ( null === $adoption_token || '' === $slug ) {
			return null;
		}
		$provider_code       = (string) $package->get_provider_code();
		$provider_id         = (string) ( $package->get_provider_repository_id() ?? '' );
		$repository          = (string) $package->get_repository();
		$branch              = (string) $package->get_branch();
		$is_private          = (bool) $package->get_private();
		$credential_id       = '' === $package->get_credential_id() ? null : $package->get_credential_id();
		$uses_credential     = null !== $credential_id || $is_private;
		$current_generation  = $uses_credential ? $this->branch_check_evidence->current_generation() : null;
		$provider_missing    = ! isset( $this->providers->metadata()[ $provider_code ] );
		$utc                 = new DateTimeZone( 'UTC' );
		$page_size           = 20;
		$before_id           = null;
		$before_completed_at = null;
		$pages               = 0;

		while ( $pages < 5000 ) {
			++$pages;
			try {
				$attempts = $this->deployment_attempts->recent_terminal_package_attempts(
					$type,
					$slug,
					$adoption_token,
					$page_size,
					$before_id,
					RepositoryBranchCheckEvidenceStore::DEPLOYMENT_EVIDENCE_CODES,
					$before_completed_at
				);
			} catch ( Throwable ) {
				return null;
			}
			if ( array() === $attempts ) {
				return null;
			}

			foreach ( $attempts as $attempt ) {
				if ( ! $attempt->get_state()->is_terminal() ) {
					continue;
				}
				$data    = $attempt->safe_data();
				$request = $attempt->get_request();
				$code    = $data['outcome_code'];
				$at      = $data['finished_at'];
				if ( null === $code || null === $at
					|| 'update' !== $data['operation']
					|| PackageSource::BRANCH->value !== $data['package_source']
					|| null !== $request->selected_commit
					|| null !== $request->expected_identifier
					|| $provider_code !== $data['provider']
					|| $provider_id !== $data['provider_repository_id']
					|| $repository !== $request->repository
					|| $branch !== $request->configured_branch
					|| ( 'webhook' !== $data['source'] && $branch !== $data['requested_ref'] )
					|| $is_private !== $request->is_private
					|| $credential_id !== $request->credential_id ) {
					continue;
				}
				if ( null !== $current_generation ) {
					if ( $current_generation > 0 && $request->credential_generation !== $current_generation ) {
						continue;
					}
					if ( 0 === $current_generation && null !== $request->credential_generation && 0 !== $request->credential_generation ) {
						continue;
					}
				}
				if ( $provider_missing && \RAN\Deployment\DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE === $code ) {
					continue;
				}
				$outcome = RepositoryBranchCheckEvidenceStore::outcome_from_deployment_code( $code, $branch === $data['requested_ref'] );
				if ( null === $outcome ) {
					continue;
				}
				$parsed = 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $at )
					? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $at, $utc )
					: false;
				if ( ! $parsed instanceof DateTimeImmutable || $parsed->format( 'Y-m-d H:i:s' ) !== $at ) {
					continue;
				}

				return array(
					'outcome' => $outcome,
					'at'      => $parsed->format( 'Y-m-d\TH:i:s\Z' ),
				);
			}

			$last_attempt        = $attempts[ count( $attempts ) - 1 ];
			$last_data           = $last_attempt->safe_data();
			$next_before_id      = $last_attempt->get_id();
			$next_before_at      = $last_data['finished_at'] ?? $last_data['created_at'];
			$cursor_did_not_move = null !== $before_id
				&& null !== $before_completed_at
				&& ( $next_before_at > $before_completed_at
					|| ( $next_before_at === $before_completed_at && $next_before_id >= $before_id ) );
			if ( count( $attempts ) < $page_size || $cursor_did_not_move ) {
				return null;
			}
			$before_id           = $next_before_id;
			$before_completed_at = $next_before_at;
		}

		return null;
	}

	private function effective_branch_check_profile( Package $package ): ?string {
		if ( $package->is_private() || '' !== $package->get_credential_id() ) {
			return $package->get_credential_id();
		}
		// The default lookup profile is a saved credential: without secret authority, the check stays anonymous (#1329).
		return CredentialAuthority::held() ? $this->public_lookup_profiles->get( (string) $package->get_provider_code() ) : null;
	}

	/**
	 * Build display-only evidence for webhook setup retained by a release package.
	 *
	 * Local signing coverage never claims that a matching remote hook exists.
	 *
	 * @return array{
	 *   available: bool,
	 *   provider_code: string,
	 *   repository_id: string,
	 *   repository: string,
	 *   local_secret_coverage: string,
	 *   provider_webhooks_url: string
	 * }|null
	 */
	public function build_package_webhook_retention( Package $package ): ?array {
		if ( PackageSource::RELEASE_ASSET !== $package->get_source() ) {
			return null;
		}

		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		$repository_id = AdminRoutes::repository_id( $package->get_provider_repository_id() );
		$repository    = trim( (string) $package->get_repository() );
		if ( '' === $provider_code || '' === $repository_id || '' === $repository ) {
			return null;
		}

		$provider_webhooks_url = '';
		try {
			$provider              = $this->providers->get( $provider_code );
			$provider_webhooks_url = (string) ( $this->repository_webhook_settings_url( $provider, $repository ) ?? '' );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Retained local evidence remains useful while a provider is unavailable.
		} catch ( Throwable ) {
			// The retained local evidence remains useful while a provider is unavailable.
		}

		try {
			$profiles  = $this->secrets->webhook_profiles( $provider_code );
			$coverage  = WebhookReadiness::local_secret_coverage( $repository, $repository_id, $profiles );
			$available = true;
		} catch ( Throwable ) {
			$coverage  = 'unknown';
			$available = false;
		}

		return array(
			'available'             => $available,
			'provider_code'         => $provider_code,
			'repository_id'         => $repository_id,
			'repository'            => $repository,
			'local_secret_coverage' => $coverage,
			'provider_webhooks_url' => $provider_webhooks_url,
		);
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
	 * Build the display-only credential candidates for Transporter export. The provider's public lookup profile is a
	 * candidate even when no package uses it.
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
			$credentials = array();
			foreach ( $profile_ids as $id ) {
				$profile       = $profiles[ $id ] ?? null;
				$packages      = $candidates[ $id ] ?? array();
				$kind          = is_array( $profile ) ? $admin->get_credential_kind( (string) ( $profile['kind'] ?? '' ) ) : null;
				$source        = is_array( $profile ) && is_string( $profile['source'] ?? null ) ? $profile['source'] : '';
				$self_destruct = is_array( $profile ) && ! empty( $profile['self_destruct'] );
				$lookup        = is_array( $profile ) && (string) $id === $lookup_id;
				$reason        = ! is_array( $profile ) ? 'missing' : ( 'file' !== $source ? 'configuration' : ( $self_destruct ? 'self_destruct' : ( array() === $packages && ! $lookup ? 'unassociated' : '' ) ) );
				$credentials[] = array(
					'id'            => is_array( $profile ) ? $id : '',
					'label'         => is_array( $profile ) && is_string( $profile['label'] ?? null ) ? $profile['label'] : '',
					'kind_label'    => null !== $kind ? $kind->short_label : ( is_array( $profile ) ? (string) ( $profile['kind'] ?? '' ) : '' ),
					'available'     => '' === $reason && ! empty( $profile['configured'] ),
					'reason'        => $reason,
					'destroy_on'    => is_array( $profile ) && is_string( $profile['destroy_on'] ?? null ) ? $profile['destroy_on'] : null,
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

	/**
	 * Registered providers remain available even when they omit an optional
	 * package capability or package-admin metadata.
	 *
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
					$profiles = array();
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

			$providers[] = array(
				'code'                                   => $code,
				'label'                                  => $metadata->label,

				'owner_label'                            => $metadata->owner_label,

				'repository_url_base'                    => $metadata->repository_url_base,

				'credentials_url'                        => null !== $admin && array() !== $admin->credential_kinds
					? 'admin.php?page=ran-booster&tab=' . rawurlencode( $code ) . '&view=credentials'
					: '',
				'available'                              => true,
				'browse'                                 => $provider instanceof RepositoryBrowser,
				'list_branches'                          => $provider instanceof RepositoryBranchLister,
				'credentialed_public_browse'             => $provider instanceof RepositoryBrowser
					&& null !== $provider->get_public_repository_browse_metadata(),
				'provider_default_public_lookup_profile' => $provider instanceof RepositoryBrowser
					&& true === $provider->get_public_repository_browse_metadata()?->supports_provider_default_profile,
				'deploy'                                 => true,
				'webhooks'                               => $provider instanceof WebhookNormalizer,
				'default_credential_id'                  => $this->default_credential_id( $credentials ),

				'credential_kind_labels'                 => null === $admin ? array() : array_column( array_map( $this->credential_kind( ... ), $admin->credential_kinds ), 'short_label', 'code' ),
				'credential_example'                     => $this->credential_example( $admin ),
				'credential_permission_hint'             => $this->credential_permission_hint( $admin ),
				'trust_notice'                           => $this->provider_trust_notice( $code, $metadata->label, $facts[ $code ] ?? null ),
				'credential_profiles'                    => $credentials,
				'public_lookup'                          => $this->package_public_lookup( $provider, $code, $credentials ),
			);
		}

		return $providers;
	}

	/**
	 * Provider-supplied credential noun phrase from ProviderSetupMetadata, falling back to a neutral phrase (#891, #1622).
	 */
	private function credential_example( ?ProviderAdminMetadata $admin ): string {
		$example = null !== $admin && null !== $admin->setup ? $admin->setup->credential_example : null;

		return is_string( $example ) && '' !== $example
			? $example
			: __( 'an access token', 'ran-booster' );
	}

	/**
	 * Concise read-permission hint from ProviderSetupMetadata, falling back to empty when not supplied (#891, #1622).
	 */
	private function credential_permission_hint( ?ProviderAdminMetadata $admin ): string {
		$hint = null !== $admin && null !== $admin->setup ? $admin->setup->credential_permission_hint : null;

		return is_string( $hint ) ? $hint : '';
	}

	/**
	 * @param list<PackageCredential> $credentials Display-safe credential profiles.
	 */
	private function default_credential_id( array $credentials ): string {
		foreach ( $credentials as $credential ) {
			if ( 'constant' === $credential['source'] ) {
				return (string) $credential['id'];
			}
		}

		return 1 === count( $credentials ) ? (string) $credentials[0]['id'] : '';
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

	/**
	 * @return array<string, RepositoryProvider>
	 */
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

	/**
	 * @return array<string, mixed>
	 */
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
			'capabilities'                => array(
				'browse'                                 => $provider instanceof RepositoryBrowser,
				'list_branches'                          => $provider instanceof RepositoryBranchLister,
				'credentialed_public_browse'             => $provider instanceof RepositoryBrowser
					&& null !== $provider->get_public_repository_browse_metadata(),
				'provider_default_public_lookup_profile' => $provider instanceof RepositoryBrowser
					&& true === $provider->get_public_repository_browse_metadata()?->supports_provider_default_profile,
				'archive'                                => true,
				'webhooks'                               => $provider instanceof WebhookNormalizer,
				'webhook_lifecycle'                      => $provider instanceof RepositoryWebhookLifecycle,
				'package'                                => true,
				'credentials'                            => $provider instanceof CredentialValidator,
			),
		);
	}

	private function webhook_verification_scheme( RepositoryProvider $provider ): string {
		if ( ! $provider instanceof WebhookNormalizer ) {
			return WebhookVerificationSchemePolicy::HUB_HMAC_SHA256;
		}

		try {
			$policy = $provider->get_webhook_policy();
			if ( $policy instanceof WebhookVerificationSchemePolicy ) {
				$scheme = $policy->get_verification_scheme();
				if ( in_array( $scheme, WebhookVerificationSchemePolicy::SCHEMES, true ) ) {
					return $scheme;
				}
			}
		} catch ( Throwable ) {
			return WebhookVerificationSchemePolicy::HUB_HMAC_SHA256;
		}

		return WebhookVerificationSchemePolicy::HUB_HMAC_SHA256;
	}

	/**
	 * List repository targets already managed by Booster without mutating package rows.
	 *
	 * @return array{available: bool, owners: list<string>, repositories: list<array<string, mixed>&array{target: string, repository_id: string, package_count: int, package_references: list<string>}>}
	 */
	private function managed_repositories( string $provider, RepositoryProvider $repository_provider, bool $branch_only ): array {
		if ( null === $this->plugins || null === $this->themes ) {
				return array(
					'available'    => false,
					'owners'       => array(),
					'repositories' => array(),
				);
		}

		try {
			$packages = $this->provider_packages( $provider );
		} catch ( Throwable ) {
				return array(
					'available'    => false,
					'owners'       => array(),
					'repositories' => array(),
				);
		}

		$owners       = array();
		$repositories = array();
		$conflicts    = WebhookReadiness::identity_conflicts( array_column( $packages, 'package' ) );
		foreach ( $packages as $index => $entry ) {
			$package = $entry['package'];
			$source  = $package->get_source();
			if ( $branch_only && PackageSource::BRANCH !== $source ) {
				continue;
			}

			$target        = trim( (string) $package->get_repository() );
			$repository_id = AdminRoutes::repository_id( $package->get_provider_repository_id() );
			if ( '' === $target ) {
				continue;
			}
			$identity_conflict = isset( $conflicts[ $index ] );

			// Provider IDs, not mutable locators or package source, are the live-row
			// authority. An absent ID stays visible for review but is never operable.
			$key   = '' === $repository_id
				? 'historical:' . hash( 'sha256', WebhookReadiness::repository_key( $target ) . '|' . $source->value )
				: $repository_id;
			$parts = explode( '/', trim( $target, '/' ), 2 );
			if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) ) {
				$owners[ strtolower( $parts[0] ) ] = $parts[0];
			}
			if ( ! isset( $repositories[ $key ] ) ) {
				$repositories[ $key ] = array(
					'target'                        => $target,
					'repository_id'                 => $repository_id,
					'sources'                       => array( $source->value => true ),
					'historical'                    => '' === $repository_id || $identity_conflict,
					'identity_conflict'             => $identity_conflict,
					'package_count'                 => 0,
					'automatic_count'               => 0,
					'has_automatic_branch_consumer' => false,
					'package_references'            => array(),
					'branch_package_references'     => array(),
					'package_summaries'             => array(),
					'identity_packages'             => array(),
					'deployment_policies'           => array(
						'automatic' => 0,
						'manual'    => 0,
						'disabled'  => 0,
					),
					'repository_url'                => $identity_conflict ? null : $this->repository_url( $repository_provider, $target ),
					'webhook_settings_url'          => PackageSource::BRANCH === $source && ! $identity_conflict
						? $this->repository_webhook_settings_url( $repository_provider, $target )
						: null,
				);
			}
			if ( $identity_conflict ) {
				$repositories[ $key ]['historical']           = true;
				$repositories[ $key ]['identity_conflict']    = true;
				$repositories[ $key ]['repository_url']       = null;
				$repositories[ $key ]['webhook_settings_url'] = null;
			} elseif ( PackageSource::BRANCH === $source && null === $repositories[ $key ]['webhook_settings_url'] ) {
				$repositories[ $key ]['webhook_settings_url'] = $this->repository_webhook_settings_url( $repository_provider, $target );
			}

			$repositories[ $key ]['sources'][ $source->value ] = true;
			++$repositories[ $key ]['package_count'];
			$repositories[ $key ]['package_references'][] = (string) $package->get_identifier();
			if ( PackageSource::BRANCH === $source ) {
				$repositories[ $key ]['branch_package_references'][] = (string) $package->get_identifier();
				if ( 'automatic' === $package->get_deployment_policy()->value ) {
					$repositories[ $key ]['has_automatic_branch_consumer'] = true;
				}
			}
			if ( self::MAX_REPOSITORY_PACKAGE_SUMMARIES > count( $repositories[ $key ]['package_summaries'] ) ) {
				$repositories[ $key ]['package_summaries'][] = $this->package_summary( $package, $source, $entry['type'] );
			}
			// A review-only row links every package behind its identity problem, including those in other rows.
			if ( '' === $repository_id || $identity_conflict ) {
				foreach ( array_merge( array( $index ), $conflicts[ $index ] ?? array() ) as $affected ) {
					$repositories[ $key ]['identity_packages'][ $packages[ $affected ]['type'] . ':' . $packages[ $affected ]['package']->get_identifier() ] = $affected;
				}
			}
			$policy = $package->get_deployment_policy()->value;
			++$repositories[ $key ]['deployment_policies'][ $policy ];
			if ( 'automatic' === $policy ) {
				++$repositories[ $key ]['automatic_count'];
			}
		}

		foreach ( $repositories as &$repository ) {
			sort( $repository['package_references'], SORT_STRING );
			sort( $repository['branch_package_references'], SORT_STRING );
			usort( $repository['package_summaries'], static fn ( array $left, array $right ): int => strcmp( $left['identifier'], $right['identifier'] ) );
			$repository['package_summaries_omitted'] = max( 0, $repository['package_count'] - count( $repository['package_summaries'] ) );
			ksort( $repository['identity_packages'], SORT_STRING );
			$repository['identity_packages_omitted'] = max( 0, count( $repository['identity_packages'] ) - self::MAX_REPOSITORY_PACKAGE_SUMMARIES );
			$repository['identity_packages']         = array_map(
				fn ( int $affected ): array => $this->package_summary( $packages[ $affected ]['package'], $packages[ $affected ]['package']->get_source(), $packages[ $affected ]['type'] ),
				array_values( array_slice( $repository['identity_packages'], 0, self::MAX_REPOSITORY_PACKAGE_SUMMARIES ) )
			);
			$source_keys                             = array_keys( $repository['sources'] );
			sort( $source_keys, SORT_STRING );
			$repository['source'] = 2 === count( $source_keys ) ? 'mixed' : ( $source_keys[0] ?? PackageSource::BRANCH->value );
			unset( $repository['sources'] );
		}
		unset( $repository );

		ksort( $repositories, SORT_NATURAL | SORT_FLAG_CASE );
		ksort( $owners, SORT_NATURAL | SORT_FLAG_CASE );

		return array(
			'available'    => true,
			'owners'       => array_values( $owners ),
			'repositories' => array_values( $repositories ),
		);
	}

	/**
	 * The packages that disagree with this one about its repository's identity.
	 *
	 * @return list<array{display_name: string, settings_url: string}>
	 */
	private function identity_conflict_packages( string $provider, Package $package ): array {
		$packages = $this->provider_packages( $provider );
		$self     = null;
		foreach ( $packages as $index => $entry ) {
			if ( $entry['package']->get_identifier() === $package->get_identifier() && ( $entry['package'] instanceof \RAN\Theme ) === ( $package instanceof \RAN\Theme ) ) {
				$self = $index;
			}
		}
		$others = null === $self ? array() : WebhookReadiness::identity_conflicts( array_column( $packages, 'package' ) )[ $self ] ?? array();

		return array_map(
			fn ( int $other ): array => array_intersect_key(
				$this->package_summary( $packages[ $other ]['package'], $packages[ $other ]['package']->get_source(), $packages[ $other ]['type'] ),
				array_flip( array( 'display_name', 'settings_url' ) )
			),
			array_slice( $others, 0, self::MAX_REPOSITORY_PACKAGE_SUMMARIES )
		);
	}

	/**
	 * One provider's managed plugins and themes.
	 *
	 * @return list<array{package: Package, type: 'plugin'|'theme'}>
	 */
	private function provider_packages( string $provider ): array {
		$packages = array();
		foreach ( array(
			'plugin' => $this->plugins?->all_deployment_plugins() ?? array(),
			'theme'  => $this->themes?->all_deployment_themes() ?? array(),
		) as $type => $typed ) {
			foreach ( $typed as $package ) {
				if ( $package->get_provider_code() === $provider ) {
					$packages[] = array(
						'package' => $package,
						'type'    => $type,
					);
				}
			}
		}

		return $packages;
	}

	/** @return array{type:string,identifier:string,display_name:string,settings_url:string,source:string,source_revision:int,branch:string,subdirectory:string,deployment_policy:string} */
	private function package_summary( Package $package, PackageSource $source, string $type ): array {
		$identifier = (string) $package->get_identifier();
		$page       = 'theme' === $type ? 'ran-booster-themes' : 'ran-booster-plugins';

		return array(
			'type'              => $type,
			'identifier'        => $identifier,
			'display_name'      => $package->get_display_name(),
			'settings_url'      => $this->can_open_package( $type )
				? ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
					. '?page=' . $page . '&package=' . rawurlencode( $identifier )
				: '',
			'source'            => $source->value,
			'source_revision'   => $package->get_source_revision(),
			'branch'            => (string) $package->get_branch(),
			'subdirectory'      => (string) $package->get_subdirectory(),
			'deployment_policy' => $package->get_deployment_policy()->value,
		);
	}

	/**
	 * @param array<string, mixed> $provider_repositories
	 * @param array<string, mixed> $branch_repositories
	 * @return array<string, mixed>
	 */
	private function with_retained_webhook_evidence(
		array $provider_repositories,
		array $branch_repositories,
		string $provider_code
	): array {
		try {
			$profiles           = $this->secrets->webhook_profiles( $provider_code );
			$evidence_available = true;
		} catch ( Throwable ) {
			$profiles           = array();
			$evidence_available = false;
		}

		$branches = is_array( $branch_repositories['repositories'] ?? null )
			? $branch_repositories['repositories']
			: array();
		if ( ! is_array( $provider_repositories['repositories'] ?? null ) ) {
			return $provider_repositories;
		}
		foreach ( $provider_repositories['repositories'] as &$repository ) {
			if ( ! is_array( $repository ) || PackageSource::RELEASE_ASSET->value !== ( $repository['source'] ?? null ) ) {
				continue;
			}

			$locator       = (string) ( $repository['target'] ?? '' );
			$repository_id = (string) ( $repository['repository_id'] ?? '' );
			$references    = array();
			foreach ( $branches as $branch ) {
				if ( ! is_array( $branch ) ) {
					continue;
				}
				$branch_id      = (string) ( $branch['repository_id'] ?? '' );
				$branch_locator = (string) ( $branch['target'] ?? '' );
				if ( ( '' !== $repository_id && '' !== $branch_id && hash_equals( $repository_id, $branch_id ) )
					|| WebhookReadiness::repository_key( $locator ) === WebhookReadiness::repository_key( $branch_locator )
				) {
					$references = array_merge(
						$references,
						array_values( array_filter( $branch['package_references'] ?? array(), 'is_string' ) )
					);
				}
			}
			$references = array_values( array_unique( $references ) );
			sort( $references, SORT_STRING );

			$repository['retained_webhook'] = array(
				'evidence_available'        => $evidence_available,
				'local_secret_coverage'     => $evidence_available
					? WebhookReadiness::local_secret_coverage( $locator, '' !== $repository_id ? $repository_id : null, $profiles )
					: 'unknown',
				'branch_evidence_available' => ! empty( $branch_repositories['available'] ),
				'branch_package_references' => $references,
			);
		}
		unset( $repository );

		return $provider_repositories;
	}

	private function repository_url( RepositoryProvider $provider, string $locator ): ?string {
		$parts = explode( '/', trim( $locator, '/' ), 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return null;
		}

		return rtrim( $provider->get_metadata()->repository_url_base, '/' )
			. '/'
			. rawurlencode( $parts[0] )
			. '/'
			. rawurlencode( $parts[1] );
	}

	private function repository_webhook_settings_url( RepositoryProvider $provider, string $locator ): ?string {
		if ( ! $provider instanceof WebhookNormalizer ) {
			return null;
		}

		try {
			$raw = $provider->get_webhook_policy()->repository_webhook_settings_url( $locator );
			if ( null === $raw ) {
				return null;
			}
			$url = trim( $raw );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Display payload remains usable without WordPress runtime.
			$parts = parse_url( $url );

			if (
				'' === $url
				|| strlen( $url ) > 2048
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $url )
				|| false === filter_var( $url, FILTER_VALIDATE_URL )
				|| false === $parts
				|| 'https' !== strtolower( $parts['scheme'] ?? '' )
				|| '' === ( $parts['host'] ?? '' )
				|| array_intersect_key( $parts, array_flip( array( 'user', 'pass', 'query', 'fragment' ) ) )
			) {
				return null;
			}

			return $url;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * @return array{code: string, label: string, short_label: string, secret_label: string, secret_placeholder: string, fields: list<array<string, mixed>>}
	 */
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

	/**
	 * @return array{key: string, label: string, type: string, required: bool, placeholder: string, description: string, host_determining: bool}
	 */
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

	/**
	 * @return array<string, mixed>
	 */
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
	 * @return list<array{
	 *   id: string, provider: string, label: string, kind: string, configuration: array<string, string>,
	 *   source: string, immutable: bool, configured: bool, editable: bool, self_destruct: bool,
	 *   destroy_on: string|null, expiry: array<string, mixed>, expiry_status: array<string, mixed>,
	 *   usage: array{available: bool, total: int|null, packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: string|null}>}
	 * }>
	 */
	private function credential_profiles( string $provider, ProviderAdminMetadata $admin, bool $include_details = false ): array {

		if ( array() === $admin->credential_kinds ) {
			return array();
		}

		$raw_profiles  = $this->secrets->credential_profiles( $provider );
		$display_names = $include_details && array() !== $raw_profiles
			? $this->provider_package_display_names( $provider )
			: array();
		$profiles      = array();

		foreach ( $raw_profiles as $profile ) {
			$kind          = $admin->get_credential_kind( (string) ( $profile['kind'] ?? '' ) );
			$configuration = array();

			if ( null !== $kind ) {
				foreach ( $kind->fields as $field ) {
					$value = $profile['configuration'][ $field->key ] ?? '';
					if ( ! is_string( $value )
						|| ( 'url' === $field->type && ! ProviderProfileAdminController::is_valid_credential_url( $value ) ) ) {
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
						fn ( array $package ): array => $this->package_usage_link( $package, $display_names ),
						$usage['packages']
					),
				),
			);
		}

		return $profiles;
	}

	/**
	 * @return array<string, string>
	 */
	private function provider_package_display_names( string $provider ): array {
		$names = array();
		try {
			foreach ( $this->provider_packages( $provider ) as $entry ) {
				$package    = $entry['package'];
				$identifier = (string) $package->get_identifier();
				$name       = trim( $package->get_display_name() );
				if ( '' !== $identifier && '' !== $name ) {
					$names[ $entry['type'] . "\0" . $identifier ] = $name;
				}
			}
		} catch ( Throwable ) {
			return array();
		}

		return $names;
	}

	/**
	 * @param array{type: string, identifier: string, installed: bool} $package Managed package identity.
	 * @param array<string, string>                                    $display_names Known display names keyed by "type\0identifier".
	 * @return array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}
	 */
	private function package_usage_link( array $package, array $display_names = array() ): array {
		$page       = 'plugin' === $package['type'] ? 'ran-booster-plugins' : 'ran-booster-themes';
		$admin_base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$key        = $package['type'] . "\0" . $package['identifier'];
		$name       = trim( $display_names[ $key ] ?? '' );

		return $package + array(
			'display_name' => '' !== $name ? $name : $package['identifier'],
			'edit_url'     => $package['installed'] && $this->can_open_package( $package['type'] )
				? $admin_base . '?page=' . rawurlencode( $page ) . '&package=' . rawurlencode( $package['identifier'] )
				: null,
		);
	}

	private function can_open_package( string $type ): bool {
		return current_user_can( 'manage_options' )
			&& current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' );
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
	 * Describe packages whose local signature authority may be affected by one
	 * profile. This remains local configuration evidence; it does not claim that
	 * a matching remote webhook exists.
	 *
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

	/**
	 * Project credential and webhook-profile lists for the provider page.
	 *
	 * @param array<string, mixed> $data Provider settings and normalized list state.
	 * @return array<string, mixed>
	 */
	public function build_profile_list_projection( array $data ): array {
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
		$provider_view         = in_array( $data['provider_view'] ?? null, \RAN\Admin\AdminRoutes::PROVIDER_VIEWS, true ) ? $data['provider_view'] : 'overview';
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
			$this->needs_attention( $webhook_rows ),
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
			foreach ( $credential_projection['rows'] as $credential_row ) {
				$candidate_id = is_string( $credential_row['id'] ?? null ) ? $credential_row['id'] : '';
				if ( '' === $candidate_id || empty( $credential_row['configured'] ) ) {
					continue;
				}
				$delete_replacement_credentials[] = array(
					'id'    => $candidate_id,
					'label' => is_string( $credential_row['label'] ?? null ) && '' !== trim( $credential_row['label'] )
						? $credential_row['label']
						: $candidate_id,
				);
			}
			$has_distinct_replacement = false;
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
			'credential_form'                   => $this->credential_form( $provider, $credential_projection['rows'], $data['credential_form_request'] ?? array(), $file_mods_disabled ),
			'provider_confirm_action'           => $this->confirm_action(
				$provider_code,
				$provider_label,
				$provider_view,
				$credential_projection['rows'],
				$webhook_rows,
				$credential_return_url,
				$webhook_return_url,
				$storage_unavailable,
				$file_mods_disabled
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
			'credential_list'                   => $credential_list,
			'webhook_list'                      => $webhook_list,
			'webhook_rotation_notice'           => $credential_authority_held && in_array( $provider_view, array( 'signing-secrets', 'overview' ), true ) ? $this->rotation_notice( $webhook_rows, $data, $provider_code, $provider_label, $managed_webhooks ) : null,
			'credential_sort_urls'              => $urls['credentials']['sort'],
			'webhook_sort_urls'                 => $urls['secrets']['sort'],
			'credential_pagination'             => $urls['credentials']['pagination'],
			'webhook_pagination'                => $urls['secrets']['pagination'],
		) + $this->profile_copy( $provider_label );
	}

	/**
	 * @param array<string, mixed> $provider Provider metadata.
	 * @param list<array<string, mixed>> $rows Safe credential rows.
	 * @param array<string, mixed> $request Allowlisted form selection and native draft.
	 * @return array<string, mixed>
	 */
	private function credential_form( array $provider, array $rows, array $request, bool $file_mods_disabled = false ): array {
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
			'require_secret'      => false,
			'return_page'         => '',
			'return_repository'   => '',
			'return_connect'      => '',
			'return_relink'       => '',
			'field_errors'        => array(),
		);
		if ( $file_mods_disabled || ! CredentialAuthority::held() ) {
			return $form;
		}
		$form['open']           = ! empty( $request['open'] );
		$form['draft']          = ! empty( $request['draft'] );
		$form['require_secret'] = ! empty( $request['require_secret'] );
		if ( is_string( $request['return_page'] ?? null )
			&& in_array( $request['return_page'], array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true ) ) {
			$form['return_page'] = $request['return_page'];
		}
		if ( is_string( $request['return_repository'] ?? null )
			&& PackageConnectionEligibility::is_supported_repository( $request['return_repository'] ) ) {
			$form['return_repository'] = $request['return_repository'];
		}
		$return_target_type = 'ran-booster-themes-create' === $form['return_page'] ? 'theme' : 'plugin';
		if ( '' !== $form['return_page'] && is_string( $request['return_relink'] ?? null )
			&& PackageConnectionEligibility::is_supported_identifier( $return_target_type, $request['return_relink'] ) ) {
			$form['return_relink'] = $request['return_relink'];
		} elseif ( '' !== $form['return_page'] && is_string( $request['return_connect'] ?? null )
			&& PackageConnectionEligibility::is_supported_identifier( $return_target_type, $request['return_connect'] ) ) {
			$form['return_connect'] = $request['return_connect'];
		}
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
				$form['open']           = false;
				$form['require_secret'] = false;
				return $form;
			}
			$row                         = $matches[0];
			$copy_keys                   = $form['require_secret']
				? array( 'id', 'label', 'kind', 'configuration' )
				: array( 'id', 'label', 'kind', 'configuration', 'self_destruct' );
			$form                        = array_merge( $form, array_intersect_key( $row, array_flip( $copy_keys ) ) );
			$form['saved_kind']          = is_string( $row['kind'] ?? null ) ? $row['kind'] : '';
			$form['saved_configuration'] = is_array( $row['configuration'] ?? null ) ? $row['configuration'] : array();
			$form['open']                = true;
			if ( ! $form['require_secret'] ) {
				$form['provider_max'] = $row['provider_expires_on'];
				$form['expires_on']   = ! empty( $row['self_destruct'] ) ? ( $row['destroy_on'] ?? '' ) : ( ! empty( $row['expiry']['manual_expires_on'] ) ? $row['expiry']['manual_expires_on'] : $row['provider_expires_on'] );
			}
		} else {
			$form['require_secret'] = false;
		}
		return array_replace( $form, array_intersect_key( $request, array_flip( array( 'label', 'kind', 'configuration', 'expires_on', 'self_destruct' ) ) ) );
	}

	/**
	 * @param callable(array<string,mixed>):string $provider_url
	 * @param array<string,mixed>                  $state
	 */
	private function list_return_url( callable $provider_url, string $view, array $state, int $current_page ): string {
		return $provider_url(
			array_filter(
				array(
					'view'     => $view,
					's'        => $state['search'],
					'kind'     => 'credentials' === $view ? $state['kind'] : '',
					'scope'    => $state['scope'],
					'status'   => 'signing-secrets' === $view ? $state['status'] : '',
					'orderby'  => $state['orderby'],
					'order'    => $state['order'],
					'per_page' => $state['per_page'],
					'paged'    => $current_page > 1 ? $current_page : '',
				),
				static fn ( mixed $value ): bool => '' !== $value
			)
		);
	}

	/**
	 * Shared server-rendered no-JS confirmation projection for credential deletes, consumer swaps, and webhook-secret deletes.
	 *
	 * @param list<array<string, mixed>> $credential_rows
	 * @param list<array<string, mixed>> $webhook_rows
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
	private function confirm_action(
		string $provider_code,
		string $provider_label,
		string $provider_view,
		array $credential_rows,
		array $webhook_rows,
		string $credential_return_url,
		string $webhook_return_url,
		bool $storage_unavailable,
		bool $file_mods_disabled
	): ?array {
		$pending = '' !== $provider_code ? ProviderProfileAdminController::take_pending_confirm( $provider_code ) : null;
		if ( $storage_unavailable || $file_mods_disabled || ! CredentialAuthority::held() ) {
			return null;
		}
		$kind = $pending['kind'] ?? '';
		$id   = $pending['id'] ?? '';
		if ( '' === $kind || '' === $id ) {
			$get       = $GLOBALS['_GET'] ?? null;
			$query     = is_array( $get ) ? wp_unslash( $get ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only confirmation prompt; destructive POST requires a nonce.
			$requested = is_string( $query['ran_booster_confirm'] ?? null ) ? sanitize_key( $query['ran_booster_confirm'] ) : '';
			$target_id = is_string( $query['confirm_id'] ?? null ) ? trim( $query['confirm_id'] ) : '';
			if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $target_id ) ) {
				return null;
			}
			if ( 'delete-credential' === $requested && 'credentials' === $provider_view ) {
				$kind = 'delete-credential';
				$id   = $target_id;
			} elseif ( 'swap-credential' === $requested && 'credentials' === $provider_view ) {
				$kind = 'swap-credential';
				$id   = $target_id;
			} elseif ( 'delete-webhook-secret' === $requested && 'signing-secrets' === $provider_view ) {
				$kind = 'delete-webhook-secret';
				$id   = $target_id;
			} else {
				return null;
			}
		}

		if ( 'delete-credential' === $kind ) {
			$matches = array_values( array_filter( $credential_rows, static fn ( array $row ): bool => ( $row['id'] ?? null ) === $id && ! empty( $row['editable'] ) ) );
			if ( array() === $matches ) {
				return null;
			}
			$row          = $matches[0];
			$label        = is_string( $row['label'] ?? null ) && '' !== $row['label'] ? $row['label'] : __( 'this credential', 'ran-booster' );
			$quoted_label = sprintf(
				/* translators: %s: credential label. */
				__( '“%s”', 'ran-booster' ),
				$label
			);
			$usage               = is_array( $row['usage'] ?? null ) ? $row['usage'] : array();
			$usage_available     = ! empty( $usage['available'] );
			$usage_total         = $usage_available ? max( 0, (int) ( $usage['total'] ?? 0 ) ) : -1;
			$in_use              = $usage_available && $usage_total > 0;
			$other_credentials   = $this->other_configured_credentials( $credential_rows, $id );
			$replacement_options = array();
			if ( $in_use ) {
				$replacement_options[] = array(
					'id'    => ProviderProfileAdminController::DEFAULT_PUBLIC_REPLACEMENT,
					'label' => __( 'Default / public repository', 'ran-booster' ),
				);
				$replacement_options   = array_merge( $replacement_options, $other_credentials );
			}
			$replacement_error = null !== $pending && '' !== $provider_code
				? ( ProviderProfileAdminController::take_field_errors( $provider_code )['replacement_id'] ?? '' )
				: '';
			$descriptions      = array(
				sprintf(
					/* translators: 1: credential label. */
					__( 'You are about to delete %1$s from this site. This removes its saved secret and cannot be undone.', 'ran-booster' ),
					$quoted_label
				),
			);
			if ( ! $usage_available ) {
				$descriptions[] = __( 'Booster could not verify whether any managed package uses this credential. Deleting it is disabled until usage can be verified.', 'ran-booster' );
			} elseif ( $in_use ) {
				$descriptions[] = sprintf(
					/* translators: %d: number of managed packages using this credential. */
					_n(
						'This credential is used by %d managed package.',
						'This credential is used by %d managed packages.',
						$usage_total,
						'ran-booster'
					),
					$usage_total
				);
			} else {
				$descriptions[] = __( 'Booster has verified that no managed package currently uses this credential.', 'ran-booster' );
			}
			$holds_public_lookup = ! empty( $row['public_lookup_default'] );
			$transfer_control    = null;
			if ( $holds_public_lookup ) {
				if ( $in_use && array() !== $other_credentials ) {
					$transfer_control = array(
						'label'   => __( 'Transfer default public repository lookup to the replacement credential', 'ran-booster' ),
						'help'    => sprintf(
							/* translators: 1: provider label. */
							__( 'Applies when you choose another saved credential above. Uncheck or choose Default / public repository to return %1$s public lookup to Anonymous.', 'ran-booster' ),
							$provider_label
						),
						'checked' => true,
					);
				} else {
					$descriptions[] = sprintf(
						/* translators: 1: provider label. */
						__( 'This credential is the default for public repository lookup. Deleting it returns %1$s public lookup to Anonymous and the Git provider’s public API limits.', 'ran-booster' ),
						$provider_label
					);
				}
			}
			$packages = $in_use ? $this->confirm_packages( $usage ) : array();
			$result   = array(
				'kind'                => 'delete-credential',
				/* translators: %s: item label. */
				'heading'             => sprintf( __( 'Delete %s?', 'ran-booster' ), $label ),
				'descriptions'        => $descriptions,
				'packages'            => $packages,
				'replacement_options' => $replacement_options,
				'replacement_error'   => $replacement_error,
				'can_confirm'         => $usage_available,
				'confirm_label'       => __( 'Delete', 'ran-booster' ),
				'cancel_url'          => $credential_return_url,
				'form_action'         => $credential_return_url,
				'nonce_action'        => ProviderProfileAdminController::nonce_action( 'delete-access-profile', $provider_code, $id ),
				'hidden_fields'       => array(
					'ran_booster[action]'    => 'delete-access-profile',
					'ran_booster[provider]'  => $provider_code,
					'ran_booster[id]'        => $id,
					'ran_booster[confirmed]' => '1',
				),
			);
			if ( null !== $transfer_control ) {
				$result['transfer_public_lookup'] = $transfer_control;
			}

			return $result;
		}

		if ( 'swap-credential' === $kind ) {
			$matches = array_values( array_filter( $credential_rows, static fn ( array $row ): bool => ( $row['id'] ?? null ) === $id ) );
			if ( array() === $matches ) {
				return null;
			}
			$row          = $matches[0];
			$label        = is_string( $row['label'] ?? null ) && '' !== $row['label'] ? $row['label'] : __( 'this credential', 'ran-booster' );
			$quoted_label = sprintf(
				/* translators: %s: credential label. */
				__( '“%s”', 'ran-booster' ),
				$label
			);
			$usage               = is_array( $row['usage'] ?? null ) ? $row['usage'] : array();
			$usage_available     = ! empty( $usage['available'] );
			$usage_total         = $usage_available ? max( 0, (int) ( $usage['total'] ?? 0 ) ) : -1;
			$in_use              = $usage_available && $usage_total > 0;
			$holds_public_lookup = ! empty( $row['public_lookup_default'] );
			$other_credentials   = $this->other_configured_credentials( $credential_rows, $id );
			if ( array() === $other_credentials || ( $usage_available && ! $in_use && ! $holds_public_lookup ) ) {
				return null;
			}
			$replacement_options = $other_credentials;
			$field_errors        = null !== $pending && '' !== $provider_code
				? ProviderProfileAdminController::take_field_errors( $provider_code )
				: array();
			$replacement_error   = $field_errors['replacement_id'] ?? '';
			$transfer_error      = $field_errors['transfer_public_lookup'] ?? '';
			$descriptions        = array(
				$in_use
					? sprintf(
						/* translators: 1: credential label. */
						__( 'Swap connected packages from %1$s to another credential. %1$s stays saved so you can verify access before removing it.', 'ran-booster' ),
						$quoted_label
					)
					: sprintf(
						/* translators: 1: provider label, 2: credential label. */
						__( 'Transfer %1$s default public repository lookup from %2$s to another saved credential. %2$s stays saved until you remove it.', 'ran-booster' ),
						$provider_label,
						$quoted_label
					),
			);
			if ( ! $usage_available ) {
				$descriptions[] = __( 'Booster could not verify which managed packages use this credential. Swapping consumers is disabled until usage can be verified.', 'ran-booster' );
			} elseif ( $in_use ) {
				$descriptions[] = sprintf(
					/* translators: %d: number of managed packages using this credential. */
					_n(
						'This credential is used by %d managed package.',
						'This credential is used by %d managed packages.',
						$usage_total,
						'ran-booster'
					),
					$usage_total
				);
			}
			$hidden_fields    = array(
				'ran_booster[action]'    => 'swap-access-profile',
				'ran_booster[provider]'  => $provider_code,
				'ran_booster[id]'        => $id,
				'ran_booster[confirmed]' => '1',
			);
			$transfer_control = null;
			if ( $holds_public_lookup ) {
				if ( $in_use ) {
					$transfer_control = array(
						'label'   => __( 'Transfer default public repository lookup to the replacement credential', 'ran-booster' ),
						'help'    => sprintf(
							/* translators: 1: provider label. */
							__( 'Uncheck to keep %1$s public lookup assigned to the current credential.', 'ran-booster' ),
							$provider_label
						),
						'checked' => true,
					);
					if ( '' !== $transfer_error ) {
						$transfer_control['error'] = $transfer_error;
					}
				} else {
					$hidden_fields['ran_booster[transfer_public_lookup]'] = '1';
				}
			}
			$result = array(
				'kind'                => 'swap-credential',
				/* translators: %s: item label. */
				'heading'             => sprintf( __( 'Swap consumers for %s', 'ran-booster' ), $label ),
				'descriptions'        => $descriptions,
				'packages'            => $in_use ? $this->confirm_packages( $usage ) : array(),
				'replacement_options' => $replacement_options,
				'replacement_error'   => $replacement_error,
				'replacement_label'   => __( 'Target credential (required)', 'ran-booster' ),
				'replacement_help'    => $in_use
					? __( 'All connected packages will switch to this selection. The current credential will remain saved.', 'ran-booster' )
					: __( 'Default public repository lookup will switch to this credential. The current credential will remain saved.', 'ran-booster' ),
				'confirm_intent'      => 'primary',
				'can_confirm'         => $usage_available,
				'confirm_label'       => __( 'Swap consumers', 'ran-booster' ),
				'cancel_url'          => $credential_return_url,
				'form_action'         => $credential_return_url,
				'nonce_action'        => ProviderProfileAdminController::nonce_action( 'swap-access-profile', $provider_code, $id ),
				'hidden_fields'       => $hidden_fields,
			);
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
	 * Normalize display-safe connected package entries for server-rendered confirmation screens.
	 *
	 * @param array<string, mixed> $usage
	 * @return list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>
	 */
	private function confirm_packages( array $usage ): array {
		$packages = array();
		if ( ! is_array( $usage['packages'] ?? null ) ) {
			return $packages;
		}
		foreach ( $usage['packages'] as $package ) {
			if ( ! is_array( $package ) || ! is_string( $package['identifier'] ?? null ) ) {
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

	/**
	 * @param array<array-key, mixed> $profiles Profile entries; non-array entries are skipped.
	 * @param array<string,string> $kind_labels Short credential kind labels shown in the table.
	 * @param array<string,string> $kind_full   Full credential kind names that the table search still matches.
	 * @param array<string,string> $field_labels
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
			$usage_label          = ! empty( $usage['available'] )
				? sprintf( /* translators: %d: number of packages using the credential. */ _nx( '%d package', '%d packages', $usage_total, 'Packages using a credential', 'ran-booster' ), $usage_total )
				: /* translators: Label shown when package usage cannot be determined. */ __( 'Usage unavailable', 'ran-booster' );
			$health_label         = ! empty( $profile['configured'] )
				? (string) ( $profile['expiry_status']['badge_label'] ?? __( 'Stored · Validity checked on use', 'ran-booster' ) )
				: __( 'Not configured', 'ran-booster' );
			$status_key           = ! empty( $profile['configured'] )
				&& ! in_array( $profile['expiry_status']['badge_tone'] ?? '', array( 'error', 'warning' ), true ) ? 'ready' : 'attention';
			$kind                 = is_string( $profile['kind'] ?? null ) ? $profile['kind'] : '';
			$label                = is_string( $profile['label'] ?? null ) ? $profile['label'] : '';
			$rows[]               = $profile + array(
				'profile_index'       => $profile_index,
				'configuration_json'  => (string) wp_json_encode( $configuration ),
				'provider_expires_on' => is_string( $profile['expiry']['provider_expires_at'] ?? null ) ? substr( $profile['expiry']['provider_expires_at'], 0, 10 ) : '',
				'usage_listed'        => count( $usage['packages'] ),
				'kind_label'          => $kind_labels[ $kind ] ?? $kind,
				'configuration_label' => implode( ' · ', $summary ),
				'scope_key'           => $scope_key,
				'scope_label'         => $scope_label,
				'usage_total'         => $usage_total,
				'usage_label'         => $usage_label,
				'health_label'        => $health_label,
				'status_key'          => $status_key,
				'search_value'        => strtolower( implode( ' ', array_merge( array( $label, $kind_labels[ $kind ] ?? $kind, $kind_full[ $kind ] ?? $kind, $scope_label, $health_label ), array_values( array_filter( $configuration, 'is_string' ) ) ) ) ),
			);
		}

		return array(
			'rows'   => $rows,
			'scopes' => $scopes,
		);
	}

	/**
	 * @param array<array-key, mixed> $profiles Profile entries; non-array entries are skipped.
	 * @param array<string,string> $scope_labels
	 * @param bool $refused Saved secrets exceed the limit, so intake refuses every delivery and no secret is ready.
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
			$usage_label         = ! empty( $usage['available'] ) ? sprintf( /* translators: %d: number of packages using the credential. */ _nx( '%d package', '%d packages', $usage_total, 'Packages using a credential', 'ran-booster' ), $usage_total ) : /* translators: Label shown when package usage cannot be determined. */ __( 'Usage unavailable', 'ran-booster' );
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
				'search_value'               => strtolower( implode( ' ', array( $label, $scope, $target, $usage_label, $health ) ) ),
			);
		}

		return $rows;
	}

	/**
	 * Give each secret the Branch repositories whose pushes it may sign (#1454)
	 * and mark any configured secret covering no Branch repository as unused (#1508).
	 * A repository links to its Push-to-Deploy card only when exactly one live,
	 * openable repository row matches it; otherwise it is listed as plain text.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @param array<string,mixed> $data
	 * @return list<array<string,mixed>>
	 */
	private function with_push_repositories( array $rows, array $data, bool $managed ): array {
		$readiness_projection = $data['webhook_assistance_readiness'] ?? null;
		$readiness_reasons    = is_array( $readiness_projection ) && is_array( $readiness_projection['site']['reason_codes'] ?? null )
			? $readiness_projection['site']['reason_codes']
			: array();
		$coverage_available   = is_array( $readiness_projection )
			&& is_array( $readiness_projection['repositories'] ?? null )
			&& array() === array_intersect( $readiness_reasons, array( 'database_unavailable', 'managed_packages_unavailable' ) );
		$readiness            = $coverage_available ? $readiness_projection['repositories'] : array();
		$live                 = array();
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
	 * Splits covered Branch repositories into definite ("Uses this secret") and hedged ("May use this secret")
	 * lists, omitting repositories whose last recorded delivery was verified with another covering secret.
	 * Returns null when the current user lacks credential authority.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @param array<string,mixed> $data
	 * @return array{sections:list<array{message:string, repositories:list<array{repository:string, url:?string}>}>}|null
	 */
	private function rotation_notice( array $rows, array $data, string $provider_code, string $provider_label, bool $managed ): ?array {
		if ( ! CredentialAuthority::held() ) {
			return null;
		}
		$rotated = ( isset( $this->interaction ) ? $this->interaction->verified_rotated_webhook( $provider_code ) : null ) ?? '';
		$row     = array_values( array_filter( $rows, static fn ( array $row ): bool => '' !== $rotated && ( $row['id'] ?? null ) === $rotated ) )[0] ?? null;
		if ( null === $row ) {
			return null;
		}
		$readiness = $data['webhook_assistance_readiness'] ?? null;
		$reasons   = is_array( $readiness ) && is_array( $readiness['site']['reason_codes'] ?? null ) ? $readiness['site']['reason_codes'] : array();
		if ( ! is_array( $readiness ) || ! is_array( $readiness['repositories'] ?? null ) || array() !== array_intersect( $reasons, array( 'database_unavailable', 'managed_packages_unavailable' ) ) ) {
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
		foreach ( $readiness['repositories'] as $entry ) {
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
	 * @param array<string,mixed> $state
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

	/** @param list<array<string,mixed>> $rows */
	private function needs_attention( array $rows ): bool {
		return array() !== array_filter( $rows, static fn ( array $row ): bool => 'attention' === ( $row['status_key'] ?? null ) );
	}

	/**
	 * @param list<array<string,mixed>> $credential_rows
	 * @param int $exceeded_limit The signing-secret limit when saved secrets exceed it, so intake refuses every delivery; 0 otherwise.
	 * @return array{
	 *   credential: array{
	 *     tone: string,
	 *     status: string,
	 *     heading: string,
	 *     description: string,
	 *     affected_packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
	 *     affected_packages_omitted: int
	 *   },
	 *   webhook: array{tone: string, status: string, heading: string, description: string}
	 * }
	 */
	private function profile_summaries( bool $storage_unavailable, array $credential_rows, bool $webhook_attention, int $webhook_count, int $automatic_count, int $exceeded_limit = 0 ): array {
		$webhook_problem = $storage_unavailable || 0 < $exceeded_limit || $webhook_attention || ( 0 === $webhook_count && 0 < $automatic_count );

		return array(
			'credential' => $this->credential_expiry_summary( $storage_unavailable, $credential_rows ),
			'webhook'    => array(
				'tone'        => $webhook_problem ? 'attention' : ( 0 < $webhook_count ? 'ready' : 'pending' ),
				'status'      => $webhook_problem ? __( 'Needs attention', 'ran-booster' ) : ( 0 === $webhook_count ? __( 'No secret saved', 'ran-booster' ) : __( 'Ready locally', 'ran-booster' ) ),
				'heading'     => __( 'Webhook secrets', 'ran-booster' ),
				'description' => $storage_unavailable ? __( 'Restore encrypted credential storage before Push-to-Deploy can verify signed deliveries.', 'ran-booster' ) : ( 0 < $exceeded_limit ? sprintf( /* translators: %d: the Git provider's webhook-secret limit. */ __( 'Signed deliveries are refused while more than %d secrets are saved. Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', 'ran-booster' ), $exceeded_limit ) : ( $webhook_attention ? __( 'Review saved webhook secrets whose configuration or managed-package usage could not be confirmed.', 'ran-booster' ) : ( 0 === $webhook_count ? ( 0 < $automatic_count ? __( 'Automatic branch deployments require a webhook secret before Git provider webhooks can be used safely.', 'ran-booster' ) : __( 'Add a webhook secret before configuring a Git provider webhook.', 'ran-booster' ) ) : sprintf( /* translators: %d is the number of local secrets that can verify signed deliveries. */ _n( '%d local secret can verify signed deliveries. It does not prove a remote webhook exists.', '%d local secrets can verify signed deliveries. They do not prove a remote webhook exists.', $webhook_count, 'ran-booster' ), $webhook_count ) ) ) ),
			),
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
	 *   affected_packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
	 *   affected_packages_omitted: int
	 * }
	 */
	private function credential_expiry_summary( bool $storage_unavailable, array $credential_rows ): array {
		$empty_affected = array(
			'affected_packages'         => array(),
			'affected_packages_omitted' => 0,
		);
		if ( $storage_unavailable ) {
			return array(
				'tone'        => 'attention',
				'status'      => __( 'Needs attention', 'ran-booster' ),
				'heading'     => __( 'Repository access needs attention', 'ran-booster' ),
				'description' => __( 'Restore encrypted credential storage before reviewing or changing saved repository access.', 'ran-booster' ),
			) + $empty_affected;
		}

		$credential_count = count( $credential_rows );
		if ( 0 === $credential_count ) {
			return array(
				'tone'        => 'pending',
				'status'      => __( 'Not set up', 'ran-booster' ),
				'heading'     => __( 'No credential saved', 'ran-booster' ),
				'description' => __( 'Add a credential when repository access requires one.', 'ran-booster' ),
			) + $empty_affected;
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
				$row_packages = is_array( $usage['packages'] ?? null ) ? $usage['packages'] : array();
				$row_keys     = array();
				foreach ( $row_packages as $package ) {
					if ( ! is_array( $package ) || ! is_string( $package['type'] ?? null ) || ! is_string( $package['identifier'] ?? null ) ) {
						continue;
					}
					$key              = $package['type'] . ':' . $package['identifier'];
					$row_keys[ $key ] = true;
					$packages[ $key ] = array(
						'type'         => $package['type'],
						'identifier'   => $package['identifier'],
						'display_name' => is_string( $package['display_name'] ?? null ) && '' !== trim( $package['display_name'] )
							? trim( $package['display_name'] )
							: $package['identifier'],
						'installed'    => ! empty( $package['installed'] ),
						'edit_url'     => is_string( $package['edit_url'] ?? null ) ? $package['edit_url'] : null,
					);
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
				0 < $expired_count && 0 < $expiring_count => sprintf(
					/* translators: 1: number of expired credentials, 2: number of credentials expiring within 30 days. */
					__( '%1$d expired, %2$d expiring within 30 days', 'ran-booster' ),
					$expired_count,
					$expiring_count
				),
				0 < $expired_count => sprintf(
					/* translators: %d is the number of expired credentials. */
					_n( '%d credential expired', '%d credentials expired', $expired_count, 'ran-booster' ),
					$expired_count
				),
				default => sprintf(
					/* translators: %d is the number of credentials expiring within 30 days. */
					_n( '%d credential expiring within 30 days', '%d credentials expiring within 30 days', $expiring_count, 'ran-booster' ),
					$expiring_count
				),
			};
			$description = 0 < $affected_total
				? sprintf(
					/* translators: %d is the number of managed packages using expired or expiring credentials. */
					_n( '%d managed package affected.', '%d managed packages affected.', $affected_total, 'ran-booster' ),
					$affected_total
				)
				: ( $usage_unavailable
					? __( 'Affected packages could not be verified.', 'ran-booster' )
					: __( 'No managed packages currently use these credentials.', 'ran-booster' ) );

			return array(
				'tone'                      => 'attention',
				'status'                    => 0 < $expired_count ? __( 'Expired', 'ran-booster' ) : __( 'Expiring soon', 'ran-booster' ),
				'heading'                   => $heading,
				'description'               => $description,
				'affected_packages'         => $shown_packages,
				'affected_packages_omitted' => $omitted,
			);
		}

		if ( array() !== $unconfigured ) {
			return array(
				'tone'        => 'attention',
				'status'      => __( 'Needs attention', 'ran-booster' ),
				'heading'     => __( 'Repository access needs attention', 'ran-booster' ),
				'description' => __( 'Review saved credentials that are not configured.', 'ran-booster' ),
			) + $empty_affected;
		}

		return array(
			'tone'        => 'neutral',
			'status'      => __( 'No expiry alerts', 'ran-booster' ),
			'heading'     => sprintf( /* translators: %d is the number of saved credentials. */ _n( '%d credential saved', '%d credentials saved', $credential_count, 'ran-booster' ), $credential_count ),
			'description' => __( 'No saved credentials are expired or expiring within 30 days.', 'ran-booster' ),
		) + $empty_affected;
	}




	/**
	 * @param callable(array<string,mixed>):string $provider_url
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $credentials
	 * @param array<string,mixed> $secrets
	 * @return array<string,array<string,mixed>>
	 */
	private function list_urls( callable $provider_url, string $provider_code, array $state, array $credentials, array $secrets ): array {
		$result = array();
		foreach ( array(
			'credentials' => $credentials,
			'secrets'     => $secrets,
		) as $view => $list ) {
			$sort = array();
			foreach ( array( 'name', 'kind', 'scope', 'usage', 'health' ) as $orderby ) {
				$order            = $state['orderby'] === $orderby && 'asc' === $state['order'] ? 'desc' : 'asc';
				$sort[ $orderby ] = $provider_url(
					array_filter(
						array(
							'view'     => 'secrets' === $view ? 'signing-secrets' : $view,
							's'        => $state['search'],
							'kind'     => $state['kind'],
							'scope'    => $state['scope'],
							'status'   => $state['status'],
							'orderby'  => $orderby,
							'order'    => $order,
							'per_page' => $state['per_page'],
						),
						static fn ( mixed $value ): bool => '' !== $value
					)
				);
			}
			$page_url        = static fn ( int $page ): string => $provider_url(
				array_filter(
					array(
						'view'     => 'secrets' === $view ? 'signing-secrets' : $view,
						's'        => $state['search'],
						'kind'     => $state['kind'],
						'scope'    => $state['scope'],
						'status'   => $state['status'],
						'orderby'  => $state['orderby'],
						'order'    => $state['order'],
						'per_page' => $state['per_page'],
						'paged'    => max( 1, $page ),
					),
					static fn ( mixed $value ): bool => '' !== $value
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
					'action_url'       => is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ),
					'hidden_fields'    => array_filter(
						array(
							'page'    => 'ran-booster',
							'tab'     => $provider_code,
							'view'    => 'secrets' === $view ? 'signing-secrets' : $view,
							's'       => $state['search'],
							'kind'    => 'credentials' === $view ? $state['kind'] : '',
							'scope'   => $state['scope'],
							'status'  => 'secrets' === $view ? $state['status'] : '',
							'orderby' => $state['orderby'],
							'order'   => $state['order'],
						),
						static fn ( mixed $value ): bool => '' !== $value
					),
					'previous_url'     => $page_url( $list['current'] - 1 ),
					'next_url'         => $page_url( $list['current'] + 1 ),
				),
			);
		}

		return $result;
	}

	/** @return array<string,string> */
	private function profile_copy( string $label ): array {
		return array(
			'credential_management_description' => sprintf( /* translators: %s is the repository provider name. */ __( 'Manage saved credentials used for %s repository access.', 'ran-booster' ), $label ),
			'secret_management_description'     => sprintf( /* translators: %s is the repository provider name. */ __( 'Manage the webhook secrets that verify %s webhook deliveries.', 'ran-booster' ), $label ),
		);
	}
}
