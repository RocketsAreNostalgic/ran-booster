<?php
/**
 * Core container bindings and service wiring for RAN Booster.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\Component\AdminIcon;
use RAN\Advisories\AdvisoryService;
use RAN\Extension\ExtensionMetadata;

use RAN\AddOn\Portability\NativePortabilityFacade;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\CredentialExpiryNoticeController;
use RAN\Admin\CredentialExpiryReminder;
use RAN\Admin\NoticePreference;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Admin\BackgroundDeploymentFailureEmail;
use RAN\Admin\BackgroundDeploymentFailureMonitor;
use RAN\Admin\ManagedPluginFailureRows;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\SecretsRuntimeAvailabilityNotice;
use RAN\Admin\DatabaseCompatibilityNotice;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Internal\CoreContainer;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsRuntimeAvailability;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\PortabilityApplicationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageRemoval\WordPressPackageRemovalGateway;
use RAN\Storage\Database;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * Registers Core service bindings, request-scoped shared factories, and early bootstrap guards.
 */
final class BoosterServiceProvider {
	/**
	 * @internal Core bootstrap composition only.
	 * @param array<string, mixed> $plugin_headers
	 */
	public function register( CoreContainer $container, Booster $runtime, object $release_updater, string $self_plugin_identifier, array $plugin_headers = array() ): void {
		global $wpdb;
		$container->bind( NoticePreference::class, new NoticePreference() );
		$database        = new Database();
		$secrets_runtime = new SecretsRuntimeAvailability();
		$secret_policies = new ProviderSecretPolicyCatalog();
		$secrets         = new SecretsFile( provider_policies: $secret_policies, availability: $secrets_runtime );
		$debug_capture   = new TemporaryDebugCapture( $secrets->path() );
		BoosterLogger::configure_capture( $debug_capture );
		$admin_interaction = new CoreAdminInteractionFacade();
		$admin_interaction->register();

		add_action(
			'admin_init',
			static function () use ( $container, $runtime, $secrets, $debug_capture ): void {
				// Validate only when an administrator opens Booster. Routine front-end
				// requests and unrelated admin/AJAX traffic must remain read-only.
				if ( ! current_user_can( 'manage_options' ) || wp_doing_ajax() ) {
					return;
				}

				// Read-only routing state; sidecar verification is protected by the
				// sidecar lock and performs no WordPress/database mutation.
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing determines whether to inspect the sidecar.
				$page_input = $_GET['page'] ?? '';
				$page       = is_string( $page_input )
					? sanitize_key( wp_unslash( $page_input ) )
					: '';
				if ( ! str_starts_with( $page, 'ran-booster' ) ) {
					return;
				}

				// Capture expiry is file-only and lazy; no cron or database state is needed.
				try {
					$debug_capture->snapshot();
				// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The panel reports optional capture availability.
				} catch ( \Throwable ) {
					// The troubleshooting panel reports capture availability.
				}

				if ( $runtime->is_passive_troubleshooting_request() ) {
					return;
				}

				// Runs even when file changes are disallowed: tightening sidecar permissions is protective (#1329).
				try {
					$secrets->verify_and_secure();
				} catch ( SecretsStorageUnavailable ) {
					// The typed, pathless storage notice and Overview status own this state.
					return;
				} catch ( \Throwable $exception ) {
					$runtime_dashboard = $container->make( Dashboard::class );
					$runtime_dashboard->add_failure_message(
						new \WP_Error(
							'ran_booster_secrets_validation_error',
							__( 'Booster could not validate the credentials sidecar.', 'ran-booster' )
						),
						$exception,
						array( 'step' => 'secrets_sidecar_validation' )
					);
				}
			}
		);

		add_action(
			'load-options.php',
			static function (): void {
				// Always exclude the site key (case-insensitively to match MySQL wp_options collation) from generic wp-admin/options.php saves while leaving unrelated options and SiteKeyStore's direct SQL untouched.
				add_filter(
					'allowed_options',
					static function ( mixed $allowed_options ): mixed {
						if ( ! is_array( $allowed_options ) ) {
							return $allowed_options;
						}
						foreach ( $allowed_options as $group => $options ) {
							if ( ! is_array( $options ) ) {
								continue;
							}
							$allowed_options[ $group ] = array_values(
								array_filter(
									$options,
									static fn ( mixed $option ): bool => ! is_string( $option ) || 0 !== strcasecmp( trim( $option ), SiteKeyStore::OPTION_NAME )
								)
							);
						}

						return $allowed_options;
					},
					PHP_INT_MAX
				);
				add_filter(
					'pre_update_option',
					static fn ( mixed $value, mixed $option, mixed $old_value ): mixed => is_string( $option ) && 0 === strcasecmp( trim( $option ), SiteKeyStore::OPTION_NAME )
						? $old_value
						: $value,
					PHP_INT_MAX,
					3
				);

				// Upgrade any legacy plain-base64 site key to its serialized array form before All Settings queries wp_options.
				$upgraded = false;
				try {
					( new SiteKeyStore() )->load( true );
					$upgraded = true;
				} catch ( \Throwable ) {
					// Fail closed on All Settings GET listings without disrupting Settings API POST saves.
					$upgraded = false;
				}
				if ( $upgraded ) {
					return;
				}

				// Match wp-admin/options.php:26 action parsing when deciding whether to attach the All Settings listing fallback filter.
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only routing mirrors wp-admin/options.php before check_admin_referer() runs; compared only against the literal 'update'.
				$raw_action = $_REQUEST['action'] ?? $_POST['action'] ?? '';
				if ( is_string( $raw_action ) ) {
					$action = function_exists( 'sanitize_text_field' )
						? sanitize_text_field( $raw_action )
						: trim( $raw_action );
					if ( 'update' === $action ) {
						return;
					}
				}

				add_filter(
					'query',
					static function ( mixed $query ): mixed {
						global $wpdb;

						if ( ! is_string( $query )
							|| ! is_object( $wpdb )
							|| ! isset( $wpdb->options )
							|| ! is_string( $wpdb->options )
							|| '' === $wpdb->options
						) {
							return $query;
						}

						$listing = 'SELECT * FROM ' . $wpdb->options . ' ORDER BY option_name';
						$trimmed = trim( $query );
						if ( $listing !== $trimmed ) {
							return $query;
						}

						return 'SELECT * FROM ' . $wpdb->options
							. " WHERE option_name <> '" . SiteKeyStore::OPTION_NAME . "'"
							. ' ORDER BY option_name';
					}
				);
			}
		);

		$container->bind( Database::class, $database );
		$activity = new \RAN\Activity\ActivityStore();
		$container->bind( \RAN\Activity\ActivityStore::class, $activity );
		$container->bind( AdminInteractionFacade::class, $admin_interaction );
		$container->bind( CoreAdminInteractionFacade::class, $admin_interaction );
		$container->bind(
			WebhookReadiness::class,
			static fn ( CoreContainer $container ): WebhookReadiness => new WebhookReadiness(
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$container->make( SecretsFile::class ),
				$container->make( Database::class ),
				state: $container->make( WebhookStateStore::class )
			),
			shared: true
		);
		$expiry_observations = new CredentialExpiryObservationStore();
		$container->bind( SecretsFile::class, $secrets );
		$container->bind( SecretsRuntimeAvailability::class, $secrets_runtime );
		$container->bind(
			SecretsStorageProvisioner::class,
			new SecretsStorageProvisioner( secrets: $secrets )
		);
		$container->bind( SecretsRuntimeAvailabilityNotice::class, new SecretsRuntimeAvailabilityNotice( $secrets_runtime ) );
		$container->bind( DatabaseCompatibilityNotice::class, new DatabaseCompatibilityNotice( $database ) );
		$container->bind( TemporaryDebugCapture::class, $debug_capture );
		$container->bind( CredentialExpiryObservationStore::class, $expiry_observations );
		$container->bind( BlueprintArchive::class, new BlueprintArchive() );
		$container->bind( CredentialUsageReader::class, new CredentialUsageReader( null, null, $database ) );
		$container->bind( SignedWebhookVerifier::class, new SignedWebhookVerifier( $secrets ) );
		$webhook_state = new WebhookStateStore();
		$container->bind( WebhookStateStore::class, $webhook_state );
		$container->bind(
			DeploymentAttemptRepository::class,
			static function ( CoreContainer $container ): DeploymentAttemptRepository {
				global $wpdb;

				return new DeploymentAttemptRepository(
					$wpdb,
					Database::attempt_table_name(),
					null,
					null,
					$container->make( Database::class ),
					activity: $container->make( \RAN\Activity\ActivityStore::class )
				);
			}
		);
		$release_registrar = new ManagedReleaseUpdaterRegistrar( $release_updater );
		$container->bind( ManagedReleaseUpdaterRegistrar::class, $release_registrar );
		$self_update_executed          = false;
		$mark_self_update              = static function () use ( &$self_update_executed ): void {
			$self_update_executed = true;
		};
		$provider_registration_context = new \RAN\RepositoryProvider\ProviderRegistrationContext(
			static fn (): int => PackageArtifactLimit::resolve(),
			operation_allowed: static function () use ( &$self_update_executed ): bool {
				return ! $self_update_executed;
			}
		);
		$container->bind( \RAN\RepositoryProvider\ProviderRegistrationContext::class, $provider_registration_context );
		$providers = new ProviderRegistry(
			array(),
			$secret_policies,
			static fn ( ProviderCode $code ): ProviderCredentialStore => $secrets->credentials_for( $code ),
			static fn ( ProviderCode $code ): \RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader => new \RAN\RepositoryProvider\ProviderBoundWebhookDeliveryEvidenceReader(
				$code,
				static fn ( ProviderCode $bound_code ): ?\RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence => $container
					->make( DeploymentAttemptRepository::class )
					->latest_authenticated_delivery( $bound_code ),
				static fn ( ProviderCode $bound_code ): bool => array() !== $secrets->webhook_profiles( $bound_code )
			),
			$provider_registration_context,
			static fn ( ProviderCode $code ): \RAN\Activity\ActivityReporter => new \RAN\Activity\BoundActivityReporter(
				$activity,
				(string) $code,
				static fn ( \RAN\Activity\ActivityRequest $request ): ?array => self::capture_activity_context( $container, $code, $request )
			),
			bundled_github_factory: static fn (
				ProviderCredentialStore $credentials,
				\RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				\RAN\RepositoryProvider\ProviderRegistrationContext $registration_context
			): RepositoryProvider => GitHubProvider::create(
				$credentials,
				$delivery_evidence,
				$registration_context->operation_allowed( ... ),
				$registration_context->maximum_artifact_bytes( ... )
			)
		);
		$container->bind( ProviderRegistry::class, $providers );
		$preferences = new \RAN\Settings\GeneralPreferenceStore();
		$container->bind( \RAN\Settings\GeneralPreferenceStore::class, $preferences );
		$installed_version = is_string( $plugin_headers['version'] ?? null ) && '' !== $plugin_headers['version']
			? $plugin_headers['version']
			: null;
		$container->bind(
			AdvisoryService::class,
			static fn ( CoreContainer $container ): AdvisoryService => new AdvisoryService(
				rtrim( (string) ( $runtime->booster_path ?? dirname( __DIR__ ) ), '/\\' ) . '/ran-booster.php',
				$installed_version ?? '',
				$container->make( \RAN\Settings\GeneralPreferenceStore::class )
			),
			shared: true
		);
		$release_bridge = new \RAN\WordPress\ManagedReleaseSourceBridge(
			$release_registrar,
			static fn (): int => PackageArtifactLimit::resolve(),
			operation_allowed: $provider_registration_context->operation_allowed( ... ),
			allow_mutable_auto_updates: static fn (): bool => $preferences->allows_mutable_release_auto_updates(),
			native_mutation_begin: static fn ( string $type, string $identity ): string => $container->make( ManagedReleaseTargetRegistrar::class )->begin_provider_native_mutation( $type, $identity ),
			native_mutation_complete: static fn ( string $owner, string $type, string $identity, string $outcome ) => $container->make( ManagedReleaseTargetRegistrar::class )->complete_provider_native_mutation( $owner, $type, $identity, $outcome )
		);
		$container->bind( \RAN\WordPress\ManagedReleaseSourceBridge::class, $release_bridge );
		$container->bind( \RAN\Admin\GitHubVisibility::class, new \RAN\Admin\GitHubVisibility( $preferences, $providers, $wpdb ) );
		$container->bind(
			RepositoryWebhookManagementControls::class,
			static fn ( CoreContainer $container ): RepositoryWebhookManagementControls => new RepositoryWebhookManagementControls(
				$container->make( WebhookReadiness::class ),
				$webhook_state,
				$secrets,
				$container->make( AdminInteractionFacade::class ),
				$container->make( ProviderRegistry::class ),
				(string) $runtime->booster_path,
				(string) $runtime->booster_url,
				new ManagedPackageWebhookAuthorityResolver(
					$container->make( PluginRepository::class ),
					$container->make( ThemeRepository::class )
				),
				activity: $activity
			),
			shared: true
		);
		$expiry_reminders = new CredentialExpiryReminder(
			$container->make( ProviderRegistry::class ),
			$secrets,
			$expiry_observations
		);
		$container->bind( CredentialExpiryReminder::class, $expiry_reminders );
		$provider_tab_links = new \RAN\Admin\ProviderTabLinks(
			static fn (): \RAN\Admin\AdminTabRegistry => $container->make( \RAN\Admin\AdminTabRegistry::class )
		);
		$container->bind( \RAN\Admin\ProviderTabLinks::class, $provider_tab_links );
		$container->bind( CredentialExpiryNotice::class, new CredentialExpiryNotice( $expiry_reminders, $provider_tab_links ) );
		$container->bind( CredentialExpiryNoticeController::class, new CredentialExpiryNoticeController( $expiry_reminders ) );
		$container->bind(
			BackgroundDeploymentFailureMonitor::class,
			static fn ( CoreContainer $container ): BackgroundDeploymentFailureMonitor => new BackgroundDeploymentFailureMonitor(
				$activity,
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$container->make( ProviderRegistry::class )
			),
			shared: true
		);
		$container->bind( BackgroundDeploymentFailureEmail::class, new BackgroundDeploymentFailureEmail( $preferences ) );
		$container->bind(
			ManagedPluginFailureRows::class,
			static fn ( CoreContainer $container ): ManagedPluginFailureRows => new ManagedPluginFailureRows(
				$container->make( PluginRepository::class ),
				$container->make( BackgroundDeploymentFailureMonitor::class ),
				$provider_tab_links,
				$container->make( ThemeRepository::class )
			),
			shared: true
		);
		$container->bind( WordPressCorePackageExecutor::class, new WordPressCorePackageExecutor() );
		$container->bind( WordPressUpdaterLock::class, new WordPressUpdaterLock() );
		$container->bind(
			DeploymentCoordinator::class,
			static function ( CoreContainer $container ): DeploymentCoordinator {
				return new DeploymentCoordinator(
					$container->make( DeploymentAttemptRepository::class ),
					$container->make( PluginRepository::class ),
					$container->make( ThemeRepository::class ),
					$container->make( ProviderRegistry::class ),
					$container->make( WordPressWorkerWakeup::class ),
					ABSPATH . '.maintenance',
					$container->make( WordPressUpdaterLock::class ),
					$container->make( BackgroundDeploymentFailureEmail::class ),
					branch_check_evidence: $container->make( RepositoryBranchCheckEvidenceStore::class )
				);
			},
			shared: true
		);
		$container->bind(
			PackageRemovalGateway::class,
			new WordPressPackageRemovalGateway()
		);
		$container->bind(
			SwitchToReleasesCheckStore::class,
			static fn ( CoreContainer $container ): SwitchToReleasesCheckStore => new SwitchToReleasesCheckStore(
				$container->make( RepositoryBranchCheckEvidenceStore::class )
			),
			shared: true
		);
		$container->bind(
			PackageRemovalService::class,
			static fn ( CoreContainer $container ): PackageRemovalService => new PackageRemovalService(
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$container->make( PackageRemovalGateway::class ),
				$container->make( DeploymentAttemptRepository::class ),
				$container->make( WordPressUpdaterLock::class ),
				$container->make( RepositoryBranchCheckEvidenceStore::class ),
				$container->make( SwitchToReleasesCheckStore::class )
			),
			shared: true
		);
		$container->bind(
			PackageOperationService::class,
			static fn ( CoreContainer $container ): PackageOperationService => new PackageOperationService(
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$container->make( DeploymentCoordinator::class ),
				$container->make( PackageRemovalService::class ),
				$container->make( WordPressUpdaterLock::class )
			),
			shared: true
		);
		$container->bind(
			\RAN\Admin\DeploymentAdminPresenter::class,
			static fn ( CoreContainer $container ): \RAN\Admin\DeploymentAdminPresenter => new \RAN\Admin\DeploymentAdminPresenter(
				$container->make( BackgroundDeploymentFailureMonitor::class ),
				$container->make( DeploymentAttemptRepository::class ),
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$container->make( \RAN\Activity\ActivityStore::class ),
				$container->make( \RAN\Admin\ProviderTabLinks::class )
			),
			shared: true
		);
		$container->bind(
			\RAN\Admin\PackageAdminController::class,
			static fn ( CoreContainer $container ): \RAN\Admin\PackageAdminController => new \RAN\Admin\PackageAdminController(
				$container->make( PackageOperationService::class ),
				$container->make( PackageRepositoryRequestResolver::class ),
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$container->make( ProviderRegistry::class ),
				$container->make( \RAN\Admin\DeploymentAdminPresenter::class ),
				$container->make( \RAN\Admin\BulkPackageActionService::class ),
				$container->make( PackageRemovalService::class ),
				$container->make( PublicRepositoryLookupProfileStore::class ),
				$container->make( \RAN\Admin\RepositoryPickerController::class ),
				$container->make( \RAN\Admin\ProviderTabLinks::class )
			),
			shared: true
		);
		$container->bind(
			\RAN\Admin\DeploymentAdminController::class,
			static fn ( CoreContainer $container ): \RAN\Admin\DeploymentAdminController => new \RAN\Admin\DeploymentAdminController(
				$container->make( Dashboard::class ),
				$container->make( DeploymentCoordinator::class ),
				$container->make( DeploymentAttemptRepository::class ),
				$container->make( BackgroundDeploymentFailureMonitor::class ),
				$container->make( NoticePreference::class ),
				$container->make( WordPressUpdaterLock::class )
			),
			shared: true
		);
		$container->bind( \RAN\Troubleshooting\DiagnosticRunStore::class, new \RAN\Troubleshooting\DiagnosticRunStore() );
		$container->bind(
			\RAN\Troubleshooting\InstallationFacts::class,
			static fn ( CoreContainer $container ): \RAN\Troubleshooting\InstallationFacts => new \RAN\Troubleshooting\InstallationFacts(
				$container->make( ProviderRegistry::class ),
				$container->make( \RAN\Troubleshooting\CoreSelfUpdateStatus::class ),
				$container->make( AdminAddOnRegistry::class ),
				$installed_version
			),
			shared: true
		);
		$container->bind(
			TroubleshootingService::class,
			static function ( CoreContainer $container ): TroubleshootingService {
				return new TroubleshootingService(
					$container->make( LocalTroubleshootingService::class ),
					$container->make( ProviderRegistry::class ),
					null,
					$container->make( SecretsFile::class ),
					$container->make( \RAN\Troubleshooting\CoreSelfUpdateStatus::class ),
					activity: $container->make( \RAN\Activity\ActivityStore::class ),
					retained_runs: $container->make( \RAN\Troubleshooting\DiagnosticRunStore::class ),
					support_report: new \RAN\Troubleshooting\SupportReport(
						$container->make( \RAN\Troubleshooting\InstallationFacts::class ),
						$container->make( \RAN\Troubleshooting\DiagnosticRunStore::class ),
						$container->make( \RAN\Activity\ActivityStore::class ),
						$container->make( PluginRepository::class ),
						$container->make( ThemeRepository::class ),
						$container->make( TemporaryDebugCapture::class ),
						deployment_attempts: $container->make( DeploymentAttemptRepository::class )
					),
					installation_facts: $container->make( \RAN\Troubleshooting\InstallationFacts::class )
				);
			},
			shared: true
		);
		$container->bind(
			PortabilityFacade::class,
			static fn ( CoreContainer $container ): PortabilityFacade => new NativePortabilityFacade(
				$container->make( PortabilityApplicationService::class ),
				activity: $container->make( \RAN\Activity\ActivityStore::class ),
				plugins: $container->make( PluginRepository::class ),
				themes: $container->make( ThemeRepository::class ),
				providers: $container->make( ProviderRegistry::class ),
				secrets: $container->make( SecretsFile::class ),
				mode_icon_renderer: static fn ( ?ExtensionMetadata $extension = null ): string => AdminIcon::extension_markup( $extension, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22, true )
			),
			shared: true
		);
		$release_store = new ManagedReleaseStore( null, $database );
		$container->bind( ManagedReleaseStore::class, $release_store );
		$container->bind(
			ManagedReleaseTargetRegistrar::class,
			static fn ( CoreContainer $container ): ManagedReleaseTargetRegistrar => new ManagedReleaseTargetRegistrar(
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$release_store,
				$container->make( WordPressUpdaterLock::class ),
				$container->make( ProviderRegistry::class ),
				source_guard: new \RAN\Storage\RepositorySourceGuard( null, $database ),
				self_plugin_identifier: $self_plugin_identifier,
				activity: $activity,
				attempts: $container->make( DeploymentAttemptRepository::class ),
				on_self_update: $mark_self_update,
				release_bridge: $release_bridge
			),
			shared: true
		);
		$container->bind(
			NativeReleaseTrackingFacade::class,
			static fn ( CoreContainer $container ): NativeReleaseTrackingFacade => new NativeReleaseTrackingFacade(
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$release_store,
				$container->make( ManagedReleaseTargetRegistrar::class ),
				$container->make( WordPressUpdaterLock::class ),
				$container->make( ProviderRegistry::class ),
				public_lookup_profile: static fn ( string $provider ): ?string => $container->make( PublicRepositoryLookupProfileStore::class )->get( $provider ),
				source_guard: new \RAN\Storage\RepositorySourceGuard( null, $database ),
				switch_check_store: $container->make( SwitchToReleasesCheckStore::class ),
				release_bridge: $release_bridge
			),
			shared: true
		);
		$container->bind(
			ProspectiveReleaseCandidateReader::class,
			static fn ( CoreContainer $container ): ProspectiveReleaseCandidateReader => new ProspectiveReleaseCandidateReader(
				$container->make( PackageRepositoryRequestResolver::class ),
				$container->make( ProviderRegistry::class ),
				$release_bridge
			),
			shared: true
		);
		$container->bind(
			NativeProspectiveReleaseFacade::class,
			static fn ( CoreContainer $container ): NativeProspectiveReleaseFacade => new NativeProspectiveReleaseFacade(
				$container->make( PackageRepositoryRequestResolver::class ),
				$container->make( WordPressCorePackageExecutor::class ),
				$container->make( PluginRepository::class ),
				$container->make( ThemeRepository::class ),
				$container->make( WordPressUpdaterLock::class ),
				$container->make( ProviderRegistry::class ),
				source_guard: new \RAN\Storage\RepositorySourceGuard( null, $database ),
				unresolved_attempt: static fn ( string $type, string $identifier ): bool => $container->make( DeploymentAttemptRepository::class )->has_unresolved_target_attempt( $type, $identifier, true ),
				candidate_reader: $container->make( ProspectiveReleaseCandidateReader::class ),
				release_bridge: $release_bridge
			),
			shared: true
		);
		$container->bind(
			ReleaseManagementControls::class,
			static fn ( CoreContainer $container ): ReleaseManagementControls => new ReleaseManagementControls(
				$container->make( NativeReleaseTrackingFacade::class ),
				$container->make( NativeProspectiveReleaseFacade::class ),
				$container->make( ProspectiveReleaseCandidateReader::class )->read( ... ),
				links: $container->make( \RAN\Admin\ProviderTabLinks::class ),
				last_check: $container->make( ManagedReleaseTargetRegistrar::class )->last_check( ... ),
				last_update_outcome: static function ( string $type, string $identifier ) use ( $container, $activity ): ?array {
					$package = self::find_managed_package( $container, $type, $identifier );
					$token   = null !== $package && PackageSource::RELEASE_ASSET === $package->get_source() ? AdoptionIdentity::of( $package ) : null;
					return null === $token ? null : $activity->latest_release_update_outcome( $type, $identifier, $token );
				},
				package_credential_context: static function ( string $type, string $identifier ) use ( $container ): ?array {
					$package = self::find_managed_package( $container, $type, $identifier );
					if ( null === $package ) {
						return null;
					}
					$provider = (string) ( $package->get_provider_code() ?? '' );
					$assigned = trim( $package->get_credential_id() );
					if ( $package->is_private() || '' === $provider ) {
						$credential_id = '' !== $assigned ? $assigned : null;
					} else {
						$default_lookup = trim( (string) ( $container->make( PublicRepositoryLookupProfileStore::class )->get( $provider ) ?? '' ) );
						// Switch-to-Branch preview can try both a public repo's assigned credential and
						// a distinct provider default lookup profile, so fall back to the general tab when uncertain.
						$credential_id = match ( true ) {
							'' === $assigned && '' === $default_lookup => null,
							'' === $assigned                           => $default_lookup,
							'' === $default_lookup                     => $assigned,
							$assigned === $default_lookup              => $assigned,
							default                                    => null,
						};
					}

					return array(
						'provider'      => $provider,
						'credential_id' => $credential_id,
					);
				}
			),
			shared: true
		);
	}
	/** @return array{subject_type:string,subject_identity:string,adoption_token:?string,context:string,purpose:?string,provenance:string,actor?:int}|null */
	private static function capture_activity_context( CoreContainer $container, ProviderCode $code, \RAN\Activity\ActivityRequest $request ): ?array {
		if ( null !== $request->repository && null === $request->repository->provider_repository_id ) {
			return null;
		}
		if ( null === $request->target_type ) {
			return array(
				'subject_type'     => null === $request->repository ? 'provider' : 'repository',
				'subject_identity' => $request->repository->provider_repository_id ?? (string) $code,
				'adoption_token'   => null,
				'context'          => '',
				'purpose'          => null,
				'provenance'       => 'provider',
			);
		}
		$package = self::find_managed_package( $container, $request->target_type, $request->target_identity );
		if ( null === $package || null === AdoptionIdentity::of( $package ) || (string) $package->get_provider_code() !== (string) $code || $package->get_provider_repository_id() !== $request->repository?->provider_repository_id ) {
			return null;
		}
		return $container->make( RepositoryBranchCheckEvidenceStore::class )->activity_context( $request->target_type, $package, 'branch.check' );
	}

	private static function find_managed_package( CoreContainer $container, string $type, ?string $identifier ): ?Package {
		if ( null === $identifier ) {
			return null;
		}
		try {
			return match ( $type ) {
				'plugin' => $container->make( PluginRepository::class )->booster_plugin_from_file( $identifier ),
				'theme'  => $container->make( ThemeRepository::class )->booster_theme_from_stylesheet( $identifier ),
				default  => null,
			};
		} catch ( \RAN\Storage\PluginNotFound | \RAN\Storage\ThemeNotFound ) {
			return null;
		}
	}
}
