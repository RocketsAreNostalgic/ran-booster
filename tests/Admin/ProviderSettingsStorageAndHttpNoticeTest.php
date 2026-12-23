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
use RAN\Admin\{ProviderProfileAdminController, ProviderRepositoryRowsNormalizer, ProviderSettingsPresenter};
use RAN\RepositoryProvider\{ProviderRegistry, ProviderSecretPolicyCatalog};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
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
