<?php
/**
 * Whole-codebase reflection and trace redaction proof for #[\SensitiveParameter] coverage across RAN/.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Security;

use PHPUnit\Framework\TestCase;
use RAN\Admin\{CredentialProfileService, PortabilityController};
use RAN\Deployment\{AdmittedBranchHostAdapter, BranchArchiveTransfer};
use RAN\Portability\{BlueprintArchive, BlueprintRepositoryVerifier, PortabilityApplicationService};
use RAN\RepositoryProvider\{AuthenticatedPreparedArchive, ProviderCode, ProviderCredentialPolicy, ProviderSecretPolicyCatalog, ProviderWebhookPolicy, WebhookRequest};
use RAN\Secrets\{SecretsDocumentCodec, WpConfigSecretsPathWriter};
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use SensitiveParameter;
use SensitiveParameterValue;
use SplFileInfo;
use Throwable;

/**
 * Every secret-carrying parameter across RAN/ must carry #[\SensitiveParameter] unless explicitly
 * reviewed as non-secret metadata, so stack traces cannot leak secret values.
 */
final class CredentialParameterTraceTest extends TestCase {

	private const CARRIERS = '/^(?:secret|material|credential|password|token|key|header|headers|plaintext|authorization|arguments|confirmation|constants)$|(?:_secret|_material|_credential|_password|_token|_key|_header|_headers|_plaintext|_authorization|_arguments|_confirmation|_constants)$/i';

	private const NON_SECRET_PARAM_NAMES = array(
		'active_credential',
		'active_secret',
		'active_webhook_secret',
		'adopted_token',
		'adoption_token',
		'configured_credential',
		'credential_example',
		'credential_id',
		'credential_label',
		'credential_permission_hint',
		'credential_profile_id',
		'credential_summary',
		'created_secret_id',
		'default_headers',
		'emit_header',
		'expected_adoption_token',
		'expected_token',
		'failure_key',
		'feedback_key',
		'from_credential_id',
		'list_arguments',
		'lock_token',
		'material_tag',
		'meta_key',
		'nonce_key',
		'plugin_headers',
		'replacement_credential',
		'requested_key',
		'retained_headers',
		'saved_credential_id',
		'secret_id',
		'secret_label',
		'secret_placeholder',
		'selected_credential_id',
		'selected_key',
		'shared_secret_label',
		'signature_header',
		'tab_key',
		'target_credential_id',
		'target_key',
		'to_credential_id',
		'token_key',
		'verified_secret_id',
	);

	/**
	 * Reviewed per-class allowlist for verified non-secret metadata parameters whose generic names overlap CARRIERS.
	 *
	 * @var array<string, list<string>>
	 */
	private const NON_SECRET_ALLOWLIST = array(
		'RAN\AbstractPackage'                              => array( 'set_adoption_token($token)' ),
		'RAN\Activity\ActivityStore'                       => array( 'prepare($arguments)' ),
		'RAN\Admin\AdminAddOnRegistry'                     => array( 'get($key)' ),
		'RAN\Admin\AdminAddOnTab'                          => array( '__construct($key)' ),
		'RAN\Admin\AdminTab'                               => array( '__construct($key)', 'page($key)' ),
		'RAN\Admin\Component\RepositoryDetailRenderer'     => array( 'is_package_or_management_action($key)', 'is_release_automation_key($key)' ),
		'RAN\Admin\Component\RepositoryTableRenderer'      => array( 'anchor($key)', 'items($key)', 'strings($key)' ),
		'RAN\Admin\DeploymentAdminPresenter'               => array( 'activity_filter_value($key)', 'query_has_key($key)', 'query_value($key)' ),
		'RAN\Admin\Feedback\FeedbackFlash'                 => array( 'item($key)', 'render_item($key)' ),
		'RAN\Admin\Interaction\AdminHttpTransport'         => array( 'send_htmx_ajax_html($headers)' ),
		'RAN\Admin\Interaction\CoreAdminInteractionFacade' => array( 'query_value($key)' ),
		'RAN\Admin\Interaction\SignedAdminInteractionFlow' => array( 'query_string($key)' ),
		'RAN\Admin\NoticePreference'                       => array( 'is_suppressed($key)', 'lock_option_name($key)', 'save($key)', 'save_events($key)', 'save_events_with_cas_lease($key)', 'save_events_with_usermeta_cas($key)', 'suppressed_events($key)' ),
		'RAN\Admin\PackageAdminController'                 => array( 'enabled($key)', 'recovery_action($token)', 'release_check_action($token)', 'unregistered_recovery_action($token)' ),
		'RAN\Admin\PackageEditCheckCoordinator'            => array( 'check_cache_key($token)' ),
		'RAN\Admin\PackageStatusProjection'                => array( 'release_readiness_row($key)' ),
		'RAN\Admin\PortabilityController'                  => array( 'credential_decision_entries($key)', 'password_from_request($key)', 'post_array($key)', 'requested_index($key)' ),
		'RAN\Admin\ProviderProfileAdminController'         => array( 'request_string($key)', 'validated_profile_id($key)' ),
		'RAN\Admin\ProviderRepositoryRowsNormalizer'       => array( 'normalize_historical_row($key)' ),
		'RAN\Admin\ReleaseManagement\ReleaseManagementControls' => array( 'release_identity_check_nonce_action($token)' ),
		'RAN\Admin\ReleaseManagement\ReleaseManagementDisplay' => array( 'render_advanced_source_section($return_confirmation)', 'render_advanced_source_section($switch_confirmation)', 'render_return_confirmation($confirmation)', 'render_return_readiness_step_fragment($confirmation)', 'render_return_to_branch($return_confirmation)', 'render_settings($return_confirmation)', 'render_settings($switch_confirmation)', 'render_switch_confirmation($confirmation)', 'render_switch_confirmation_dialog($confirmation)', 'render_switch_to_releases_panel($switch_confirmation)' ),
		'RAN\Admin\ReleaseManagement\ReleaseSwitchWorkflowController' => array( 'process_switch_check_post_request($result_query_arguments)', 'string_field($key)' ),
		'RAN\Admin\RepositoryPickerController'             => array( 'credential_error_payload($credential)', 'expired_credential_result($credential)' ),
		'RAN\Admin\WebhookManagement\Display\WebhookDisplayModel' => array( 'projection_repository_id($row_key)' ),
		'RAN\Admin\WebhookManagement\WebhookManagementController' => array( 'string_value($key)' ),
		'RAN\AdoptionIdentity'                             => array( 'matches($token)', 'parse($token)' ),
		'RAN\Dashboard'                                    => array( 'query_key($key)', 'requested_provider_repository_id($key)', 'requested_route_slug($key)', 'set_plugin_headers($headers)' ),
		'RAN\Deployment\DeploymentActivityJournal'         => array( 'record_webhook_activity($key)' ),
		'RAN\Deployment\DeploymentAttemptSqlSession'       => array( 'prepare($arguments)', 'read_rows_with_executor($arguments)' ),
		'RAN\Deployment\PackageInstalledAction'            => array( 'announce_after_wordpress_lock($arguments)' ),
		'RAN\Deployment\RepositoryBranchCheckEvidenceStore' => array( 'clear_identity($token)' ),
		'RAN\Logging\BoosterLogger'                        => array( 'screened_value($key)', 'wp_error_field($key)' ),
		'RAN\PackageOperation'                             => array( 'present_scalar($key)', 'required_identifier($key)', 'required_scalar($key)' ),
		'RAN\PackageOperationService'                      => array( 'link_installed_release($token)' ),
		'RAN\PackageRemoval\PackageRemovalService'         => array( 'clear_observations($token)', 'provider_from_token($token)', 'recover($token)', 'recover_locked($token)', 'recover_unregistered($token)', 'run_recovery($token)' ),
		'RAN\RepositoryProvider\Admin\CredentialFieldMetadata' => array( '__construct($key)' ),
		'RAN\RepositoryProvider\AuthenticatedPreparedArchive' => array( 'authenticate_request($arguments)', 'has_authorization($headers)' ),
		'RAN\RepositoryProvider\Support\BoundedHttpClient' => array( 'response_header_values($header)' ),
		'RAN\RepositoryProvider\Support\StandardCredentialPolicy' => array( '__construct($from_constants)' ),
		'RAN\RepositoryProvider\WebhookRequest'            => array( 'validate_retained_headers($headers)' ),
		'RAN\Secrets\SecretsStorageProvisioner'            => array( 'adopt_recovery($token)', 'reset_orphaned_storage($confirmation)' ),
		'RAN\Settings\GeneralPreferenceStore'              => array( 'boolean_default($key)', 'boolean_projection($key)', 'integer_default($key)', 'integer_projection($key)', 'saved_integer($key)', 'saved_value($key)', 'source_override_projection($key)', 'valid_integer($key)' ),
		'RAN\Storage\SchemaConnection'                     => array( 'prepare($arguments)' ),
		'RAN\Storage\SqlReadConnection'                    => array( 'prepare($arguments)' ),
		'RAN\Troubleshooting\InstallationFacts'            => array( 'ini_boolean($key)', 'ini_number($key)', 'ini_presence($key)' ),
		'RAN\Webhook\SignedWebhookVerifier'                => array( 'single_raw_header($header_name)' ),
		'RAN\Webhook\WebhookStateStore'                    => array( 'mutate($key)', 'valid_storage_key($key)' ),
		'RAN\WordPress\ManagedReleaseStore'                => array( 'row($token)' ),
		'RAN\WordPress\ManagedReleaseTargetRegistrar'      => array( 'complete_pending_native_mutation($key)', 'has_native_target_state($key)', 'install_release($confirmation)', 'is_admitted_return_to_branch($key)', 'is_post_self_update_blocked($key)', 'post_self_update_guard($key)', 'take_exact_install($key)' ),
		'RAN\WordPress\ManagedReleaseUpdaterRegistrar'     => array( 'invoke($arguments)', 'plugin($arguments)', 'releases($arguments)', 'theme($arguments)' ),
		'RAN\WordPress\SwitchToReleasesCheckStore'         => array( 'clear_identity($token)' ),
		'RAN\WordPress\WordPressOrgUpdateRequestFilter'    => array( 'is_update_endpoint($key)' ),
		'RAN\WordPress\WordPressUpdaterLock'               => array( 'forget_owner($token)', 'owner_value($token)', 'recorded($token)', 'release($token)', 'release_recorded_owner($token)', 'token_timestamp($token)' ),
	);

	private const NON_SECRET_TYPE_PATTERN = '/^(?:bool|int|float)$|SecretsFile|CredentialUsage|CredentialExpiry|SecretsStorage|CredentialAuthority|ProviderSecret|CredentialProfile|ProviderCredential|ProviderWebhookPolicy|SiteKeyStore|SecretsDocumentCodec|SignedWebhookVerification/';

	public function test_every_secret_carrying_parameter_across_ran_is_marked_sensitive(): void {
		$checked  = array();
		$unmarked = array();
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/RAN' ) );

		/** @var SplFileInfo $file */
		foreach ( $iterator as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static codebase audit reads tracked RAN/ PHP files.
			$source = file_get_contents( $file->getPathname() );
			if ( ! is_string( $source )
				|| 1 !== preg_match( '/^\s*namespace\s+([^;]+);/m', $source, $ns_match )
				|| 1 > preg_match_all( '/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $source, $type_matches ) ) {
				continue;
			}
			$namespace = trim( $ns_match[1] );
			foreach ( $type_matches[1] as $short_name ) {
				$fqcn = $namespace . '\\' . $short_name;
				if ( ! class_exists( $fqcn ) && ! interface_exists( $fqcn ) && ! trait_exists( $fqcn ) && ! enum_exists( $fqcn ) ) {
					continue;
				}
				$reflection = new ReflectionClass( $fqcn );
				foreach ( $reflection->getMethods() as $method ) {
					if ( $method->getDeclaringClass()->getName() !== $fqcn ) {
						continue;
					}
					foreach ( $method->getParameters() as $parameter ) {
						if ( ! $this->should_audit_parameter( $parameter, $fqcn ) ) {
							continue;
						}
						$member = $method->getName() . '($' . $parameter->getName() . ')';
						if ( in_array( $member, self::NON_SECRET_ALLOWLIST[ $fqcn ] ?? array(), true ) ) {
							continue;
						}
						$entry     = $fqcn . '::' . $member;
						$checked[] = $entry;
						if ( array() === $parameter->getAttributes( SensitiveParameter::class ) ) {
							$unmarked[] = $entry;
						}
					}
				}
			}
		}

		foreach ( array(
			AuthenticatedPreparedArchive::class . '::guard_request($arguments)',
			AuthenticatedPreparedArchive::class . '::strip_authentication_from_redirect($headers)',
			AuthenticatedPreparedArchive::class . '::has_valid_authorization($headers)',
			AdmittedBranchHostAdapter::class . '::defer_lock_release_until_shutdown($token)',
			BranchArchiveTransfer::class . '::archive_authorization($headers)',
			CredentialProfileService::class . '::save($secret)',
			'RAN\\Admin\\WebhookProfileService::save($secret)',
			SecretsDocumentCodec::class . '::assert_webhook_collection($records)',
			SecretsDocumentCodec::class . '::credential_destroyed($record)',
			SecretsDocumentCodec::class . '::credential_destroy_on($record)',
			SecretsDocumentCodec::class . '::validate_credential($metadata)',
			SecretsDocumentCodec::class . '::validate_webhook($metadata)',
			ProviderCredentialPolicy::class . '::normalize_credential($metadata)',
			ProviderCredentialPolicy::class . '::normalize_credential($secret)',
			ProviderCredentialPolicy::class . '::credential_from_constants($constants)',
			ProviderCredentialPolicy::class . '::validate_submitted_credential($metadata)',
			ProviderCredentialPolicy::class . '::validate_submitted_credential($secret)',
			'RAN\\RepositoryProvider\\Support\\StandardCredentialPolicy::normalize_credential($metadata)',
			'RAN\\RepositoryProvider\\Support\\StandardCredentialPolicy::validate_submitted_credential($metadata)',
			'RAN\\RepositoryProvider\\Support\\StandardCredentialPolicy::validate_host_configuration($validated)',
			ProviderWebhookPolicy::class . '::normalize_webhook($secret)',
			WebhookRequest::class . '::__construct($headers)',
			WebhookRequest::class . '::normalize_header_value($values)',
			PortabilityController::class . '::export_password_error($password)',
			PortabilityController::class . '::export_password_error($confirmation)',
			PortabilityController::class . '::lookup_review_scope($credential)',
			PortabilityController::class . '::ajax_lookup_review_nonce_action($credential)',
			PortabilityController::class . '::lookup_review_nonce_action($credential)',
			BlueprintArchive::class . '::accepts_password($password)',
			BlueprintArchive::class . '::seal($json)',
			BlueprintArchive::class . '::sealing_key($header)',
			BlueprintRepositoryVerifier::class . '::can_transfer($credential)',
			BlueprintRepositoryVerifier::class . '::verify($credential)',
			PortabilityApplicationService::class . '::apply_item($credential)',
			PortabilityApplicationService::class . '::credential_id($credential)',
			WpConfigSecretsPathWriter::class . '::build_candidate($original)',
			WpConfigSecretsPathWriter::class . '::build_removal_candidate($original)',
			WpConfigSecretsPathWriter::class . '::build_retarget_candidate($original)',
			WpConfigSecretsPathWriter::class . '::validate_candidate($candidate)',
			WpConfigSecretsPathWriter::class . '::replace_config($candidate)',
			WpConfigSecretsPathWriter::class . '::replace_config($original)',
			WpConfigSecretsPathWriter::class . '::stage_temporary_config($contents)',
			WpConfigSecretsPathWriter::class . '::stage_temporary_config($original)',
			WpConfigSecretsPathWriter::class . '::tokens($contents)',
			WpConfigSecretsPathWriter::class . '::provenance_string($token)',
			WpConfigSecretsPathWriter::class . '::decode_php_string_literal($literal)',
			WpConfigSecretsPathWriter::class . '::write_handle($contents)',
		) as $required ) {
			self::assertContains( $required, $checked );
		}

		self::assertSame( array(), $unmarked, 'These parameters can carry secret material and need #[\SensitiveParameter].' );
	}

	public function test_sensitive_parameter_redacts_secret_records_in_exception_traces(): void {
		$canary            = 'trace-redaction-secret-canary-9876543210';
		$provider          = ProviderCode::parse( 'fixture' );
		$received_metadata = null;
		$credential_policy = $this->createStub( ProviderCredentialPolicy::class );
		$credential_policy->method( 'get_provider' )->willReturn( $provider );
		$credential_policy->method( 'normalize_credential' )->willReturnCallback(
			static function ( array $metadata, #[\SensitiveParameter] mixed $secret ) use ( &$received_metadata ): array {
				$received_metadata = $metadata;
				unset( $secret );
				throw new \RuntimeException( 'Force credential trace inspection.' );
			}
		);
		$webhook_policy = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturn( $provider );
		$webhook_policy->method( 'normalize_webhook' )->willThrowException( new \RuntimeException( 'Force webhook trace inspection.' ) );

		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( $provider, $credential_policy, $webhook_policy );
		$codec = new SecretsDocumentCodec( array( 'RAN_BOOSTER_GITHUB_TOKEN' => $canary ), $catalog );

		$cases = array(
			static fn () => $codec->assert_webhook_collection(
				array(
					'wh_a' => array(
						'label'        => 'A',
						'scope'        => 'invalid_scope',
						'target'       => 'acme/repo',
						'authority_id' => '1',
						'revision'     => 1,
						'origin'       => 'manual',
						'secret'       => $canary,
					),
				)
			),
			static fn () => $codec->revalidate_stored_credential(
				'fixture',
				array(
					'label'         => 'Fixture token',
					'kind'          => 'api-token',
					'configuration' => array(),
					'secret'        => $canary,
				)
			),
			static fn () => $codec->revalidate_stored_webhook(
				'fixture',
				array(
					'label'        => 'Fixture webhook',
					'scope'        => 'owner',
					'target'       => 'acme',
					'authority_id' => '',
					'revision'     => 1,
					'origin'       => 'manual',
					'secret'       => $canary,
				)
			),
		);

		foreach ( $cases as $invoke ) {
			try {
				$invoke();
				self::fail( 'Expected invalid or throwing codec check to throw.' );
			} catch ( \RuntimeException $failure ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect trace bytes in test to prove secret redaction.
				self::assertStringNotContainsString( $canary, var_export( $failure->getTrace(), true ) );
			}
		}

		self::assertIsArray( $received_metadata );
		self::assertArrayNotHasKey( 'secret', $received_metadata );
	}

	public function test_sensitive_parameter_redacts_portability_passwords_in_exception_traces(): void {
		$password_canary       = 'blueprint-password-canary-9876543210';
		$confirmation_canary   = 'blueprint-confirmation-canary-1234567890';
		$salt_canary           = 'blueprint-salt-canary-5555555555';
		$header_canary         = 'webhook-shared-token-header-canary-7777777777';
		$json_canary           = '{"credentials":{"gh":{"secret":"blueprint-json-secret-canary-4444444444"}}}';
		$config_canary         = "<?php\ndefine('DB_PASSWORD', 'wp-config-secret-canary-6666666666');\n";
		$writer                = new WpConfigSecretsPathWriter();
		$snapshot              = array(
			'contents' => $config_canary,
			'dev'      => 1,
			'ino'      => 1,
			'mode'     => 0100600,
			'uid'      => 0,
			'gid'      => 0,
			'nlink'    => 1,
			'size'     => strlen( $config_canary ),
			'mtime'    => 1,
			'ctime'    => 1,
		);
		$accepts_password      = ( new ReflectionMethod( BlueprintArchive::class, 'accepts_password' ) )->getClosure();
		$seal                  = ( new ReflectionMethod( BlueprintArchive::class, 'seal' ) )->getClosure();
		$sealing_key           = ( new ReflectionMethod( BlueprintArchive::class, 'sealing_key' ) )->getClosure();
		$export_password_error = ( new ReflectionMethod( PortabilityController::class, 'export_password_error' ) )->getClosure();
		$build                 = ( new ReflectionMethod( WpConfigSecretsPathWriter::class, 'build_candidate' ) )->getClosure( $writer );
		$tokens                = ( new ReflectionMethod( WpConfigSecretsPathWriter::class, 'tokens' ) )->getClosure( $writer );
		$stage                 = ( new ReflectionMethod( WpConfigSecretsPathWriter::class, 'stage_temporary_config' ) )->getClosure( $writer );
		$validate              = ( new ReflectionMethod( WpConfigSecretsPathWriter::class, 'validate_candidate' ) )->getClosure( $writer );

		$cases = array(
			array( BlueprintArchive::class, 'accepts_password', array( 0 ), static fn () => $accepts_password( array( $password_canary ) ) ),
			array( BlueprintArchive::class, 'seal', array( 0, 1 ), static fn () => $seal( $json_canary, 'short' ) ),
			array(
				BlueprintArchive::class,
				'sealing_key',
				array( 0, 1 ),
				static fn () => $sealing_key(
					$password_canary,
					array(
						'opslimit' => 'invalid',
						'memlimit' => 0,
						'salt'     => $salt_canary,
					)
				),
			),
			array(
				BlueprintArchive::class,
				'read_from',
				array( 1 ),
				static fn () => ( new BlueprintArchive() )->read_from(
					'/nonexistent-ran-booster-blueprint-' . bin2hex( random_bytes( 8 ) ) . '.zip',
					$password_canary
				),
			),
			array( PortabilityController::class, 'export_password_error', array( 1, 2 ), static fn () => $export_password_error( true, $password_canary, array( $confirmation_canary ) ) ),
			array(
				WebhookRequest::class,
				'normalize_header_value',
				array( 0 ),
				static fn () => new WebhookRequest(
					ProviderCode::parse( 'fixture' ),
					'{}',
					array( 'x-webhook-token' => array( $header_canary, 'ambiguous-second-value' ) ),
					array( 'x-webhook-token' )
				),
			),
			array( WpConfigSecretsPathWriter::class, 'build_candidate', array( 0 ), static fn () => $build( $config_canary, '/private/secrets/ran-booster-store.json' ) ),
			array( WpConfigSecretsPathWriter::class, 'tokens', array( 0 ), static fn () => $tokens( $config_canary . 'function (' ) ),
			array( WpConfigSecretsPathWriter::class, 'stage_temporary_config', array( 1, 2 ), static fn () => $stage( '/nonexistent-ran-booster-dir', $config_canary, $snapshot ) ),
			array( WpConfigSecretsPathWriter::class, 'validate_candidate', array( 0 ), static fn () => $validate( $config_canary ) ),
		);

		$canaries = array(
			$password_canary,
			$confirmation_canary,
			$salt_canary,
			$header_canary,
			'blueprint-json-secret-canary-4444444444',
			'wp-config-secret-canary-6666666666',
		);

		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Temporarily enable exception frame arguments to prove #[\SensitiveParameter] redaction at runtime.
		$previous_ignore_args = ini_set( 'zend.exception_ignore_args', '0' );
		try {
			foreach ( $cases as list( $expected_class, $expected_method, $sensitive_indexes, $invoke ) ) {
				try {
					$invoke();
					self::fail( 'Expected secret-carrying boundary call to throw for trace inspection.' );
				} catch ( Throwable $failure ) {
					$trace = $failure->getTrace();
					$frame = null;
					foreach ( $trace as $candidate_frame ) {
						if ( ( $candidate_frame['class'] ?? null ) === $expected_class
							&& ( $candidate_frame['function'] ?? null ) === $expected_method
						) {
							$frame = $candidate_frame;
							break;
						}
					}
					self::assertIsArray( $frame, 'Expected trace frame for ' . $expected_class . '::' . $expected_method );
					foreach ( $sensitive_indexes as $arg_index ) {
						self::assertInstanceOf(
							SensitiveParameterValue::class,
							$frame['args'][ $arg_index ] ?? null,
							'Sensitive argument #' . $arg_index . ' of ' . $expected_class . '::' . $expected_method . '() must be redacted.'
						);
					}
					if ( WebhookRequest::class === $expected_class ) {
						self::assertSame( WebhookRequest::class, $trace[1]['class'] ?? null );
						self::assertSame( '__construct', $trace[1]['function'] ?? null );
						self::assertInstanceOf( SensitiveParameterValue::class, $trace[1]['args'][2] ?? null );
					}
					for ( $current = $failure; null !== $current; $current = $current->getPrevious() ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect trace bytes across the full exception chain in test to prove secret redaction.
						$serialized = var_export( $current->getTrace(), true ) . "\n" . $current->getMessage();
						foreach ( $canaries as $canary ) {
							self::assertStringNotContainsString( $canary, $serialized );
						}
					}
				}
			}
		} finally {
			if ( false !== $previous_ignore_args ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the process zend.exception_ignore_args setting immediately after trace inspection.
				ini_set( 'zend.exception_ignore_args', $previous_ignore_args );
			}
		}
	}

	private function should_audit_parameter( ReflectionParameter $parameter, string $fqcn ): bool {
		$name = $parameter->getName();
		if ( in_array( $name, self::NON_SECRET_PARAM_NAMES, true ) ) {
			return false;
		}
		$type = $parameter->getType();
		if ( $type instanceof ReflectionNamedType && 1 === preg_match( self::NON_SECRET_TYPE_PATTERN, $type->getName() ) ) {
			return false;
		}

		return ( str_starts_with( $fqcn, 'RAN\\Secrets\\' ) && in_array( $name, array( 'record', 'records', 'document', 'metadata' ), true ) )
			|| ( in_array( $fqcn, array( ProviderCredentialPolicy::class, 'RAN\\RepositoryProvider\\Support\\StandardCredentialPolicy' ), true )
				&& in_array( $name, array( 'metadata', 'validated' ), true ) )
			|| ( BlueprintArchive::class === $fqcn && 'json' === $name )
			|| ( WpConfigSecretsPathWriter::class === $fqcn
				&& ( in_array( $name, array( 'original', 'candidate', 'contents', 'tokens', 'literal' ), true )
					|| 'same_snapshot' === $parameter->getDeclaringFunction()->getName() ) )
			|| ( WebhookRequest::class === $fqcn && 'values' === $name )
			|| 1 === preg_match( self::CARRIERS, $name );
	}
}
