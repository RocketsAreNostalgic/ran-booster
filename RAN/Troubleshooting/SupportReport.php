<?php
/**
 * Fixed, redacted JSON support-report exporter for Booster troubleshooting surfaces.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Troubleshooting;

use Closure;
use RAN\Activity\ActivityStore;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use Throwable;

/** One fixed export boundary; captured text has no persistence or transmission path. */
final class SupportReport {

	public const MAX_BYTES = 1048576;

	/** Closed Core-owned Activity operation codes exported verbatim; all others project as 'Unknown'. */
	private const array OPERATIONS = array( 'install', 'update', 'package.adopt', 'package.install', 'package.update', 'package.switch', 'package.switch_to_branch', 'package.unlink', 'package.delete', 'diagnostics.run', 'credential.validate', 'credential.delete', 'storage.provision', 'storage.adopt', 'storage.reset', 'storage.confirm_origin', 'blueprint.export', 'blueprint.apply', 'addon.report', 'branch.check', 'release.check', 'workflow.assessment', 'webhook.upsert', 'webhook.check', 'webhook.remove', 'webhook.ping', 'deployment.manual', 'deployment.webhook', 'deployment.batch', 'webhook.push', 'webhook.delivery' );

	/** Closed Core-owned Activity stage codes exported verbatim; all others project as 'Unknown'. */
	private const array STAGES = array(
		'deployment.queued',
		'deployment.running',
		'deployment.reference_resolved',
		'deployment.mutating',
		'deployment.needs_attention',
		'deployment.operator_reviewed',
		'adoption.unconfirmed',
		'release_install.unconfirmed',
		'release_update.unconfirmed',
		'release_switch.unconfirmed',
		'branch_switch.unconfirmed',
		'package_removal.unconfirmed',
		'blueprint.verification_unconfirmed',
	);

	/** Closed Core-owned Activity reason codes for blueprint, package adoption/release install, diagnostics, webhooks, credentials, branch checks, and release checks. */
	private const array ACTIVITY_REASONS = array(
		'blueprint.exported',
		'package_adopted',
		'package_already_managed',
		'package_already_exists',
		'package_folder_mismatch',
		'package_not_found',
		'adoption_failed',
		'package_installed',
		'release_invalid',
		'release_changed',
		'release_unavailable',
		'release_repository_conflict',
		'operation_in_progress',
		'install_rejected',
		'install_failed',
		'credential_import_failed',
		'repository_unverified',
		'release_install_unavailable',
		'release_adoption_unavailable',
		'unsupported_provider',
		'review_changed',
		'apply_rejected',
		'apply_failed',
		'diagnostics.passed',
		'diagnostics.failed',
		'diagnostics.partial',
		'diagnostics.warning',
		'diagnostics.not_configured',
		'webhook.operation_succeeded',
		'webhook.operation_skipped',
		'webhook.operation_failed',
		'webhook.remote_unconfirmed',
		'webhook.local_persistence_conflict',
		'webhook.local_persistence_unconfirmed',
		'webhook.skipped.needs_attention',
		'credential.valid',
		'credential.invalid',
		'credential.unavailable',
		'credential.rate_limited',
		'credential.invalid_response',
		'credential.validation_failed',
		'verified',
		'subdirectory_unavailable',
		'subdirectory_unverified',
		'unable_to_check',
		'ref_not_found',
		'redirect_blocked',
		'credential_rejected',
		'credential_expired',
		'credential_store_unavailable',
		'permission_denied',
		'repository_not_found_or_no_access',
		'repository_identity_changed',
		'plan_feature_unavailable',
		'rate_limited',
		'provider_unreachable',
		'update_available',
		'newer_release_observed',
		'no_candidates',
		'no_newer_candidate',
		'candidate_rejected',
		'candidate_not_eligible',
		'policy_disabled',
		'policy_forced_off',
		'discovery_not_admitted',
		'unexpected_failure',
		'runtime_busy',
		'runtime_identity_invalid',
		'filesystem_unavailable',
		'filesystem_unsupported',
		'offer_token_unavailable',
		'release_list_failed',
		'candidate_list_invalid',
		'candidate_not_newer',
		'candidate_admission_rejected',
		'candidate_invalid',
		'candidate_inspection_failed',
		'candidate_descriptor_mismatch',
		'candidate_validation_failed',
		'not_modified',
		'credential_unavailable',
		'repository_access_unavailable',
		'search_exhausted',
		'operation_failed',
		'runtime_liveness_lost',
		'runtime_unavailable',
		'package_incompatible',
		'invalid_release',
		'cleanup_failed',
		'invalid_configuration',
		'runtime_not_ready',
		'release_updated',
		'release_enabled',
		'release_switch_refused',
		'release_switch_failed',
		'branch_restored',
		'branch_switch_refused',
		'branch_switch_failed',
		'branch_switch_unavailable',
		'branch_selection_changed',
		'invalid_branch',
		'version_comparison_unavailable',
		'subdirectory_not_supported',
		'installed_but_unmanaged',
		'installation_cleanup_failed',
		'authority_changed',
		'unsupported_context',
		'upgrader_failed',
		'package_unlinked',
		'package_recovery_unlinked',
		'package_deleted',
		'stale',
		'unsafe_path',
		'working_copy',
		'shared_plugin_directory',
		'active_dependents',
		'deactivation_failed',
		'files_still_present',
		'deletion_failed',
		'management_state_uncertain',
		'operation_lock_failed',
		'package_unlink_failed',
		'package_recovery_failed',
		'theme_active',
		'theme_has_children',
		'theme_parent_in_use',
		'credential.deleted',
		'credential.delete_failed',
		'storage_configured',
		'storage_adopted',
		'storage_reset',
		'storage_reset_refused',
		'storage_reset_failed',
		'recovery_write_failed',
		'provisioner_unavailable',
		'provisioning_failed',
		'storage_recovery_failed',
		'storage_site_origin_confirmed',
		'site_origin_confirm_failed',
	);

	private const array WORKER_OUTCOMES = array( 'ready', 'unavailable', 'loopback_failed', 'cron_lock_stuck', 'cron_disabled', 'wakeup_overdue', 'wakeup_missing', 'cron_backlog' );

	private const PARTIAL = array( 'local_incomplete', 'deadline_exhausted', 'remote_calls_exhausted', 'provider_unavailable', 'provider_results_invalid', 'result_limit_exhausted' );
	/** Fixed codes emitted by Booster's native targets and the GitHub provider: 'github_updater_' plus the release updater's inactive codes, its bare failure codes, and Booster's own. */
	private const UPDATER_CODES = array(
		'native_discovery_disabled',
		'diagnostics_unavailable',
		'plan_feature_unavailable',
		'github_updater_declaration_invalid',
		'github_updater_provider_code_invalid',
		'github_updater_repository_locator_invalid',
		'github_updater_repository_identity_invalid',
		'github_updater_release_channel_invalid',
		'github_updater_update_policy_invalid',
		'github_updater_credential_resolver_invalid',
		'github_updater_maximum_artifact_bytes_invalid',
		'github_updater_installed_file_invalid',
		'github_updater_installed_file_missing',
		'github_updater_installed_file_unreadable',
		'github_updater_installed_file_not_regular',
		'github_updater_installed_file_symlink',
		'github_updater_installed_file_outside_root',
		'github_updater_installed_file_root_ambiguous',
		'github_updater_installed_file_changed',
		'github_updater_plugin_root_level_unsupported',
		'github_updater_theme_header_file_invalid',
		'github_updater_theme_nested_identity_unsupported',
		'github_updater_installed_header_missing',
		'github_updater_installed_header_ambiguous',
		'github_updater_installed_header_invalid',
		'github_updater_installed_update_uri_mismatch',
		'github_updater_installed_requirement_incompatible',
		'github_updater_unsupported_provider',
		'github_updater_target_declaration_conflict',
		'github_updater_target_composition_failed',
		'github_updater_activation_boundary_missed',
		'github_updater_runtime_environment_invalid',
		'github_updater_runtime_selection_inactive',
		'github_updater_runtime_load_failed',
		'github_updater_runtime_handoff_invalid',
		'github_updater_protocol_conflict_inactive',
		'github_updater_status_unavailable',
		'github_updater_release_incompatible',
		'acquisition_failed',
		'acquisition_identity_invalid',
		'archive_changed_before_extraction',
		'archive_encrypted',
		'archive_entry_limit',
		'archive_entry_unreadable',
		'archive_file_identity_mismatch',
		'archive_header_duplicate',
		'archive_header_missing',
		'archive_header_unreadable',
		'archive_metadata_identity_mismatch',
		'archive_path_duplicate',
		'archive_path_unsafe',
		'archive_php_requirement_incompatible',
		'archive_root_mismatch',
		'archive_size_limit',
		'archive_target_policy_invalid',
		'archive_unreadable',
		'archive_update_uri_mismatch',
		'archive_version_mismatch',
		'archive_wordpress_requirement_incompatible',
		'archive_zip_extension_unavailable',
		'binding_fence_lost',
		'descriptor_admission_rejected',
		'download_digest_mismatch',
		'download_size_mismatch',
		'installed_file_changed',
		'installed_file_missing',
		'installed_file_not_regular',
		'installed_file_outside_root',
		'installed_file_symlink',
		'installed_file_unreadable',
		'installed_header_ambiguous',
		'installed_header_invalid',
		'installed_header_missing',
		'installed_requirement_incompatible',
		'installed_update_uri_mismatch',
		'outcome_uncertain',
		'policy_blocked',
		'release_changed',
		'remote_release_changed',
		'cleanup_failed',
		'maintenance_active',
		'runtime_liveness_lost',
		'runtime_package_identity_invalid',
		'staged_package_identity_invalid',
		'target_is_working_copy',
		'unverified_install_result',
		'unverified_pre_download',
		'unverified_pre_download_result',
		'unverified_pre_install',
		'unverified_pre_unzip_result',
	);

	/** Closed Core-owned log message prefixes allowed into exported support reports. */
	private const array LOG_MESSAGES = array(
		'attempt admitted (manual)',
		'attempt queued (manual batch)',
		'attempt queued (webhook)',
		'attempt claimed from queue',
		'deployment execution started',
		'attempt finished',
		'attempt reconciled as stopped',
		'attempt operator resolution recorded',
		'queued attempt drained (needs_attention)',
		'webhook target skipped (unresolved needs_attention)',
		'webhook target skipped (repository_renamed)',
		'mutation guard blocked deployment',
		'branch archive preparation failed',
		'branch provider archive request failed',
		'branch head verification failed',
		'branch archive redirect refused',
		'branch archive download failed',
		'branch archive download rate limited',
		'branch update deferred lock release failed',
		'branch update lock retained after failed backup restore',
		'branch update deferred lock retained after failed backup restore',
		'Managed release mutation lock retained after failed backup restore.',
		'prospective release updater lock retained after failed backup restore',
		'artifact integrity check failed before use',
		'artifact integrity digest check failed before use',
		'connected package adoption failed',
		'deployment execution threw',
		'deployment attempt left running',
		'background deployment failure notification unavailable',
		'deployment worker failed',
		'deployment worker storage failure',
		'deployment worker cron spawn failed',
		'package installed action withheld',
		'package installed listener failed',
		'Package source setting unreadable; paused.',
		'package connect refused',
		'package connect failed',
		'package connect completed',
		'release adoption refused',
		'release adoption lock release failed',
		'release adoption failed',
		'release adoption completed',
		'release_adoption',
		'package removal completed',
		'package removal failed',
		'repository identity confirmation failed',
		'repository identity confirmed',
		'repository branch check failed',
		'repository branch check provider lookup failed',
		'repository branch check subdirectory inspection failed',
		'repository branch check archive cleanup failed',
		'repository branch check evidence recording failed',
		'repository branch check completed',
		'release save check completed',
		'branch change rollback skipped after uncertain deployment throw',
		'branch change rollback failed',
		'branch change rollback skipped due to concurrent edit',
		'branch change rollback restored',
		'package settings saved',
		'package connected',
		'package form validation failed',
		'package repository check skipped',
		'bulk package action rejected',
		'bulk package action failed',
		'prospective release candidate read failed',
		'prospective release repository resolution failed',
		'prospective release install failed',
		'prospective release install refused',
		'prospective release artifact cleanup failed',
		'prospective release Core artifact cleanup failed',
		'prospective release updater lock release failed',
		'prospective release connect update failed',
		'release read failed',
		'release candidate read failed',
		'release inspection failed',
		'release inspection found the other package type',
		'release acquisition failed',
		'managed release candidate listing failed',
		'managed release candidate inspection failed',
		'release preflight failed',
		'release layout mismatch',
		'release operation refused',
		'anonymous release lookup skipped during rate limit',
		'chosen release policy update',
		'Chosen release installation failed unexpectedly.',
		'scoped release refresh unanswered',
		'release check not stored',
		'Release refresh failed unexpectedly.',
		'Release track change failed unexpectedly.',
		'Release management request boundary failed unexpectedly.',
		'switch readiness check',
		'switch-to-releases check persistence failed',
		'Release switch readiness check failed unexpectedly.',
		'release switch pre-handoff refused',
		'release switch pre-handoff failed',
		'release switch withdrawn before installation',
		'native release download authority snapshot failed',
		'native release download guard failed',
		'native release automatic lock check failed',
		'native release switch lock acquisition failed',
		'native release download authorized',
		'native release mutation authority snapshot failed',
		'native release mutation handoff',
		'native release mutation refused',
		'release switch completed',
		'release switch refused',
		'release switch did not complete',
		'release switch outcome uncertain',
		'release switch',
		'Release switch installation failed unexpectedly.',
		'Release switch failed unexpectedly.',
		'native release update completed',
		'native release update refused',
		'native release update failed',
		'native release update outcome uncertain',
		'native update lock release failed',
		'native release lock release deferred for backup restore',
		'return to branch refused',
		'return to branch failed',
		'return to branch outcome uncertain',
		'return to branch completed',
		'Return-to-branch storage transition failed after deployment.',
		'Return-to-branch deployment execution failed unexpectedly.',
		'Managed release mutation lock acquisition failed.',
		'Managed release mutation failed under updater lock.',
		'Managed release mutation lock could not be released.',
		'Managed release mutation lock release failed.',
		'updater lock release failed',
		'updater lock owner release',
		'updater lock owner not recorded',
		'Prospective release Activity not recorded.',
		'Native release Activity not recorded.',
		'Package adoption Activity not recorded.',
		'Package removal Activity not recorded.',
		'local diagnostic operation failed',
		'provider diagnostic operation failed',
		'credential validation failed',
		'credential check after save failed',
		'repository lookup failed',
		'repository browse failed',
		'provider registration credential store factory failed',
		'provider registration delivery evidence factory failed',
		'provider registration provider factory failed',
		'provider registration diagnostics unavailable',
		'provider registration credential policy unavailable',
		'provider registration webhook policy unavailable',
		'provider registration metadata unavailable',
		'GitHub provider claim refused.',
		'GitHub provider registration failed.',
		'Repository provider registration failed.',
		'Repository provider claim refused.',
		'admin error notice emitted',
	);

	/** Closed Core-owned log step identifiers projected on allowlisted log lines. */
	private const array LOG_STEPS = array(
		'prepare_archive',
		'verify_current_head',
		'connect_adopt',
		'execute_running',
		'attempt_finished',
		'background_failure_notification',
		'deployment_worker',
		'plugin_file_guard',
		'filesystem_mutation_guard',
		'target_count_guard',
		'single_site_guard',
		'branch_update_lock_release',
		'artifact_identity_changed',
		'artifact_digest_changed',
		'package_installed_action',
		'connect',
		'link_working_copy',
		'lock_acquire',
		'lock_release',
		'adopt_release',
		'branch_change_restore',
		'repository_confirm',
		'branch_check',
		'provider_lookup',
		'subdirectory_check',
		'archive_cleanup',
		'record_evidence',
		'package_branch_check',
		'package_release_check',
		'package_connect',
		'package_settings',
		'package_removal',
		'package_form_validation',
		'package_repository_resolve',
		'bulk_package_action',
		'prospective_release_list',
		'prospective_release_admission',
		'prospective_release_install',
		'prospective_release_cleanup',
		'prospective_release_lock_release',
		'prospective_release_connect',
		'release_tracking_list',
		'release_tracking_inspect',
		'release_preflight',
		'release_switch_check',
		'release_switch',
		'release_switch_install',
		'release_change_channel',
		'release_refresh',
		'chosen_release_install',
		'release_management_request_boundary',
		'admit_switch',
		'withdraw_switch',
		'authorize_native_download',
		'fence_native_mutation',
		'complete_provider_native_mutation',
		'complete_native_mutation',
		'install_release',
		'native_update_lock_release',
		'managed_release_lock_acquire',
		'managed_release_mutation',
		'return_to_branch_preflight',
		'return_to_branch_lock_acquire',
		'return_to_branch',
		'return_to_branch_deploy',
		'return_to_branch_transition',
		'updater_lock_release',
		'updater_lock_owner_release',
		'updater_lock_owner',
		'activity',
		'provider_diagnostics',
		'provider_webhook_readiness',
		'support_report_local_diagnostics',
		'support_report_provider_diagnostics',
		'provider_credential_store_factory',
		'provider_delivery_evidence_factory',
		'provider_factory',
		'provider_credential_policy',
		'provider_webhook_policy',
		'provider_metadata',
		'provider_registration',
		'manual_package_operation',
		'package_storage',
		'database_compatibility',
		'debug_capture',
		'secrets_sidecar_validation',
	);

	/** Closed Core-owned operation identifiers projected on allowlisted log lines. */
	private const array LOG_OPERATIONS = array(
		'install',
		'update',
		'install-plugin',
		'install-theme',
		'update-plugin',
		'update-theme',
		'edit-plugin',
		'edit-theme',
		'unlink-plugin',
		'unlink-theme',
		'unlink-delete-plugin',
		'unlink-delete-theme',
		'manual',
		'reinstall',
		'push',
		'switch',
		'plugin',
		'theme',
		'release_switch',
		'switch_readiness_check',
		'native_release_update',
		'return_to_branch',
		'return_to_branch_preview',
		'release_channel_change',
		'release_policy_change',
		'package_operation',
		'package_connect',
		'release_adoption',
		'adopt_release',
		'list_release_candidates',
		'inspect_release',
		'acquire_release',
		'acquire_release_one_shot',
		'resolve_repository',
		'release_preflight',
		'branch_check',
		'repository_branch_check',
		'release_save_check',
		'repository_confirm',
		'package.adopt',
		'package.install',
		'package.update',
		'package.switch',
		'package.switch_to_branch',
		'package.unlink',
		'package.delete',
		'unlink',
		'delete',
		'recovery_unlink',
		'edit',
		'edit-installed',
		'credential_validation',
		'repository_lookup',
		'repository_browse',
		'background_failure_email',
	);

	/** Closed Core-owned event identifiers projected on allowlisted log lines. */
	private const array LOG_EVENTS = array(
		'release_switch',
		'return_to_branch',
		'switch_readiness_check',
		'switch_check_store_failed',
		'chosen_release_policy_manual',
		'release_refresh_unanswered',
		'release_operation_refused',
		'release_check_unrecorded',
		'release_layout_mismatch',
		'anonymous_lookup_cooldown',
		'self_update_blocked',
		'file_mods_disabled',
		'target_count_exceeded',
		'multisite_blocked',
		'archive_redirect_limit',
		'not_released',
		'release_failed',
		'released',
		'ownership_lost',
		'write_failed',
		'wordpress_uncertain',
		'destination_exists',
		'destination_check_failed',
		'unresolved_deployment',
		'maintenance_active',
		'invalid_fingerprint',
		'target_missing',
		'working_copy_changed',
		'package_connected',
		'package_settings_saved',
		'package_repository_check_skipped',
		'package_removal_completed',
		'package_removal_failed',
		'repository_identity_confirmed',
		'repository_branch_checked',
		'release_save_checked',
		'branch_change_rollback_failed',
		'branch_change_rollback_restored',
		'branch_change_rollback_skipped_conflict',
		'branch_change_rollback_skipped_uncertain',
		'admin_notice',
	);

	/** Closed Core-owned log outcomes beyond Activity reasons, updater codes, and execution/branch failure enums. */
	private const array LOG_OUTCOMES = array(
		'installed',
		'connected',
		'connected_unchanged',
		'linked',
		'uncertain',
		'adoption_unconfirmed',
		'connected_existing',
		'connected_replaced',
		'branch_installed',
		'edited',
		'install_not_kept',
		'ready',
		'checked',
		'cooldown_active',
		'current',
		'renamed',
		'different',
		'unavailable',
		'switch_authorized',
		'automatic_authorized',
		'manual_authorized',
		'admitted',
		'update_completed',
		'missing_update_uri',
		'mismatched_update_uri',
		'invalid_repository',
		'invalid_package_identity',
		'target_already_uses_ran_updater',
		'release_current',
		'release_update_available',
		'refresh_newer_while_off',
		'refresh_current_while_off',
		'refresh_rejected',
		'refresh_rate_limited',
		'refresh_check_failed',
		'refresh_skipped_disabled',
		'refresh_skipped_forced_off',
		'refresh_unchecked',
		'refresh_recent',
		'refresh_failed',
		'release_refreshed',
		'release_channel_changed',
		'release_channel_current',
		'release_switch_ineligible',
		'unresolved_attempt',
		'target_inactive',
		'switch_refused',
		'service_unavailable',
		'release_older',
		'release_selection_changed',
		'release_identity_mismatch',
		'release_version_mismatch',
		'release_header_missing',
		'release_header_invalid',
		'release_archive_unreadable',
		'invalid_release_assets',
		'preflight_unavailable',
		'upgrader_failed_restore_deferred',
		'lock_retained',
		'lock_release_failed',
		'shutdown_restore_deferred',
		'invalid_request',
		'wordpress_refused',
		'wordpress_failed',
		'wordpress_uncertain',
		'operation_mismatch',
		'operation_returned',
		'operation_failed',
		'changed',
		'unchanged',
		'source_changed',
		'ineligible',
		'blocked',
		'registration_failed',
		'connect_ineligible',
		'connect_release_older',
		'connect_not_confirmed',
		'working_copy_policy_required',
		'confirm_older_required',
		'confirm_replace_required',
		'forbidden',
		'refused',
		'failed',
		'unsupported',
		'confirmation_changed',
		'rollback_failed',
		'rollback_skipped_conflict',
		'rollback_restored',
		'rollback_skipped_uncertain',
		'no_provider',
		'bundled_failed',
		'provider_registration_failed',
		'premature_seal_refused',
		'provider_conflict',
	);

	/** Closed Core-owned deployment state transitions projected on allowlisted log lines. */
	private const array LOG_TRANSITIONS = array(
		'new->running',
		'new->queued',
		'queued->running',
		'queued->failed',
		'running->succeeded',
		'running->failed',
		'running->needs_attention',
		'needs_attention->resolved',
	);

	/** Closed public diagnostic source codes projected on allowlisted log lines; all others are omitted. */
	private const array LOG_SOURCE_CODES = array(
		'github.sso_required',
		'release_updater.rate_limited',
		'wp_http.http_api_curl',
		'wp_http.http_api_failed',
		'wp_http.http_failure',
		'wp_http.http_request_failed',
		'wp_http.http_request_not_executed',
	);
	/** @var array<string,array<int|string,string>> */
	private array $identities = array();

	public function __construct(
		private readonly InstallationFacts $facts,
		private readonly ?DiagnosticRunStore $runs = null,
		private readonly ?ActivityStore $activity = null,
		private readonly ?PluginRepository $plugins = null,
		private readonly ?ThemeRepository $themes = null,
		private readonly ?TemporaryDebugCapture $capture = null,
		private readonly ?Closure $clock = null,
		private readonly ?DeploymentAttemptRepository $deployment_attempts = null
	) {
	}

	/**
	 * @param array<string,mixed> $storage
	 * @param array{state?:string,local?:list<array{status:string,code:string,message:string,remediation:string}>,providers?:array<string,list<array{status:string,code:string,message:string,remediation:string}>>,provider_states?:array<string,string>,omitted?:int} $fresh_diagnostics
	 * @return array{text:string,filename:string}
	 */
	public function generate( array $storage, array $fresh_diagnostics = array() ): array {
		$this->identities = array();
		$started          = $this->now();
		$sections         = array();
		// Fixed private composition, not an extension/collector registry.
		foreach ( array(
			'environment'      => fn(): array => array( 'Included', self::environment_keys( $this->facts->environment() ) ),
			'installation'     => fn(): array => $this->installation(),
			'storage'          => fn(): array => $this->storage( $storage ),
			'managed_packages' => fn(): array => $this->packages(),
			'diagnostics'      => fn(): array => $this->diagnostics( $fresh_diagnostics, $this->now() - $started < 5.0 ),
			'activity'         => fn(): array => $this->activity(),
			'logging'          => fn(): array => $this->logging(),
		) as $name => $collect ) {
			$at = $this->now();
			try {
				// Fresh diagnostics were already completed before passive serialization;
				// their safe projection must not be discarded by earlier collectors.
				[$state, $data] = $at - $started >= 5.0 && ( 'diagnostics' !== $name || array() === $fresh_diagnostics ) ? array( 'Not included', array( 'reason' => 'collection_budget_exhausted' ) ) : $collect();
			} catch ( Throwable ) {
				[$state, $data] = array( 'Unavailable', array( 'reason' => 'local_evidence_unavailable' ) );
			}
			$sections[ $name ] = array(
				'state'       => $state,
				'observed_at' => gmdate( 'c', (int) $at ),
				'data'        => $data,
			);
		}
		$ended = $this->now();
		$text  = self::serialize( $sections, $started, $ended );
		return array(
			'text'     => $text,
			'filename' => 'ran-booster-support-' . gmdate( 'Ymd-His', (int) $started ) . '.json',
		);
	}

	/**
	 * Build a concise, strictly credential-free plain-text support summary from a generated JSON report.
	 *
	 * Re-validates every extracted field against closed vocabularies so untrusted input cannot smuggle
	 * raw paths, tokens, secrets, or arbitrary prose into clipboard output.
	 */
	public static function plain_text_summary( string $json ): string {
		if ( '' === trim( $json ) ) {
			return '';
		}
		try {
			$decoded = json_decode( $json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return '';
		}
		if ( ! is_array( $decoded ) || ! is_array( $decoded['sections'] ?? null ) ) {
			return '';
		}
		$sections         = $decoded['sections'];
		$section_data     = static fn ( string $key ): array => is_array( $sections[ $key ]['data'] ?? null ) ? $sections[ $key ]['data'] : array();
		$environment_data = $section_data( 'environment' );
		$activity_state   = self::choice( $sections['activity']['state'] ?? null, array( 'Included', 'Truncated', 'Unavailable', 'Not included' ) );
		$records          = is_array( $sections['activity']['data']['records'] ?? null ) ? $sections['activity']['data']['records'] : null;

		$lines = array(
			'RAN Booster Support Summary',
			'Captured: ' . self::iso_timestamp( $decoded['capture_started_at'] ?? null ),
			'Coverage: ' . self::choice( $decoded['coverage'] ?? null, array( 'Included', 'Partial', 'Unavailable' ) ),
			'Booster: ' . InstallationFacts::version( $section_data( 'installation' )['version'] ?? null ),
			'WordPress: ' . InstallationFacts::version( $environment_data['wordpress'] ?? null ),
			'PHP: ' . InstallationFacts::version( $environment_data['php'] ?? null ),
			'Database: ' . InstallationFacts::version( $environment_data['database'] ?? null ),
			'PHP INI error_log: ' . self::choice( $environment_data['php_ini_error_log'] ?? null, array( 'Configured; value withheld', 'Default' ) ),
			'Storage: ' . self::summary_storage_status( $sections['storage']['state'] ?? null, $section_data( 'storage' ) ),
			'Worker health: ' . self::summary_worker_health( $section_data( 'diagnostics' ) ),
			'Recent Activity (last 5):',
		);

		if ( ! in_array( $activity_state, array( 'Included', 'Truncated' ), true ) || null === $records ) {
			$lines[] = '- ' . $activity_state;
		} elseif ( array() === $records ) {
			$lines[] = '- None recorded';
		} else {
			foreach ( array_slice( $records, 0, 5 ) as $record ) {
				if ( ! is_array( $record ) ) {
					continue;
				}
				$lines[] = sprintf(
					'- %s | %s | %s (%s) | %s | ref:%s',
					self::summary_activity_timestamp( $record['started_at'] ?? null ),
					self::choice( $record['operation'] ?? null, self::OPERATIONS ),
					self::choice( $record['status'] ?? null, array( 'incomplete', 'queued', 'running', 'succeeded', 'failed', 'needs_attention', 'rejected', 'skipped', 'resolved' ) ),
					self::reason( $record['reason'] ?? null ),
					self::summary_subject( $record['subject'] ?? null ),
					self::hex( $record['correlation'] ?? null, 32 )
				);
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Never retain provider prose, even when it is safe for local display.
	 * @param list<array{status:string,code:string,message:string,remediation:string}> $results
	 * @return list<array{status:string,code:string,message:string,remediation:string}>
	 */
	public static function safe_diagnostic_results( array $results ): array {
		$safe            = array();
		$local           = array(
			'runtime'             => array( 'ready', 'unsupported', 'multisite_unsupported' ),
			'database'            => array( 'unsupported', 'schema_unavailable' ),
			'filesystem'          => array( 'ready', 'unavailable', 'modifications_disabled', 'direct_unavailable' ),
			'destinations'        => array( 'ready', 'unavailable' ),
			'deployment_attempts' => array( 'ready', 'unavailable', 'retention_unavailable', 'retention_configuration_invalid', 'attention_required' ),
			'deployment_worker'   => self::WORKER_OUTCOMES,
		);
		$remote          = array(
			'credential' => array( 'valid', 'invalid', 'not_configured', 'unavailable', 'rate_limited', 'budget_exhausted' ),
			'repository' => array( 'reachable', 'denied', 'not_found', 'not_configured', 'unavailable', 'rate_limited', 'budget_exhausted' ),
			'webhook'    => array( 'configuration_unavailable', 'delivery_authenticated', 'delivery_authenticated_unmatched', 'delivery_evidence_unavailable', 'delivery_not_observed', 'not_configured' ),
		);
		$known_providers = self::catalogued_provider_labels();
		foreach ( array_slice( $results, 0, 8 ) as $result ) {
			$segments                   = explode( '.', $result['code'] );
			[$owner, $family, $outcome] = array_pad( $segments, 3, '' );
			$known                      = 3 === count( $segments ) && ( ( 'local' === $owner && in_array( $outcome, $local[ $family ] ?? array(), true ) )
				|| ( array_key_exists( $owner, $known_providers ) && in_array( $outcome, $remote[ $family ] ?? array(), true ) ) );
			$status                     = self::choice( $result['status'], array( 'pass', 'warning', 'fail', 'not_configured' ) );
			$safe[]                     = array(
				'status'      => $status,
				'code'        => $known ? $result['code'] : 'provider.check',
				'message'     => $known ? str_replace( '_', ' ', $family . ': ' . $outcome ) : 'Provider result details omitted by the sharing policy.',
				'remediation' => 'pass' === $status ? 'No action indicated by this result.' : 'Review the immediate diagnostic results locally.',
			);
		}
		return $safe;
	}

	/** @return array{string,array<string,mixed>} */
	private function installation(): array {
		$core             = $this->facts->core();
		$data             = array(
			'version'       => InstallationFacts::version( $core['installed_version'] ?? null ),
			'configuration' => $this->facts->core_configuration(),
			'update'        => self::core_update_lines( $core ),
			'components'    => array(),
		);
		$known_components = self::catalogued_component_names();
		foreach ( $this->facts->components() as $component ) {
			$name = $component['Name'] ?? '';
			$row  = array( 'name' => in_array( $name, $known_components, true ) ? $name : $this->identity( 'Component', $name ) );
			foreach ( array( 'Installed', 'Active', 'Admission' ) as $key ) {
				if ( isset( $component[ $key ] ) ) {
					$row[ strtolower( $key ) ] = self::choice( $component[ $key ], array( 'Yes', 'No', 'Admitted', 'Not admitted' ) );
				}
			}
			if ( isset( $component['Version'] ) ) {
				$row['version'] = InstallationFacts::version( $component['Version'] );
			}
			if ( isset( $component['Selection'] ) ) {
				$row['selection'] = self::choice( $component['Selection'], array( 'Selected locally', 'Not applicable' ) );
			}
			if ( isset( $component['Availability'] ) ) {
				$row['availability'] = self::choice( $component['Availability'], array( 'Available locally; remote access not checked', 'Unavailable' ) );
			}
			if ( isset( $component['Supplier'] ) ) {
				$row['supplier'] = self::choice( $component['Supplier'], array( 'Included with Booster', 'Included module failed to load', 'Add-on', 'Add-on failed to load', 'More than one add-on' ) );
			}
			if ( isset( $component['Provider'] ) ) {
				$row['provider'] = $this->provider( $component['Provider'] );
			}
			if ( isset( $component['Implementation'] ) ) {
				$row['implementation'] = $this->identity( 'Implementation', $component['Implementation'] );
				$row['archive_api']    = self::choice( $component['Archive API'] ?? null, array( '1', '2' ) );
			}
			$data['components'][] = $row;
		}
		return array( $this->facts->components_truncated() ? 'Truncated' : 'Included', $data );
	}

	/**
	 * @param array<string,mixed> $core
	 * @return array<string,string>
	 */
	private static function core_update_lines( array $core ): array {
		$lines = array();
		foreach ( array( 'requested_mode', 'effective_mode', 'reason', 'updater_state' ) as $key ) {
			$lines[ $key ] = self::choice( $core[ $key ] ?? null, array( 'auto', 'enabled', 'disabled', 'invalid', 'configuration_enabled', 'configuration_disabled', 'configuration_invalid', 'preference_disabled', 'source_checkout', 'verified_release', 'release_marker_missing_or_invalid', 'active', 'inactive', 'unavailable', 'blocked' ) );
		}
		foreach ( array( 'offered_version', 'marker_version' ) as $key ) {
			$lines[ $key ] = InstallationFacts::version( $core[ $key ] ?? null );
		}
		$lines['marker_commit'] = self::hex( $core['marker_commit'] ?? null, 40 );
		$lines['updater_code']  = self::choice( $core['updater_code'] ?? null, self::UPDATER_CODES );
		$last_check             = $core['last_check'] ?? null;
		$lines['last_check']    = ( is_int( $last_check ) && $last_check > 0 && $last_check <= 253402300799 ? gmdate( 'c', $last_check ) : 'Unknown; no new check performed' );
		foreach ( array( 'last_successful_check', 'check_cooldown_until' ) as $key ) {
			$value         = $core[ $key ] ?? null;
			$lines[ $key ] = ( is_int( $value ) && $value > 0 && $value <= 253402300799 ? gmdate( 'c', $value ) : 'Unknown' );
		}
		$lines['last_check_outcome'] = self::choice( $core['last_check_outcome'] ?? null, array( 'success', 'failed', 'unknown', 'rejected', 'skipped' ) );
		$lines['last_check_code']    = self::choice( $core['last_check_code'] ?? null, array( 'native_discovery_disabled', 'refresh_rejected', 'orchestration_failed', 'check_not_observed', 'check_succeeded', 'check_rejected', 'check_failed', 'claim_lost', 'unexpected_failure', 'runtime_identity_invalid', 'policy_disabled', 'policy_forced_off', 'filesystem_unavailable', 'filesystem_unsupported', 'discovery_not_admitted', 'candidate_not_eligible', 'offer_token_unavailable', 'update_available', 'release_list_failed', 'candidate_list_invalid', 'candidate_not_newer', 'candidate_admission_rejected', 'candidate_invalid', 'candidate_rejected', 'candidate_inspection_failed', 'candidate_descriptor_mismatch', 'candidate_validation_failed', 'no_candidates', 'no_newer_candidate', 'not_modified', 'cooldown_active', 'claim_unavailable', 'target_unavailable', 'repository_identity_changed', 'plan_feature_unavailable', 'rate_limited', 'invalid_configuration', 'invalid_release', 'runtime_not_ready', 'runtime_unavailable', 'unsupported_provider', 'credential_unavailable', 'repository_access_unavailable', 'search_exhausted', 'release_unavailable', 'package_incompatible', 'release_changed', 'operation_failed', 'cleanup_failed' ) );
		return $lines;
	}

	/**
	 * @param array<string,mixed> $storage
	 * @return array{string,array<string,mixed>}
	 */
	private function storage( array $storage ): array {
		return array(
			'Included',
			array(
				'location'             => 'site-owned encrypted credential sidecar; absolute location withheld',
				'state'                => self::choice( $storage['state'] ?? null, array( 'actionable', 'configured', 'unknown', 'unavailable', 'healthy', 'not_configured' ) ),
				'configuration_source' => defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) ? 'constant' : 'none',
				'location_kind'        => $this->facts->storage_location_kind(),
				'authenticated_health' => 'Not checked',
				'capacity'             => 'Not included',
			),
		);
	}

	/** @return array{string,array<string,mixed>} */
	private function packages(): array {
		$data               = array(
			'coverage' => 'bounded_recorded_management_rows',
			'types'    => array(),
			'records'  => array(),
		);
		$remaining          = 100;
		$complete           = true;
		$truncated          = false;
		$active_stylesheet  = '';
		$installed_themes   = array();
		$parent_stylesheets = array();
		foreach ( array(
			'plugin' => $this->plugins,
			'theme'  => $this->themes,
		) as $type => $repository ) {
			$snapshot = $repository?->support_snapshot( $remaining );
			if ( null === $snapshot || ! $snapshot['available'] ) {
				$complete               = false;
				$data['types'][ $type ] = array(
					'state'    => 'Unavailable',
					'included' => null,
				);
				continue;
			}
			$truncated              = $truncated || $snapshot['truncated'];
			$data['types'][ $type ] = array(
				'state'    => $snapshot['truncated'] ? 'Truncated' : 'Included',
				'included' => count( $snapshot['records'] ),
			);
			if ( 'plugin' === $type && array() !== $snapshot['records'] ) {
				self::ensure_plugin_admin_api();
			}
			if ( 'theme' === $type && array() !== $snapshot['records'] ) {
				$active_stylesheet  = self::active_theme_stylesheet();
				$installed_themes   = self::installed_themes();
				$parent_stylesheets = self::parent_theme_stylesheets( $installed_themes );
			}
			foreach ( $snapshot['records'] as $row ) {
				--$remaining;
				$package_id = is_string( $row['package'] ?? null ) ? $row['package'] : '';
				$record     = array(
					'type'         => $type,
					'package'      => $this->identity( 'Package', $package_id ),
					'repository'   => $this->identity( 'Repository', $row['repository'] ?? '' ),
					'ref'          => $this->identity( 'Ref', $row['branch'] ?? '' ),
					'provider'     => $this->provider( $row['provider'] ?? '' ),
					'policy'       => self::choice( $row['deployment_policy'] ?? null, array( 'disabled', 'manual', 'automatic' ) ),
					'source'       => self::choice( $row['source'] ?? null, array( 'branch', 'release_asset' ) ),
					'active'       => 'plugin' === $type
						? self::is_managed_plugin_active( $package_id )
						: ( '' !== $package_id && $active_stylesheet === $package_id ),
					'subdirectory' => self::has_subdirectory( $row ),
				);
				if ( 'theme' === $type ) {
					$theme_flags               = self::theme_runtime_flags( $package_id, $installed_themes, $parent_stylesheets );
					$record['theme_kind']      = $theme_flags['theme_kind'];
					$record['theme_hierarchy'] = $theme_flags['theme_hierarchy'];
				}
				$data['records'][] = $record;
			}
		}
		return array( $truncated ? 'Truncated' : ( $complete ? 'Included' : 'Unavailable' ), $data );
	}

	/** @param array<string, mixed> $row */
	private static function has_subdirectory( array $row ): bool {
		$flag = $row['has_subdirectory'] ?? null;
		if ( null !== $flag ) {
			return true === $flag || 1 === $flag || '1' === $flag;
		}
		$raw = $row['subdirectory'] ?? null;
		if ( is_bool( $raw ) ) {
			return $raw;
		}

		return is_string( $raw ) && '' !== trim( $raw );
	}

	private static function ensure_plugin_admin_api(): void {
		if ( ! function_exists( 'is_plugin_active' ) && ! function_exists( __NAMESPACE__ . '\\is_plugin_active' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	private static function is_managed_plugin_active( string $identifier ): bool {
		if ( '' === $identifier ) {
			return false;
		}
		if ( function_exists( __NAMESPACE__ . '\\is_plugin_active' ) || function_exists( 'is_plugin_active' ) ) {
			return is_plugin_active( $identifier );
		}
		if ( function_exists( __NAMESPACE__ . '\\get_option' ) || function_exists( 'get_option' ) ) {
			$active = get_option( 'active_plugins', array() );

			return is_array( $active ) && in_array( $identifier, $active, true );
		}

		return false;
	}

	private static function active_theme_stylesheet(): string {
		if ( function_exists( __NAMESPACE__ . '\\get_stylesheet' ) || function_exists( 'get_stylesheet' ) ) {
			return (string) get_stylesheet();
		}
		if ( function_exists( __NAMESPACE__ . '\\wp_get_theme' ) || function_exists( 'wp_get_theme' ) ) {
			return (string) wp_get_theme()->get_stylesheet();
		}

		return '';
	}

	/** @return array<string, object> */
	private static function installed_themes(): array {
		if ( ! function_exists( __NAMESPACE__ . '\\wp_get_themes' ) && ! function_exists( 'wp_get_themes' ) ) {
			return array();
		}
		$themes = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			if ( is_object( $theme ) ) {
				$themes[ (string) $stylesheet ] = $theme;
			}
		}

		return $themes;
	}

	/**
	 * @param array<string, object> $installed_themes
	 * @return array<string, true>
	 */
	private static function parent_theme_stylesheets( array $installed_themes ): array {
		$parents = array();
		foreach ( $installed_themes as $stylesheet => $candidate ) {
			$template = method_exists( $candidate, 'get_template' ) ? (string) $candidate->get_template() : '';
			$own      = method_exists( $candidate, 'get_stylesheet' ) ? (string) $candidate->get_stylesheet() : $stylesheet;
			if ( '' !== $template && $template !== $own ) {
				$parents[ $template ] = true;
			}
		}

		return $parents;
	}

	/**
	 * Resolve closed theme_kind and theme_hierarchy flags without exposing theme names or parent slugs.
	 *
	 * @param array<string, object> $installed_themes
	 * @param array<string, true>   $parent_stylesheets
	 * @return array{theme_kind:'block'|'classic'|'unknown',theme_hierarchy:'standalone'|'parent'|'child'|'unknown'}
	 */
	private static function theme_runtime_flags( string $stylesheet, array $installed_themes, array $parent_stylesheets ): array {
		$unknown = array(
			'theme_kind'      => 'unknown',
			'theme_hierarchy' => 'unknown',
		);
		if ( '' === $stylesheet ) {
			return $unknown;
		}
		$theme = $installed_themes[ $stylesheet ] ?? null;
		if ( null === $theme && ( function_exists( __NAMESPACE__ . '\\wp_get_theme' ) || function_exists( 'wp_get_theme' ) ) ) {
			$candidate = wp_get_theme( $stylesheet );
			$theme     = is_object( $candidate ) ? $candidate : null;
		}
		if ( null === $theme || ! method_exists( $theme, 'exists' ) || ! $theme->exists() ) {
			return $unknown;
		}
		$theme_kind = method_exists( $theme, 'is_block_theme' )
			? ( $theme->is_block_theme() ? 'block' : 'classic' )
			: 'unknown';
		$own        = method_exists( $theme, 'get_stylesheet' ) ? (string) $theme->get_stylesheet() : $stylesheet;
		$template   = method_exists( $theme, 'get_template' ) ? (string) $theme->get_template() : '';
		$is_child   = ( method_exists( $theme, 'parent' ) && false !== $theme->parent() )
			|| ( '' !== $template && $template !== $own );

		return array(
			'theme_kind'      => $theme_kind,
			'theme_hierarchy' => $is_child ? 'child' : ( isset( $parent_stylesheets[ $own ] ) ? 'parent' : 'standalone' ),
		);
	}

	/**
	 * @param array{state?:string,local?:list<array{status:string,code:string,message:string,remediation:string}>,providers?:array<string,list<array{status:string,code:string,message:string,remediation:string}>>,provider_states?:array<string,string>,omitted?:int} $fresh
	 * @return array{string,array<string,mixed>}
	 */
	private function diagnostics( array $fresh = array(), bool $include_retained = true ): array {
		$fresh_state = self::choice( $fresh['state'] ?? null, array( 'unavailable', 'permission_skipped', 'completed', 'local_incomplete' ) );
		$data        = array(
			'fresh'             => array(
				'state'                   => $fresh_state,
				'local'                   => array(),
				'local_results_observed'  => null,
				'providers'               => array(),
				'omitted_provider_groups' => null,
			),
			'deployment_worker' => $this->deployment_worker_summary(),
			'retained'          => array(
				'state' => 'Unavailable',
				'runs'  => array(),
			),
			'coverage_reasons'  => array(),
		);
		if ( ! in_array( $fresh_state, array( 'completed', 'local_incomplete' ), true ) ) {
			$data['coverage_reasons'][] = $fresh_state;
		} else {
			$data['fresh']['omitted_provider_groups'] = is_int( $fresh['omitted'] ?? null ) && $fresh['omitted'] >= 0 ? $fresh['omitted'] : null;
			$local                                    = self::fresh_results( $fresh['local'] ?? array() );
			$data['fresh']['local']                   = self::safe_diagnostic_results( $local );
			$data['fresh']['local_results_observed']  = count( $local );
			if ( count( $local ) > 8 ) {
				$data['coverage_reasons'][] = 'local_result_limit_exhausted';
			}
			foreach ( is_array( $fresh['providers'] ?? null ) ? $fresh['providers'] : array() as $provider => $results ) {
				$safe                         = self::fresh_results( $results );
				$state                        = self::choice( $fresh['provider_states'][ $provider ] ?? 'included', array( 'included', 'provider_unavailable', 'provider_results_invalid', 'deadline_exhausted', 'remote_calls_exhausted' ) );
				$data['fresh']['providers'][] = array(
					'provider'          => $this->provider( $provider ),
					'state'             => $state,
					'results'           => self::safe_diagnostic_results( $safe ),
					'results_truncated' => count( $safe ) > 8,
					'results_observed'  => count( $safe ),
				);
				if ( 'included' !== $state ) {
					$data['coverage_reasons'][] = $state;
				}
				if ( count( $safe ) > 8 ) {
					$data['coverage_reasons'][] = 'provider_result_limit_exhausted';
				}
			}
			foreach ( $fresh['provider_states'] ?? array() as $provider_state ) {
				$provider_state = self::choice( $provider_state, array( 'included', 'provider_unavailable', 'provider_results_invalid', 'deadline_exhausted', 'remote_calls_exhausted' ) );
				if ( 'included' !== $provider_state && ! in_array( $provider_state, $data['coverage_reasons'], true ) ) {
					$data['coverage_reasons'][] = $provider_state;
				}
			}
			if ( 'local_incomplete' === $fresh_state ) {
				$data['coverage_reasons'][] = 'local_incomplete';
			}
			if ( is_int( $fresh['omitted'] ?? null ) && $fresh['omitted'] > 0 ) {
				$data['fresh']['omitted_provider_groups'] = $fresh['omitted'];
				$data['coverage_reasons'][]               = 'provider_group_limit_exhausted';
			}
		}
		if ( ! $include_retained ) {
			$data['retained']['state']  = 'Not included';
			$data['coverage_reasons'][] = 'passive_budget_exhausted';
		} else {
			$snapshot = $this->runs?->available();
			if ( null === $snapshot || ! $snapshot['available'] ) {
				$data['coverage_reasons'][] = 'retained_unavailable';
			} elseif ( array() === $snapshot['runs'] ) {
				$data['retained']['state'] = 'Not run';
			} else {
				$data['retained']['state'] = 'Included';
				foreach ( $snapshot['runs'] as $run ) {
					if ( $run['partial'] ) {
						$data['coverage_reasons'][] = self::choice( $run['partial_reason'], self::PARTIAL );
					}
					$data['retained']['runs'][] = array(
						'provider'            => $this->provider( $run['provider'] ),
						'implementation'      => $this->identity( 'Implementation', $run['implementation'] ),
						'completed_at'        => gmdate( 'c', (int) $run['completed_at'] ),
						'expires_at'          => gmdate( 'c', (int) $run['expires_at'] ),
						'credential_selected' => $run['credential_selected'],
						'repository_selected' => $run['repository_selected'],
						'partial'             => $run['partial'],
						'partial_reason'      => $run['partial'] ? self::choice( $run['partial_reason'], self::PARTIAL ) : null,
						'results'             => self::safe_diagnostic_results( $run['results'] ),
					);
				}
			}
		}
		return array( array() === $data['coverage_reasons'] ? 'Included' : 'Partial', $data );
	}

	/**
	 * Closed, credential-free deployment worker queue depth and passive WP-Cron summary.
	 *
	 * Never schedules events, mutates storage, or performs loopback HTTP requests.
	 *
	 * @return array{queue_state:'Included'|'Unavailable',queued:?int,running:?int,needs_attention:?int,disable_wp_cron:bool,cron_array_available:bool,doing_cron_stuck:bool,overdue_other_count:int,auto_update_due:bool,last_worker_wakeup_at:string}
	 */
	private function deployment_worker_summary(): array {
		$queue_state     = 'Unavailable';
		$queued          = null;
		$running         = null;
		$needs_attention = null;
		if ( null !== $this->deployment_attempts ) {
			try {
				$snapshot        = $this->deployment_attempts->operational_snapshot();
				$queue_state     = 'Included';
				$queued          = max( 0, $snapshot['queued'] );
				$running         = max( 0, $snapshot['running'] );
				$needs_attention = max( 0, $snapshot['needs_attention'] );
			} catch ( Throwable ) {
				$queue_state = 'Unavailable';
			}
		}

		$cron      = LocalTroubleshootingService::wp_cron_status();
		$wakeup_at = $cron['last_worker_wakeup_at'];

		return array(
			'queue_state'           => $queue_state,
			'queued'                => $queued,
			'running'               => $running,
			'needs_attention'       => $needs_attention,
			'disable_wp_cron'       => $cron['disable_wp_cron'],
			'cron_array_available'  => $cron['cron_array_available'],
			'doing_cron_stuck'      => $cron['doing_cron_stuck'],
			'overdue_other_count'   => $cron['overdue_other_count'],
			'auto_update_due'       => $cron['auto_update_due'],
			'last_worker_wakeup_at' => null !== $wakeup_at ? gmdate( 'c', $wakeup_at ) : 'Unknown',
		);
	}

	/**
	 * @return list<array{status:string,code:string,message:string,remediation:string}>
	 */
	private static function fresh_results( mixed $results ): array {
		if ( ! is_array( $results ) || ! array_is_list( $results ) ) {
			return array();
		}
		$safe = array();
		foreach ( $results as $result ) {
			if ( is_array( $result ) && is_string( $result['status'] ?? null ) && is_string( $result['code'] ?? null ) && is_string( $result['message'] ?? null ) && is_string( $result['remediation'] ?? null ) ) {
				$safe[] = array(
					'status'      => $result['status'],
					'code'        => $result['code'],
					'message'     => $result['message'],
					'remediation' => $result['remediation'],
				);
			}
		}
		return $safe;
	}

	/** @return array{string,array<string,mixed>} */
	private function activity(): array {
		$snapshot = $this->activity?->support_snapshot();
		if ( null === $snapshot || ! $snapshot['available'] ) {
			return array( 'Unavailable', array( 'message' => 'Activity history unavailable; unknown count.' ) );
		}
		$policy  = ActivityStore::retention_policy();
		$records = array();
		foreach ( $snapshot['records'] as $row ) {
			$entry = array(
				'id'           => self::positive( $row['id'] ?? null ),
				'started_at'   => self::timestamp( $row['started_at'] ?? null ),
				'completed_at' => self::timestamp( $row['completed_at'] ?? null ),
				'correlation'  => self::hex( $row['correlation'] ?? null, 32 ),
				'provider'     => 'site' === ( $row['subject_type'] ?? null ) && '' === ( $row['provider'] ?? null ) ? 'None' : $this->provider( $row['provider'] ?? '' ),
				'subject'      => match ( $row['subject_type'] ?? null ) {
					'plugin', 'theme' => $this->identity( 'Package', $row['subject_identity'] ?? '' ),
					'repository' => $this->identity( 'Repository', $row['subject_identity'] ?? '' ),
					'provider' => $this->provider( $row['subject_identity'] ?? '' ),
					'site' => 'Site',
					default => $this->identity( 'Subject', $row['subject_identity'] ?? '' ),
				},
				'operation'    => self::choice( $row['operation'] ?? null, self::OPERATIONS ),
				'status'       => self::choice( $row['status'] ?? null, array( 'incomplete', 'queued', 'running', 'succeeded', 'failed', 'needs_attention', 'rejected', 'skipped', 'resolved' ) ),
				'stage'        => self::choice( $row['stage'] ?? null, self::STAGES ),
				'effect'       => self::choice( $row['effect'] ?? null, array( 'none', 'established', 'invalidated' ) ),
				'reason'       => self::reason( $row['reason'] ?? null ),
			);
			$cause = self::activity_cause( $row['cause'] ?? null );
			if ( null !== $cause && in_array( $entry['status'], array( 'failed', 'incomplete', 'needs_attention' ), true ) ) {
				$entry['cause'] = $cause;
			}
			$records[] = $entry;
		}
		return array(
			$snapshot['truncated'] ? 'Truncated' : 'Included',
			array(
				'coverage'         => 'At most 100 recent retained Activity records, including recorded unresolved work; not lifetime totals or a complete deployment journal.',
				'retention_policy' => array(
					'maximum_rows' => $policy['maximum_rows'],
					'maximum_days' => $policy['maximum_days'],
				),
				'included_records' => count( $records ),
				'records'          => $records,
			),
		);
	}

	/** @return array{string,array<string,mixed>} */
	private function logging(): array {
		$snapshot = $this->capture?->snapshot();
		$state    = $snapshot['state'] ?? 'unavailable';
		if ( in_array( $state, array( 'malformed', 'unavailable' ), true ) ) {
			return array( 'Unavailable', array( 'message' => 'Existing Booster capture unavailable; no capture was started.' ) );
		}
		if ( 'inactive' === $state ) {
			return array( 'Not captured', array( 'message' => 'No available capture; never captured, deleted and expired cannot be distinguished. Explicitly start Logging, reproduce, then regenerate; prior events cannot be recovered.' ) );
		}
		$entries = is_array( $snapshot['entries'] ?? null ) ? $snapshot['entries'] : array();
		$records = array();
		$omitted = 0;
		foreach ( array_slice( $entries, 0, 400 ) as $entry ) {
			$line = is_array( $entry ) && is_string( $entry['line'] ?? null ) ? $this->safe_log_entry( $entry['line'] ) : null;
			if ( null === $line ) {
				++$omitted;
			} else {
				$records[] = array_merge( array( 'timestamp' => self::timestamp( $entry['at'] ?? null ) ), $line );
			}
		}
		return array(
			$omitted > 0 || count( $entries ) >= 400 ? 'Truncated' : 'Included',
			array(
				'coverage'                  => 'Booster events only; existing bounded capture may have dropped earlier events. Maximum 400 entries / 256 KiB; no exact lost count available.',
				'capture_state'             => self::choice( $state, array( 'active', 'retained' ) ),
				'active_until'              => self::timestamp( $snapshot['active_until'] ?? null ),
				'expires_at'                => self::timestamp( $snapshot['expires_at'] ?? null ),
				'entries_observed'          => count( $entries ),
				'omitted_by_sharing_policy' => $omitted,
				'entries'                   => $records,
			),
		);
	}

	/**
	 * Project one allowlisted Booster log line with report-local provider and package aliases.
	 *
	 * @return array<string,string>|null
	 */
	private function safe_log_entry( string $line ): ?array {
		$parsed = self::parse_log_line( $line );
		if ( null === $parsed ) {
			return null;
		}
		$data    = $parsed['data'];
		$context = $parsed['context'];
		if ( null === $context ) {
			return $data;
		}
		$provider = $context['provider'] ?? null;
		if ( is_string( $provider ) && 1 !== preg_match( ActivityStore::TOKEN_SHAPE, $provider ) ) {
			try {
				$provider_code = ProviderCode::parse( $provider )->value;
			} catch ( \InvalidArgumentException ) {
				$provider_code = null;
			}
			if ( null !== $provider_code ) {
				$data['provider'] = $this->provider( $provider_code );
			}
		}
		$package_slug = $context['package_slug'] ?? null;
		if ( is_string( $package_slug )
			&& 1 === preg_match( '/\A[a-z0-9][a-z0-9._-]{0,190}\z/', $package_slug )
			&& ! str_contains( $package_slug, '..' )
			&& 1 !== preg_match( ActivityStore::TOKEN_SHAPE, $package_slug )
			&& 1 !== preg_match( WordPressUpdaterLock::OWNER_TOKEN, $package_slug ) ) {
			$data['package'] = $this->package_slug_identity( $package_slug );
		}
		return $data;
	}

	/**
	 * Parse one allowlisted Booster log line into closed scalar fields plus decoded JSON context.
	 *
	 * @return array{data:array<string,string>,context:array<array-key,mixed>|null}|null
	 */
	private static function parse_log_line( string $line ): ?array {
		if ( strlen( $line ) > 4096 || preg_match( '//u', $line ) !== 1 ) {
			return null;
		}
		foreach ( self::LOG_MESSAGES as $message ) {
			$prefix = '[ran-booster] ' . $message;
			if ( $line === $prefix ) {
				return array(
					'data'    => array( 'message' => $message ),
					'context' => null,
				);
			}
			if ( ! str_starts_with( $line, $prefix . ' {' ) ) {
				continue;
			}
			try {
				$context = json_decode( substr( $line, strlen( $prefix ) + 1 ), true, 4, JSON_THROW_ON_ERROR );
			} catch ( \JsonException ) {
				return null;
			}
			if ( ! is_array( $context ) ) {
				return null;
			}
			$data     = array(
				'message'     => $message,
				'attempt'     => self::positive( $context['attempt_id'] ?? null ),
				'correlation' => self::hex( $context['correlation_id'] ?? null, 32 ),
				'outcome'     => self::log_outcome( $context['outcome_code'] ?? null ),
				'cause'       => self::cause_code( $context['exception_code'] ?? null ),
			);
			$optional = array(
				'operation'       => self::log_operation( $context['operation'] ?? null ),
				'event'           => self::log_event( $context['event'] ?? null ),
				'transition'      => self::closed_string( $context['transition'] ?? null, self::LOG_TRANSITIONS ),
				'reason'          => self::closed_string( $context['reason'] ?? null, array_merge( ProviderFailure::REASONS, BoosterLogger::LOG_REASONS ) ),
				'branch_reason'   => is_string( $context['branch_reason'] ?? null ) && null !== FailureReason::tryFrom( $context['branch_reason'] ) ? $context['branch_reason'] : null,
				'http_status'     => self::http_status( $context['http_status'] ?? null ),
				'provider_source' => self::closed_string( $context['provider_source'] ?? null, array( 'bundled', 'addon' ) ),
				'source_code'     => self::closed_string( $context['source_code'] ?? null, self::LOG_SOURCE_CODES ),
				'step'            => self::closed_string( $context['step'] ?? null, self::LOG_STEPS ),
			);
			foreach ( $optional as $key => $value ) {
				if ( null !== $value ) {
					$data[ $key ] = $value;
				}
			}
			return array(
				'data'    => $data,
				'context' => $context,
			);
		}
		return null;
	}

	/** @param array<string,array{state:string,observed_at:string,data:array<mixed>}> $sections */
	private static function serialize( array $sections, float $started, float $ended ): string {
		$report = array(
			'schema_version'     => 2,
			'capture_started_at' => gmdate( 'c', (int) $started ),
			'capture_ended_at'   => gmdate( 'c', (int) $ended ),
			'coverage'           => 'Included',
			'observation'        => 'Bounded observation, not an atomic snapshot; existing expiry/security housekeeping may occur.',
			'sections'           => $sections,
		);
		foreach ( $sections as $section ) {
			if ( 'Included' !== $section['state'] ) {
				$report['coverage'] = 'Partial';
			}
		}
		$encode = static fn( array $value ): string => json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The fixed local schema requires deterministic JSON errors and UTF-8 substitution.
		$json   = $encode( $report );
		foreach ( array_reverse( array_keys( $sections ) ) as $name ) {
			if ( strlen( $json ) <= self::MAX_BYTES ) {
				break;
			}
			$report['coverage'] = 'Partial';
			if ( 'diagnostics' === $name && isset( $report['sections'][ $name ]['data']['coverage_reasons'] ) ) {
				$report['sections'][ $name ]['original_coverage_reasons'] = array_slice( array_unique( $report['sections'][ $name ]['data']['coverage_reasons'] ), 0, 32 );
			}
			$report['sections'][ $name ]['original_state'] = $report['sections'][ $name ]['state'];
			$report['sections'][ $name ]['state']          = 'Truncated';
			$report['sections'][ $name ]['data']           = array( 'reason' => 'output_byte_limit_exhausted' );
			$json = $encode( $report );
		}
		return $json;
	}

	/**
	 * @param array<string,string> $rows
	 * @return array<string,string>
	 */
	private static function environment_keys( array $rows ): array {
		$values = array();
		foreach ( $rows as $key => $value ) {
			$values[ strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '_', $key ) ) ] = $value;
		}
		return $values;
	}

	private function identity( string $kind, mixed $value ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return $kind . ' unknown';
		}
		$this->identities[ $kind ]           ??= array();
		$this->identities[ $kind ][ $value ] ??= $kind . ' ' . ( count( $this->identities[ $kind ] ) + 1 );
		return $this->identities[ $kind ][ $value ];
	}

	/**
	 * Map a logged package slug to the report-local Package alias when unambiguous,
	 * or a separate PackageSlug alias when multiple known packages share that directory.
	 */
	private function package_slug_identity( string $slug ): string {
		$known   = $this->identities['Package'] ?? array();
		$matches = array();
		foreach ( $known as $identifier => $alias ) {
			if ( explode( '/', (string) $identifier, 2 )[0] === $slug ) {
				$matches[] = $alias;
			}
		}
		if ( 1 === count( $matches ) ) {
			return $matches[0];
		}
		if ( count( $matches ) > 1 ) {
			return $this->identity( 'PackageSlug', $slug );
		}
		return $this->identity( 'Package', $slug );
	}

	private function provider( mixed $code ): string {
		$labels = self::catalogued_provider_labels();

		return is_string( $code ) && isset( $labels[ $code ] )
			? $labels[ $code ]
			: $this->identity( 'Provider', $code );
	}

	/**
	 * First-party provider display labels safe to project unredacted in support reports.
	 *
	 * @return array<string, string>
	 */
	private static function catalogued_provider_labels(): array {
		$labels = array( 'gh' => 'GitHub' );
		foreach ( Booster::extension_declarations( false ) as $extension ) {
			$code = $extension['provider_code'] ?? null;
			$name = $extension['name'] ?? null;
			if ( is_string( $code ) && '' !== $code && is_string( $name ) && '' !== $name ) {
				$labels[ $code ] = $name;
			}
		}

		return $labels;
	}

	/**
	 * First-party component names safe to project unredacted in support reports.
	 *
	 * @return list<string>
	 */
	private static function catalogued_component_names(): array {
		$names = array( 'GitHub' );
		foreach ( Booster::extension_declarations( false ) as $extension ) {
			$name = $extension['name'] ?? null;
			if ( is_string( $name ) && '' !== $name && ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/** @param list<string> $allowed */
	private static function choice( mixed $value, array $allowed ): string {
		return self::closed_string( $value, $allowed ) ?? 'Unknown';
	}

	/** @param list<string> $allowed */
	private static function closed_string( mixed $value, array $allowed ): ?string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : null;
	}

	private static function positive( mixed $value ): string {
		return ( is_int( $value ) || is_string( $value ) ) && preg_match( '/\A[1-9][0-9]{0,18}\z/', (string) $value ) === 1 ? (string) $value : 'Unknown';
	}

	private static function cause_code( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,6}\z/', $value ) ? $value : 'Unknown';
	}

	private static function http_status( mixed $value ): ?string {
		return ( is_int( $value ) || is_string( $value ) ) && 1 === preg_match( '/\A[1-5][0-9]{2}\z/', (string) $value ) ? (string) $value : null;
	}

	private static function hex( mixed $value, int $length ): string {
		return is_string( $value ) && strlen( $value ) === $length && ctype_xdigit( $value ) ? $value : 'Unknown';
	}

	private static function timestamp( mixed $value ): string {
		return is_string( $value ) && preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}Z?\z/', $value ) === 1 ? $value . ( str_ends_with( $value, 'Z' ) ? '' : ' UTC' ) : 'Unknown';
	}

	private static function iso_timestamp( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})\z/', $value )
			? $value
			: 'Unknown';
	}

	private static function summary_activity_timestamp( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z| UTC)\z/', $value )
			? $value
			: 'Unknown';
	}

	/**
	 * Format the storage line for plain_text_summary(), strictly allowlisting closed state, source, and location_kind values.
	 *
	 * @param array<string, mixed> $storage_data
	 */
	private static function summary_storage_status( mixed $section_state, array $storage_data ): string {
		$state = self::choice( $section_state, array( 'Included', 'Partial', 'Unavailable', 'Truncated', 'Not included' ) );
		if ( 'Included' !== $state ) {
			return $state;
		}
		$status   = self::choice( $storage_data['state'] ?? null, array( 'actionable', 'configured', 'unknown', 'unavailable', 'healthy', 'not_configured' ) );
		$source   = self::closed_string( $storage_data['configuration_source'] ?? null, array( 'constant', 'none' ) );
		$location = self::closed_string( $storage_data['location_kind'] ?? null, SecretsStorageProvisioner::LOCATION_KINDS );
		$details  = array();
		if ( null !== $source ) {
			$details[] = 'source=' . $source;
		}
		if ( null !== $location ) {
			$details[] = 'location=' . $location;
		}

		return array() !== $details ? $status . ' (' . implode( ', ', $details ) . ')' : $status;
	}

	/** @param array<string, mixed> $diagnostics_data */
	private static function summary_worker_health( array $diagnostics_data ): string {
		$worker = is_array( $diagnostics_data['deployment_worker'] ?? null ) ? $diagnostics_data['deployment_worker'] : array();
		$queue  = 'Included' === ( $worker['queue_state'] ?? null )
			&& is_int( $worker['queued'] ?? null ) && $worker['queued'] >= 0
			&& is_int( $worker['running'] ?? null ) && $worker['running'] >= 0
			? sprintf( '; queue: %d queued, %d running', $worker['queued'], $worker['running'] )
			: '';

		$groups = array();
		if ( is_array( $diagnostics_data['fresh']['local'] ?? null ) ) {
			$groups[] = $diagnostics_data['fresh']['local'];
		}
		if ( is_array( $diagnostics_data['retained']['runs'] ?? null ) ) {
			foreach ( $diagnostics_data['retained']['runs'] as $run ) {
				if ( is_array( $run['results'] ?? null ) ) {
					$groups[] = $run['results'];
				}
			}
		}
		foreach ( $groups as $results ) {
			foreach ( $results as $result ) {
				if ( ! is_array( $result ) || ! is_string( $result['code'] ?? null ) || ! str_starts_with( $result['code'], 'local.deployment_worker.' ) ) {
					continue;
				}
				$outcome = substr( $result['code'], strlen( 'local.deployment_worker.' ) );
				if ( ! in_array( $outcome, self::WORKER_OUTCOMES, true ) ) {
					continue;
				}
				$status = self::choice( $result['status'] ?? null, array( 'pass', 'warning', 'fail', 'not_configured' ) );

				return $status . ' (' . $result['code'] . ')' . $queue;
			}
		}
		$fresh_state = self::closed_string( $diagnostics_data['fresh']['state'] ?? null, array( 'unavailable', 'permission_skipped', 'completed', 'local_incomplete' ) );

		return ( null !== $fresh_state ? 'Not observed (' . $fresh_state . ')' : 'Not observed' ) . $queue;
	}

	private static function summary_subject( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return 'Unknown';
		}
		if ( 'Site' === $value || in_array( $value, array_values( self::catalogued_provider_labels() ), true ) ) {
			return $value;
		}

		return 1 === preg_match( '/\A(?:Package|Repository|Provider|Subject) (?:[1-9][0-9]{0,5}|unknown)\z/', $value )
			? $value
			: 'Unknown';
	}

	/** Project only closed Core-owned branch causes (updater reason or replaced outcome); reject untrusted values (#854). */
	private static function activity_cause( mixed $value ): ?string {
		return is_string( $value ) && ( null !== FailureReason::tryFrom( $value ) || DeploymentOutcome::is_valid_code( $value ) ) ? $value : null;
	}

	/** Project only closed Core-owned Activity reason codes; fail closed to 'Unknown'. */
	private static function reason( mixed $value ): string {
		$codes     = array_values( array_filter( ( new \ReflectionClass( DeploymentOutcome::class ) )->getConstants(), 'is_string' ) );
		$unmatched = array_map( static fn ( string $code ): string => 'webhook.unmatched.' . $code, DeploymentCoordinator::UNMATCHED_REASONS );
		$rejected  = array_map( static fn ( string $code ): string => 'webhook.rejected.' . $code, DeploymentCoordinator::REJECTED_DELIVERY_REASONS );
		return self::choice( $value, array_merge( $codes, $unmatched, $rejected, ActivityStore::ADDON_REPORT_REASONS, self::ACTIVITY_REASONS ) );
	}

	/** Project only closed Core-owned log outcome codes; fail closed to 'Unknown'. */
	private static function log_outcome( mixed $value ): string {
		$reason = self::reason( $value );
		if ( 'Unknown' !== $reason ) {
			return $reason;
		}
		if ( ! is_string( $value ) ) {
			return 'Unknown';
		}
		if ( in_array( $value, self::LOG_OUTCOMES, true )
			|| in_array( $value, ProviderFailure::REASONS, true )
			|| in_array( $value, self::UPDATER_CODES, true )
			|| null !== FailureReason::tryFrom( $value ) ) {
			return $value;
		}
		return 'Unknown';
	}

	private static function log_operation( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( in_array( $value, self::LOG_OPERATIONS, true )
			|| 1 === preg_match( '/\Adeployment_attempt_[1-9][0-9]{0,18}\z/', $value ) ) {
			return $value;
		}
		return null;
	}

	private static function log_event( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( in_array( $value, self::LOG_EVENTS, true )
			|| in_array( $value, self::UPDATER_CODES, true )
			|| 'Unknown' !== self::log_outcome( $value ) ) {
			return $value;
		}
		return null;
	}

	private function now(): float {
		return null === $this->clock ? microtime( true ) : (float) ( $this->clock )();
	}
}
