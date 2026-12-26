<?php
/**
 * Unit and view tests for manual storage setup warnings (#1978) and non-HTTPS admin notices (#1876).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\{AdminStatusSummaryRenderer, NonceField, ProviderManagementTableRenderer, RepositoryDetailRenderer, RepositoryTableRenderer};
use RAN\Admin\{CredentialExpiryNotice, CredentialExpiryReminder, ProviderProfileAdminController, ProviderRepositoryRowsNormalizer, ProviderSettingsPresenter};
use RAN\RepositoryProvider\{InvalidCredentialInput, ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderDiagnosticRequest, ProviderDiagnostics, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog, RepositoryProvider};
use RAN\RepositoryProvider\Admin\{CredentialKindMetadata, ProviderAdminMetadata};
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\Secrets\{SecretsFile, SecretsRuntimeAvailability, SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\{ExternalFixtureProvider, SuppliesProviderManualCapabilities};
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};
use RAN\Tests\Support\{InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
use RuntimeException;

final class ProviderSettingsStorageAndHttpNoticeTest extends TestCase {

	public function test_presenter_distinguishes_auto_setup_ready_from_manual_setup_required_and_configured_storage(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$auto = $this->createStub( SecretsStorageProvisioner::class );
		$auto->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( '/private/ran-booster/ran-booster-store.json' ) );
		$auto_data = $this->presenter( null, $auto )->build( 'fixture' );
		self::assertTrue( $auto_data['storage_setup_on_save'] );
		self::assertNull( $auto_data['storage_manual_setup'] );

		$manual_message = 'wp-config.php is not writable by PHP. Add the checked path manually to wp-config.php.';
		$manual         = $this->createStub( SecretsStorageProvisioner::class );
		$manual->method( 'status' )->willReturn( SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', $manual_message ) );
		$manual_data = $this->presenter( null, $manual )->build( 'fixture' );
		self::assertFalse( $manual_data['storage_setup_on_save'] );
		self::assertSame( $manual_message, $manual_data['storage_manual_setup']['message'] ?? null );
		self::assertStringEndsWith( '?page=ran-booster-settings#ran-booster-storage', $manual_data['storage_manual_setup']['settings_url'] ?? '' );

		$throwing = $this->createStub( SecretsStorageProvisioner::class );
		$throwing->method( 'status' )->willThrowException( new RuntimeException( 'sensitive /private/path failure' ) );
		$throwing_data = $this->presenter( null, $throwing )->build( 'fixture' );
		self::assertFalse( $throwing_data['storage_setup_on_save'] );
		self::assertSame( 'Storage status is unavailable.', $throwing_data['storage_manual_setup']['message'] ?? null );

		$configured = $this->createMock( SecretsStorageProvisioner::class );
		$configured->expects( self::never() )->method( 'status' );
		$configured_data = $this->presenter( '/configured/ran-booster-store.json', $configured )->build( 'fixture' );
		self::assertFalse( $configured_data['storage_setup_on_save'] );
		self::assertNull( $configured_data['storage_manual_setup'] );
	}

	public function test_provider_modals_render_manual_storage_warning_before_secret_inputs(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$reason      = 'wp-config.php is not writable by PHP. Add the checked path manually to wp-config.php.';
		$manual_html = $this->render_provider_page(
			'credentials',
			'https://example.test/wp-json/ran-booster/v1/webhooks/fixture',
			false,
			array(
				'message'      => $reason,
				'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
			)
		);

		self::assertSame( 2, substr_count( $manual_html, 'data-ran-booster-storage-manual-setup-notice' ) );
		self::assertSame( 2, substr_count( $manual_html, $reason ) );
		self::assertSame( 2, substr_count( $manual_html, 'Review Secure credential storage in Settings' ) );
		self::assertStringContainsString( 'id="ran-booster-access-storage-manual-setup"', $manual_html );
		self::assertStringContainsString( 'id="ran-booster-webhook-storage-manual-setup"', $manual_html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-access-secret-help ran-booster-access-storage-manual-setup"', $manual_html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-webhook-secret-guidance ran-booster-webhook-storage-manual-setup"', $manual_html );
		self::assertStringNotContainsString( 'data-ran-booster-storage-setup-note', $manual_html );
		self::assertLessThan( strpos( $manual_html, 'id="ran-booster-access-secret"' ), strpos( $manual_html, 'data-ran-booster-storage-manual-setup-notice' ) );
		self::assertLessThan( strpos( $manual_html, 'id="ran-booster-webhook-secret"' ), strrpos( $manual_html, 'data-ran-booster-storage-manual-setup-notice' ) );

		$auto_html = $this->render_provider_page( 'credentials', 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture', true, null );
		self::assertSame( 2, substr_count( $auto_html, 'data-ran-booster-storage-setup-note' ) );
		self::assertStringNotContainsString( 'data-ran-booster-storage-manual-setup-notice', $auto_html );
		self::assertStringNotContainsString( 'ran-booster-access-storage-manual-setup', $auto_html );
		self::assertStringNotContainsString( 'ran-booster-webhook-storage-manual-setup', $auto_html );
	}

	public function test_insecure_transport_notice_handles_https_plain_http_and_reverse_proxy(): void {
		self::assertNull( ProviderSettingsPresenter::insecure_transport_notice( 'provider', true, 'https://example.test/wp-admin/' ) );
		self::assertNull( ProviderSettingsPresenter::insecure_transport_notice( 'transporter', true, 'http://example.test/wp-admin/' ) );

		foreach ( array(
			array( 'provider', 'http://example.test/wp-admin/', 'plain_http', 'local development site' ),
			array( 'provider', 'https://example.test/wp-admin/', 'reverse_proxy', 'reverse proxy' ),
			array( 'transporter', 'http://example.test/wp-admin/', 'plain_http', 'Blueprint passwords' ),
			array( 'transporter', 'https://example.test/wp-admin/', 'reverse_proxy', 'reverse proxy' ),
		) as [ $surface, $url, $mode, $needle ] ) {
			$notice = ProviderSettingsPresenter::insecure_transport_notice( $surface, false, $url );
			self::assertIsArray( $notice );
			self::assertSame( $mode, $notice['mode'] );
			self::assertStringContainsString( $needle, $notice['message'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_and_portability_views_render_non_blocking_http_warnings_and_omit_under_https(): void {
		require_once __DIR__ . '/ProviderSettingsPresenterWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$https_webhook                         = 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture';
		$http_webhook                          = 'http://example.test/wp-json/ran-booster/v1/webhooks/fixture';
		$GLOBALS['ran_booster_test_is_ssl']    = false;
		$GLOBALS['ran_booster_test_admin_url'] = 'http://example.test/wp-admin/';
		$provider_http                         = $this->render_provider_page( 'credentials', $https_webhook );
		$portability_http                      = $this->render_portability_page();
		self::assertStringContainsString( 'data-ran-booster-http-transport-notice="plain_http"', $provider_http );
		self::assertStringContainsString( 'data-ran-booster-http-transport-notice="plain_http"', $portability_http );
		self::assertStringContainsString( 'Save credential', $provider_http );
		self::assertStringContainsString( 'Download Blueprint', $portability_http );

		$combined_secrets = $this->render_provider_page( 'signing-secrets', $http_webhook );
		self::assertSame( 1, substr_count( $combined_secrets, 'data-ran-booster-ui-notice-intent="warning"' ) );
		self::assertSame( 1, substr_count( $combined_secrets, 'data-ran-booster-http-transport-notice="plain_http"' ) );
		self::assertSame( 1, substr_count( $combined_secrets, 'data-ran-booster-webhook-http-endpoint-notice' ) );
		self::assertStringContainsString( 'This site’s webhook endpoint URL uses plain HTTP.', $combined_secrets );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-http-endpoint-notice', $this->render_provider_page( 'overview', $http_webhook, false, null, 'repo-1' ) );

		$GLOBALS['ran_booster_test_admin_url'] = 'https://example.test/wp-admin/';
		self::assertStringContainsString( 'data-ran-booster-http-transport-notice="reverse_proxy"', $this->render_provider_page( 'signing-secrets', $https_webhook ) );
		self::assertStringContainsString( 'data-ran-booster-http-transport-notice="reverse_proxy"', $this->render_portability_page() );

		$GLOBALS['ran_booster_test_is_ssl'] = true;
		$provider_https                     = $this->render_provider_page( 'signing-secrets', $https_webhook );
		self::assertStringNotContainsString( 'data-ran-booster-http-transport-notice', $provider_https );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-http-endpoint-notice', $provider_https );
		self::assertStringNotContainsString( 'data-ran-booster-http-transport-notice', $this->render_portability_page() );
		self::assertStringContainsString( 'data-ran-booster-webhook-http-endpoint-notice', $this->render_provider_page( 'signing-secrets', $http_webhook ) );
	}

	/** @return iterable<string, array{bool, array<string, bool>, string, bool}> */
	public static function http_site_url_link_cases(): iterable {
		yield 'single site authorized' => array(
			false,
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
			),
			'<a href="https://example.test/wp-admin/options-general.php">HTTPS site URL</a>',
			true,
		);
		yield 'multisite with manage_sites' => array(
			true,
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
				'manage_sites'     => true,
			),
			'<a href="https://example.test/wp-admin/network/site-info.php?id=7">HTTPS site URL</a>',
			true,
		);
		yield 'multisite without manage_sites' => array(
			true,
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
				'manage_sites'     => false,
			),
			'Use an HTTPS site URL so Git providers can deliver webhooks securely',
			false,
		);
	}

	/** @param array<string, bool> $caps */
	#[DataProvider( 'http_site_url_link_cases' )]
	public function test_provider_http_endpoint_notice_links_site_url_by_capability( bool $multisite, array $caps, string $expected_http, bool $expects_http_link ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$GLOBALS['ran_booster_package_view_blog_id']   = 7;
		$GLOBALS['ran_booster_test_capabilities']      = $caps;
		try {
			$http_html = $this->render_provider_page( 'signing-secrets', 'http://example.test/wp-json/ran-booster/v1/webhooks/fixture', false, null, '', false );
			self::assertStringContainsString( $expected_http, $http_html );
			self::assertSame( $expects_http_link, str_contains( $http_html, 'HTTPS site URL</a>' ) );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_package_view_blog_id'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_missing_repository_and_storage_error_links_gate_on_manage_options(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$storage_messages = array(
			'Encrypted credential storage is unavailable. Open Secure credential storage to set it up or repair it.',
			SecretsStorageProvisioner::auto_provision_failure_message( 'wp_config_not_writable' ),
			SecretsStorageProvisioner::auto_provision_failure_message( 'wp_config_unavailable' ),
			SecretsStorageProvisioner::auto_provision_failure_message( 'storage_key_present_without_path' ),
			SecretsStorageProvisioner::auto_provision_failure_message( 'location_unavailable' ),
		);
		foreach ( $storage_messages as $storage_msg ) {
			self::assertLessThanOrEqual( 255, strlen( $storage_msg ) );
			self::assertStringNotContainsString( '<', $storage_msg );
		}
		try {
			foreach ( array( false, true ) as $multisite ) {
				$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
				$GLOBALS['ran_booster_test_capabilities']      = array( 'manage_options' => true );
				$prefix                                        = $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/';

				$missing_html = $this->render_provider_page( 'overview', 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture', false, null, 'missing-repo-id', false );
				self::assertStringContainsString( '<a href="' . $prefix . 'admin.php?page=ran-booster&amp;tab=fixture&amp;panel=repositories">repository list</a>', $missing_html );

				foreach ( $storage_messages as $storage_msg ) {
					$scoped_error = NonceField::scoped_error_notice_markup( 'ran-booster-access-profile-error', $storage_msg, null, null, ProviderProfileAdminController::storage_error_html( $storage_msg ) );
					self::assertStringContainsString( '<a href="' . $prefix . 'admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>', $scoped_error );
				}
			}

			$GLOBALS['ran_booster_package_view_multisite'] = false;
			$GLOBALS['ran_booster_test_capabilities']      = array( 'manage_options' => true );

			$modal_error = SecretsStorageProvisioner::auto_provision_failure_message( 'wp_config_not_writable' );
			$modal_html  = $this->render_provider_page( 'credentials', 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture', false, null, '', false, $modal_error );
			self::assertStringContainsString( 'id="ran-booster-access-profile-error"', $modal_html );
			self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a> in Settings for manual setup instructions.', $modal_html );

			$render_notices = static function ( bool $manage_options, array $notice_list ): string {
				$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => $manage_options );
				$messages                                 = $notice_list;
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/notices.php';
				return (string) ob_get_clean();
			};
			$native_notices = array(
				array(
					'type'    => 'error',
					'code'    => 'ran_booster_credentials_error',
					'message' => $modal_error,
				),
				array(
					'type'    => 'error',
					'code'    => 'ran_booster_deployment_failed',
					'message' => 'Failed. <a href="https://example.test/activity">Activity ID</a>: <code>abc</code>.',
				),
			);
			$linked_notice  = $render_notices( true, $native_notices );
			self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a> in Settings for manual setup instructions.', $linked_notice );
			self::assertStringContainsString( '<a href="https://example.test/activity">Activity ID</a>: <code>abc</code>.', $linked_notice );

			$plain_notice = $render_notices( false, array( $native_notices[0] ) );
			self::assertStringContainsString( 'Open Secure credential storage in Settings for manual setup instructions.', $plain_notice );
			self::assertStringNotContainsString( '<a ', $plain_notice );

			self::assertSame( '&lt;script&gt;Secure credential storage&lt;/script&gt;', ProviderProfileAdminController::storage_error_html( '<script>Secure credential storage</script>' ) );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			foreach ( $storage_messages as $storage_msg ) {
				self::assertStringNotContainsString( '<a ', ProviderProfileAdminController::storage_error_html( $storage_msg ) );
			}
			self::assertStringNotContainsString( 'repository list</a>', $this->render_provider_page( 'overview', 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture', false, null, 'missing-repo-id', false ) );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_repository_detail_manual_setup_links_saved_credentials_to_storage_when_unavailable(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		try {
			$provider                      = array(
				'code'           => 'fixture',
				'label'          => 'Fixture',
				'capabilities'   => array( 'webhooks' => true ),
				'webhook_scopes' => array(
					array(
						'code'  => 'repository',
						'label' => 'Repository',
					),
				),
				'webhook_setup'  => array( 'event' => 'Push events' ),
			);
			$selected_repository_row       = array(
				'repository'          => 'owner/repo',
				'repository_id'       => 'repo-1',
				'has_branch_consumer' => true,
				'source_key'          => 'branch',
				'packages'            => array(),
			);
			$activity_url                  = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=activity';
			$credentials_read_only         = false;
			$credential_authority_held     = true;
			$has_webhook_settings          = false;
			$provider_return_url           = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories';
			$requested_repository_id       = 'repo-1';
			$storage_unavailable           = true;
			$webhook_assistance_site_ready = true;
			$webhook_at_capacity           = false;
			$webhook_capacity_note         = '';
			$webhook_endpoint              = 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture';
			$webhook_profiles              = array();
			$webhook_site_reasons          = array();
			$webhook_setup                 = array( 'event' => 'Push events' );
			$webhook_management            = null;
			$repository_detail_renderer    = new RepositoryDetailRenderer();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/repository-detail.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Saved credentials</a> are unavailable.', $html );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_invalid_constant_surfaces_safe_warning_in_provider_views_and_expiry_notice_without_blocking_saved_profiles(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Secrets/MaterialTagWordPressFunctions.php';

		$directory = sys_get_temp_dir() . '/ran-booster-provider-invalid-const-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable isolated fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );

		$expected_message = "Enter the user or organisation selected as the token's resource owner, not an email address.";
		$false_message    = 'Deployment token constant must be a personal access token string or an associative array.';
		$remediation      = 'Fix or remove RAN_BOOSTER_FIXTURE_TOKEN in wp-config.php, or use a saved credential instead.';
		$credential_kinds = array( new CredentialKindMetadata( 'classic', 'Classic PAT', 'Token', '', array(), 'Classic' ) );
		$policy           = new StandardCredentialPolicy(
			ProviderCode::parse( 'fixture' ),
			$credential_kinds,
			constant_names: array( 'RAN_BOOSTER_FIXTURE_TOKEN' ),
			from_constants: static function ( #[\SensitiveParameter] array $constants ) use ( $expected_message, $false_message ): ?array {
				$value = $constants['RAN_BOOSTER_FIXTURE_TOKEN'] ?? null;
				if ( null === $value ) {
					return null;
				}
				if ( false === $value ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe test copy screened by InvalidCredentialInput.
					throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, $false_message );
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe test copy screened by InvalidCredentialInput.
				throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $expected_message );
			}
		);
		$provider         = new class( $policy, $credential_kinds ) implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderManualCapabilities;

			/** @param list<CredentialKindMetadata> $credential_kinds */
			public function __construct(
				private readonly ProviderCredentialPolicy $policy,
				private readonly array $credential_kinds
			) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'fixture' ),
					'Fixture',
					'https://example.test/',
					'Owner',
					new ProviderAdminMetadata( $this->credential_kinds, array() )
				);
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return new class() implements ProviderDiagnostics {
					public function diagnose( ProviderDiagnosticRequest $request ): array {
						unset( $request );
						return array();
					}
				};
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
		};

		try {
			$policies = new ProviderSecretPolicyCatalog();
			$registry = new ProviderRegistry( array( $provider ), $policies );
			$writer   = SecretsFileTestFactory::create( $path, array(), $policies );
			$saved_id = $writer->save_credential(
				'fixture',
				null,
				array(
					'label'         => 'Saved classic token',
					'kind'          => 'classic',
					'configuration' => array(),
					'self_destruct' => true,
					'destroy_on'    => '2026-12-28',
				),
				'fixture_saved_' . str_repeat( 'a', 32 ),
				true
			);

			$fg_token = 'fixture_secret_' . str_repeat( 'b', 40 );
			$secrets  = SecretsFileTestFactory::create(
				$path,
				array( 'RAN_BOOSTER_FIXTURE_TOKEN' => $fg_token ),
				$policies
			);

			// 1. Global wp-admin expiry notice check does not crash and still detects expiring saved credentials.
			$observations = new InMemoryCredentialExpiryObservationStore();
			$reminders    = new CredentialExpiryReminder(
				$registry,
				$secrets,
				$observations,
				static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-12-26T00:00:00Z' )
			);
			$affected     = $reminders->affected();
			self::assertCount( 1, $affected );
			self::assertSame( $saved_id, $affected[0]['id'] );
			$notice = new CredentialExpiryNotice( $reminders );
			self::assertTrue( $notice->should_load_dismissal_script() );

			// 2. Provider settings & package form stay non-fatal, keep saved profiles, and expose the safe notice.
			$presenter = new ProviderSettingsPresenter(
				$registry,
				$secrets,
				new CredentialUsageReader(),
				new InMemoryPublicRepositoryLookupProfileStore(),
				$observations,
				$reminders
			);
			$built     = $presenter->build( 'fixture' );
			self::assertSame( $expected_message . ' ' . $remediation, $built['provider']['invalid_constant_notice'] ?? null );
			self::assertSame( array( $saved_id ), array_column( $built['credential_profiles'], 'id' ) );

			$package_form = $presenter->build_package_form( 'fixture' );
			self::assertSame( array( $saved_id ), array_column( $package_form['providers'][0]['credential_profiles'] ?? array(), 'id' ) );
			self::assertSame( '', $package_form['providers'][0]['default_credential_id'] ?? null );

			// 3. Rendered provider view displays the accessible warning notice without leaking raw tokens (both available and unavailable storage).
			$render_view = static function ( array $provider_data, ProviderSettingsPresenter $view_presenter ): string {
				$data = $provider_data + array(
					'provider_view'           => 'credentials',
					'provider_task'           => 'repositories',
					'requested_repository_id' => '',
					'provider_list_state'     => array_fill_keys( array( 'search', 'kind', 'scope', 'status', 'orderby', 'order' ), '' ) + array(
						'paged'    => 1,
						'per_page' => 20,
					),
				);
				$data = array_merge(
					$data,
					( new ProviderRepositoryRowsNormalizer() )->project_page( $data ),
					$view_presenter->profile_list()->project( $data ),
					array(
						'webhook_endpoint'           => 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture',
						'webhook_management'         => null,
						'status_summary_renderer'    => new AdminStatusSummaryRenderer(),
						'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
						'repository_detail_renderer' => new RepositoryDetailRenderer(),
						'repository_table_renderer'  => new RepositoryTableRenderer(),
					)
				);
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed presenter locals mirror Dashboard output in view tests.
				extract( $data );
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/provider.php';

				return (string) ob_get_clean();
			};

			$html = $render_view( $built, $presenter );
			self::assertStringContainsString( 'data-ran-booster-invalid-constant-notice', $html );
			self::assertStringContainsString( 'Credential in wp-config.php cannot be used', $html );
			self::assertStringContainsString( esc_html( $expected_message . ' ' . $remediation ), $html );
			self::assertStringContainsString( 'Saved classic token', $html );
			self::assertStringNotContainsString( $fg_token, $html );

			$unavailable_secrets   = new SecretsFile(
				path: '/nonexistent/ran-booster-store.json',
				constants: array( 'RAN_BOOSTER_FIXTURE_TOKEN' => false ),
				provider_policies: $policies,
				availability: new SecretsRuntimeAvailability( false, false )
			);
			$unavailable_presenter = new ProviderSettingsPresenter(
				$registry,
				$unavailable_secrets,
				new CredentialUsageReader(),
				new InMemoryPublicRepositoryLookupProfileStore(),
				new InMemoryCredentialExpiryObservationStore()
			);
			$unavailable_built     = $unavailable_presenter->build( 'fixture' );
			self::assertTrue( $unavailable_built['secrets_storage_unavailable'] );
			self::assertSame( $false_message . ' ' . $remediation, $unavailable_built['provider']['invalid_constant_notice'] ?? null );
			$unavailable_html = $render_view( $unavailable_built, $unavailable_presenter );
			self::assertStringContainsString( 'data-ran-booster-invalid-constant-notice', $unavailable_html );
			self::assertStringContainsString( $false_message . ' ' . $remediation, $unavailable_html );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture file.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup fixture directory.
				rmdir( $directory );
			}
		}
	}

	private function presenter( ?string $secrets_path, ?SecretsStorageProvisioner $provisioner = null ): ProviderSettingsPresenter {
		$policies = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ) ), $policies );

		return new ProviderSettingsPresenter( $registry, new SecretsFile( $secrets_path, array(), $policies, new \RAN\Tests\Secrets\InMemorySiteKeyStore( $secrets_path ?? 'storage-notice-unconfigured' ) ), new CredentialUsageReader(), new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore(), secrets_storage: $provisioner );
	}

	/** @param array{message: string, settings_url: string}|null $storage_manual_setup */
	private function render_provider_page( string $provider_view, string $webhook_endpoint, bool $storage_setup_on_save = false, ?array $storage_manual_setup = null, string $requested_repository_id = '', ?bool $storage_unavailable_override = null, ?string $credential_form_error = null ): string {
		$presenter = $this->presenter( '/configured/ran-booster-store.json' );
		$data      = $presenter->build( 'fixture' ) + array(
			'provider_view'           => $provider_view,
			'provider_task'           => 'repositories',
			'requested_repository_id' => $requested_repository_id,
			'provider_list_state'     => array_fill_keys( array( 'search', 'kind', 'scope', 'status', 'orderby', 'order' ), '' ) + array(
				'paged'    => 1,
				'per_page' => 20,
			),
		);

		$data['storage_setup_on_save'] = $storage_setup_on_save;
		$data['storage_manual_setup']  = $storage_manual_setup;
		if ( null !== $storage_unavailable_override ) {
			$data['secrets_storage_unavailable'] = $storage_unavailable_override;
		}
		if ( null !== $credential_form_error ) {
			$data['credential_form_error'] = $credential_form_error;
		}
		$data['provider']['capabilities']['webhooks'] = true;
		$data['provider']['webhook_scopes']           = array( array_combine( array( 'code', 'label', 'requires_target', 'target_label', 'target_placeholder', 'description' ), array( 'repository', 'Repository', true, 'Repository', 'owner/repo', '' ) ) );

		$data = array_merge(
			$data,
			( new ProviderRepositoryRowsNormalizer() )->project_page( $data ),
			$presenter->profile_list()->project( $data ),
			array(
				'webhook_endpoint'                   => $webhook_endpoint,
				'webhook_management'                 => null,
				'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
				'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
				'repository_detail_renderer'         => new RepositoryDetailRenderer(),
				'repository_table_renderer'          => new RepositoryTableRenderer(),
			)
		);
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed presenter locals mirror Dashboard output in view tests.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';

		return (string) ob_get_clean();
	}

	private function render_portability_page(): string {
		$portability_export_rows = array( array_combine( array( 'name', 'identifier', 'type' ), array( 'Example Plugin', 'example/example.php', 'plugin' ) ) );
		$portability_review_rows = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability.php';

		return (string) ob_get_clean();
	}
}
