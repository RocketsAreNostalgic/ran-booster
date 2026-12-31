<?php
/**
 * Unit and view tests for manual storage setup warnings, non-HTTPS admin notices, and invalid constant handling.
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
use RAN\RepositoryProvider\{InvalidCredentialInput, ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog};
use RAN\RepositoryProvider\Admin\{CredentialKindMetadata, ProviderAdminMetadata};
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\Secrets\{SecretsFile, SecretsRuntimeAvailability, SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};
use RAN\Tests\Support\{AssertsMarkupStrings, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore, StubRepositoryProvider, TempDirectoryTrait};
use RuntimeException;

/** Verifies storage setup warnings, HTTP transport notices, capability-gated links, and invalid wp-config constants. */
final class ProviderSettingsStorageAndHttpNoticeTest extends TestCase {

	use AssertsMarkupStrings;
	use TempDirectoryTrait;

	private const WEBHOOK_URL      = 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture';
	private const HTTP_WEBHOOK_URL = 'http://example.test/wp-json/ran-booster/v1/webhooks/fixture';

	public function test_presenter_distinguishes_auto_setup_manual_setup_failure_redaction_and_configured_storage(): void {
		$status_data = function ( SecretsStorageProvisioningResult|\Throwable $outcome ): array {
			$provisioner = $this->createStub( SecretsStorageProvisioner::class );
			$outcome instanceof \Throwable
				? $provisioner->method( 'status' )->willThrowException( $outcome )
				: $provisioner->method( 'status' )->willReturn( $outcome );
			return $this->presenter( null, $provisioner )->build( 'fixture' );
		};

		$auto_data = $status_data( SecretsStorageProvisioningResult::setup_available( '/private/ran-booster/ran-booster-store.json' ) );
		self::assertTrue( $auto_data['storage_setup_on_save'] );
		self::assertNull( $auto_data['storage_manual_setup'] );

		$manual_message = 'wp-config.php is not writable by PHP. Add the checked path manually to wp-config.php.';
		$manual_data    = $status_data( SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', $manual_message ) );
		self::assertFalse( $manual_data['storage_setup_on_save'] );
		self::assertSame( $manual_message, $manual_data['storage_manual_setup']['message'] ?? null );
		self::assertStringEndsWith( '?page=ran-booster-settings#ran-booster-storage', $manual_data['storage_manual_setup']['settings_url'] ?? '' );

		// Provider/storage exceptions must redact sensitive local paths.
		$throwing_data = $status_data( new RuntimeException( 'sensitive /private/path failure' ) );
		self::assertFalse( $throwing_data['storage_setup_on_save'] );
		self::assertSame( 'Storage status is unavailable.', $throwing_data['storage_manual_setup']['message'] ?? null );

		$configured = $this->createMock( SecretsStorageProvisioner::class );
		$configured->expects( self::never() )->method( 'status' );
		$configured_data = $this->presenter( '/configured/ran-booster-store.json', $configured )->build( 'fixture' );
		self::assertFalse( $configured_data['storage_setup_on_save'] );
		self::assertNull( $configured_data['storage_manual_setup'] );
	}

	public function test_provider_modals_render_manual_storage_warning_or_auto_setup_note(): void {
		$reason      = 'wp-config.php is not writable by PHP. Add the checked path manually to wp-config.php.';
		$manual_args = array(
			'message'      => $reason,
			'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
		);
		$manual_html = $this->render_provider_page( 'credentials', self::WEBHOOK_URL, false, $manual_args, view_overrides: array( 'provider_modal_fragment' => 'access' ), template: 'provider/modals.php' )
			. $this->render_provider_page( 'signing-secrets', self::WEBHOOK_URL, false, $manual_args, view_overrides: array( 'provider_modal_fragment' => 'webhook' ), template: 'provider/modals.php' );
		self::assertSame( 2, substr_count( $manual_html, 'data-ran-booster-storage-manual-setup-notice' ) );
		self::assertSame( 2, substr_count( $manual_html, $reason ) );
		self::assertStringNotContainsString( 'data-ran-booster-storage-setup-note', $manual_html );

		$auto_html = $this->render_provider_page( 'credentials', self::WEBHOOK_URL, true, view_overrides: array( 'provider_modal_fragment' => 'access' ), template: 'provider/modals.php' )
			. $this->render_provider_page( 'signing-secrets', self::WEBHOOK_URL, true, view_overrides: array( 'provider_modal_fragment' => 'webhook' ), template: 'provider/modals.php' );
		self::assertSame( 2, substr_count( $auto_html, 'data-ran-booster-storage-setup-note' ) );
		self::assertStringNotContainsString( 'data-ran-booster-storage-manual-setup-notice', $auto_html );
	}

	public function test_insecure_transport_notice_handles_https_plain_http_and_reverse_proxy(): void {
		self::assertNull( ProviderSettingsPresenter::insecure_transport_notice( 'provider', true, 'https://example.test/wp-admin/' ) );
		self::assertNull( ProviderSettingsPresenter::insecure_transport_notice( 'transporter', true, 'http://example.test/wp-admin/' ) );

		foreach ( array(
			'provider plain HTTP'       => array( 'provider', 'http://example.test/wp-admin/', 'plain_http', 'local development site' ),
			'provider reverse proxy'    => array( 'provider', 'https://example.test/wp-admin/', 'reverse_proxy', 'reverse proxy' ),
			'transporter plain HTTP'    => array( 'transporter', 'http://example.test/wp-admin/', 'plain_http', 'Blueprint passwords' ),
			'transporter reverse proxy' => array( 'transporter', 'https://example.test/wp-admin/', 'reverse_proxy', 'reverse proxy' ),
		) as $label => [ $surface, $url, $mode, $needle ] ) {
			$notice = ProviderSettingsPresenter::insecure_transport_notice( $surface, false, $url );
			self::assertIsArray( $notice, $label );
			self::assertSame( $mode, $notice['mode'], $label );
			self::assertStringContainsString( $needle, $notice['message'], $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_and_portability_views_render_non_blocking_http_warnings_and_omit_under_https(): void {
		require_once __DIR__ . '/ProviderSettingsPresenterWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$GLOBALS['ran_booster_test_is_ssl']    = false;
		$GLOBALS['ran_booster_test_admin_url'] = 'http://example.test/wp-admin/';
		self::assert_contains_all( $this->render_provider_page( 'credentials', self::WEBHOOK_URL ), array( 'data-ran-booster-http-transport-notice="plain_http"', 'Add credential' ) );
		self::assert_contains_all( $this->render_portability_page(), array( 'data-ran-booster-http-transport-notice="plain_http"', 'Download Blueprint' ) );

		$combined = $this->render_provider_page( 'signing-secrets', self::HTTP_WEBHOOK_URL );
		self::assertSame( 1, substr_count( $combined, 'data-ran-booster-http-transport-notice="plain_http"' ) );
		self::assertSame( 1, substr_count( $combined, 'data-ran-booster-webhook-http-endpoint-notice' ) );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-http-endpoint-notice', $this->render_provider_page( 'overview', self::HTTP_WEBHOOK_URL, false, null, 'repo-1' ) );

		$GLOBALS['ran_booster_test_admin_url'] = 'https://example.test/wp-admin/';
		self::assertStringContainsString( 'data-ran-booster-http-transport-notice="reverse_proxy"', $this->render_provider_page( 'signing-secrets', self::WEBHOOK_URL ) );
		self::assertStringContainsString( 'data-ran-booster-http-transport-notice="reverse_proxy"', $this->render_portability_page() );

		$GLOBALS['ran_booster_test_is_ssl'] = true;
		self::assert_omits_all( $this->render_provider_page( 'signing-secrets', self::WEBHOOK_URL ), array( 'data-ran-booster-http-transport-notice', 'data-ran-booster-webhook-http-endpoint-notice' ) );
		self::assertStringNotContainsString( 'data-ran-booster-http-transport-notice', $this->render_portability_page() );
		self::assertStringContainsString( 'data-ran-booster-webhook-http-endpoint-notice', $this->render_provider_page( 'signing-secrets', self::HTTP_WEBHOOK_URL ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_all_provider_views_place_page_header_inside_section_before_notices_outside_cards_and_avoid_confirm_id_collision(): void {
		require_once __DIR__ . '/ProviderSettingsPresenterWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$GLOBALS['ran_booster_test_is_ssl']       = false;
		$GLOBALS['ran_booster_test_admin_url']    = 'http://example.test/wp-admin/';
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );

		$rotation = array( 'sections' => array( array_combine( array( 'message', 'repositories' ), array( 'Rotation pending.', array() ) ) ) );
		$repo_row = array_combine( array( 'repository', 'repository_id', 'source_key', 'has_branch_consumer', 'package_summaries', 'details' ), array( 'acme/example', 'repo-1', 'branch', true, array(), array() ) );
		$cases    = array(
			'overview'                 => array( 'overview', '', array() ),
			'credentials'              => array( 'credentials', '', array() ),
			'signing-secrets'          => array( 'signing-secrets', '', array() ),
			'repository-detail'        => array( 'overview', 'repo-1', array( $repo_row ) ),
			'repository-detail-absent' => array( 'overview', 'missing-repo', array() ),
		);

		foreach ( $cases as $label => [ $view, $repo_id, $rows ] ) {
			$html    = $this->render_provider_page( $view, self::HTTP_WEBHOOK_URL, requested_repository_id: $repo_id, data_overrides: array( 'provider_repositories' => array_combine( array( 'available', 'repositories' ), array( true, $rows ) ) ), view_overrides: array( 'webhook_rotation_notice' => $rotation ) );
			$section = strpos( $html, '<section class="ran-booster-page-shell ran-booster-provider' );
			$header  = strpos( $html, '<header class="ran-booster-identity-header' );
			$end     = strpos( $html, '</header>' );
			$rot_pos = strpos( $html, 'data-ran-booster-webhook-rotation-notice' );
			$http    = strpos( $html, 'data-ran-booster-http-transport-notice="plain_http"' );
			self::assertGreaterThan( $section, $header, $label );
			self::assertGreaterThan( $end, $rot_pos, $label );
			self::assertGreaterThan( $end, $http, $label );
			if ( in_array( $view, array( 'credentials', 'signing-secrets' ), true ) ) {
				$card = strpos( $html, 'data-ran-booster-card="provider"' );
				self::assertGreaterThan( $rot_pos, $card, $label );
				self::assertGreaterThan( $http, $card, $label );
			}
			if ( 'repository-detail-absent' === $label ) {
				self::assert_contains_all( $html, array( '>Repository unavailable</h2>', 'That managed repository is no longer available.' ) );
			}
		}

		$confirm_html = $this->render_provider_page(
			'overview',
			self::WEBHOOK_URL,
			requested_repository_id: 'repo-1',
			data_overrides: array( 'provider_repositories' => array_combine( array( 'available', 'repositories' ), array( true, array( $repo_row ) ) ) ),
			view_overrides: array(
				'webhook_management' => new class() {
					/** @return array<string, mixed> */
					public function confirm_remove_action(): array {
						return array_combine( array( 'kind', 'heading', 'descriptions', 'packages', 'can_confirm', 'confirm_label', 'cancel_url', 'form_action', 'nonce_action', 'hidden_fields' ), array( 'remove-webhook', 'Remove webhook?', array( 'Confirm.' ), array(), true, 'Remove', 'https://example.test/', 'https://example.test/', 'ran-booster-remove-webhook', array() ) );
					}
				},
			)
		);
		self::assertSame( 1, substr_count( $confirm_html, 'id="ran-booster-provider-heading"' ) );
		self::assertSame( 1, substr_count( $confirm_html, 'data-ran-booster-provider-profile-focus' ) );
		self::assertStringContainsString( '<h3 id="ran-booster-confirm-action-heading" class="ran-booster-dialog__title" data-ran-booster-provider-profile-focus tabindex="-1">Remove webhook?</h3>', $confirm_html );
	}

	/** @return iterable<string, array{bool, ?bool, string, bool}> */
	public static function http_site_url_link_cases(): iterable {
		yield 'single site authorized' => array( false, null, '<a href="https://example.test/wp-admin/options-general.php">HTTPS site URL</a>', true );
		yield 'multisite with manage_sites' => array( true, true, '<a href="https://example.test/wp-admin/network/site-info.php?id=7">HTTPS site URL</a>', true );
		yield 'multisite without manage_sites' => array( true, false, 'Use an HTTPS site URL so Git providers can deliver webhooks securely', false );
	}

	#[DataProvider( 'http_site_url_link_cases' )]
	public function test_provider_http_endpoint_notice_links_site_url_by_capability( bool $multisite, ?bool $manage_sites, string $expected_http, bool $expects_http_link ): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$GLOBALS['ran_booster_package_view_blog_id']   = 7;
		$GLOBALS['ran_booster_test_capabilities']      = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		) + ( null !== $manage_sites ? array( 'manage_sites' => $manage_sites ) : array() );
		try {
			$http_html = $this->render_provider_page( 'signing-secrets', self::HTTP_WEBHOOK_URL, false, null, '', false );
			self::assertStringContainsString( $expected_http, $http_html );
			self::assertSame( $expects_http_link, str_contains( $http_html, 'HTTPS site URL</a>' ) );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_package_view_blog_id'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_missing_repository_and_storage_error_links_gate_on_manage_options_and_escape_html(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$storage_messages = array_merge(
			array( 'Encrypted credential storage is unavailable. Open Secure credential storage to set it up or repair it.' ),
			array_map( SecretsStorageProvisioner::auto_provision_failure_message( ... ), array( 'wp_config_not_writable', 'wp_config_unavailable', 'storage_key_present_without_path', 'location_unavailable' ) )
		);
		foreach ( $storage_messages as $index => $storage_msg ) {
			self::assertLessThanOrEqual( 255, strlen( $storage_msg ), "message {$index}" );
			self::assertStringNotContainsString( '<', $storage_msg, "message {$index}" );
		}
		try {
			foreach ( array(
				'single site' => false,
				'multisite'   => true,
			) as $label => $multisite ) {
				$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
				$GLOBALS['ran_booster_test_capabilities']      = array( 'manage_options' => true );
				$prefix                                        = $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/';

				self::assertStringContainsString( '<a href="' . $prefix . 'admin.php?page=ran-booster&amp;tab=fixture&amp;panel=repositories">repository list</a>', $this->render_provider_page( 'overview', self::WEBHOOK_URL, false, null, 'missing-repo-id', false ), $label );
				foreach ( $storage_messages as $index => $storage_msg ) {
					$scoped = NonceField::scoped_error_notice_markup( 'ran-booster-access-profile-error', $storage_msg, null, null, ProviderProfileAdminController::storage_error_html( $storage_msg ) );
					self::assertStringContainsString( '<a href="' . $prefix . 'admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>', $scoped, "{$label} #{$index}" );
				}
			}

			$GLOBALS['ran_booster_package_view_multisite'] = false;
			$GLOBALS['ran_booster_test_capabilities']      = array( 'manage_options' => true );

			$modal_error = SecretsStorageProvisioner::auto_provision_failure_message( 'wp_config_not_writable' );
			$linked_text = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a> in Settings for manual setup instructions.';
			self::assert_contains_all( $this->render_provider_page( 'credentials', self::WEBHOOK_URL, false, null, '', false, $modal_error ), array( 'id="ran-booster-access-profile-error"', $linked_text ) );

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
			self::assert_contains_all( $render_notices( true, $native_notices ), array( $linked_text, '<a href="https://example.test/activity">Activity ID</a>: <code>abc</code>.' ) );
			self::assertStringNotContainsString( '<a ', $render_notices( false, array( $native_notices[0] ) ) );
			self::assertSame( '&lt;script&gt;Secure credential storage&lt;/script&gt;', ProviderProfileAdminController::storage_error_html( '<script>Secure credential storage</script>' ) );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			foreach ( $storage_messages as $index => $storage_msg ) {
				self::assertStringNotContainsString( '<a ', ProviderProfileAdminController::storage_error_html( $storage_msg ), "unprivileged #{$index}" );
			}
			self::assertStringNotContainsString( 'repository list</a>', $this->render_provider_page( 'overview', self::WEBHOOK_URL, false, null, 'missing-repo-id', false ) );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_invalid_constant_surfaces_safe_warning_in_provider_views_and_expiry_notice_without_blocking_saved_profiles(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Secrets/MaterialTagWordPressFunctions.php';

		$path             = $this->make_temp_dir( 'ran-booster-provider-invalid-const-' ) . '/secrets.json';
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
				[$code, $message] = false === $value
					? array( InvalidCredentialInput::INVALID_CONFIGURATION, $false_message )
					: array( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $expected_message );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe test copy screened by InvalidCredentialInput.
				throw new InvalidCredentialInput( $code, $message );
			}
		);
		$provider         = new class( new ProviderMetadata( ProviderCode::parse( 'fixture' ), 'Fixture', 'https://example.test/', 'Owner', new ProviderAdminMetadata( $credential_kinds, array() ) ), $policy ) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier {
			public function __construct( ProviderMetadata $metadata, private readonly ProviderCredentialPolicy $policy ) {
				parent::__construct( $metadata );
			}
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
		};

		try {
			$policies = new ProviderSecretPolicyCatalog();
			$registry = new ProviderRegistry( array( $provider ), $policies );
			$saved_id = SecretsFileTestFactory::create( $path, array(), $policies )->save_credential(
				'fixture',
				null,
				array(
					'label'         => 'Saved classic token',
					'kind'          => 'classic',
					'configuration' => array(),
					'self_destruct' => true,
					'destroy_on'    => '2099-12-28',
				),
				'fixture_saved_' . str_repeat( 'a', 32 ),
				true
			);
			$fg_token = 'fixture_secret_' . str_repeat( 'b', 40 );
			$secrets  = SecretsFileTestFactory::create( $path, array( 'RAN_BOOSTER_FIXTURE_TOKEN' => $fg_token ), $policies );

			$observations = new InMemoryCredentialExpiryObservationStore();
			$reminders    = new CredentialExpiryReminder( $registry, $secrets, $observations, static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2099-12-26T00:00:00Z' ) );
			self::assertSame( array( $saved_id ), array_column( $reminders->affected(), 'id' ) );
			self::assertTrue( ( new CredentialExpiryNotice( $reminders ) )->should_load_dismissal_script() );

			$presenter = $this->presenter_for( $registry, $secrets, $observations, $reminders );
			$built     = $presenter->build( 'fixture' );
			self::assertSame( $expected_message . ' ' . $remediation, $built['provider']['invalid_constant_notice'] ?? null );
			self::assertSame( array( $saved_id ), array_column( $built['credential_profiles'], 'id' ) );
			self::assertSame( array( $saved_id ), array_column( $presenter->build_package_form( 'fixture' )['providers'][0]['credential_profiles'] ?? array(), 'id' ) );

			$html = $this->render_provider_view( $built, $presenter, 'credentials', self::WEBHOOK_URL );
			self::assert_contains_all( $html, array( 'data-ran-booster-invalid-constant-notice', esc_html( $expected_message . ' ' . $remediation ), 'Saved classic token' ) );
			self::assertStringNotContainsString( $fg_token, $html );

			$unavailable_secrets   = new SecretsFile( '/nonexistent/ran-booster-store.json', array( 'RAN_BOOSTER_FIXTURE_TOKEN' => false ), $policies, availability: new SecretsRuntimeAvailability( false, false ) );
			$unavailable_presenter = $this->presenter_for( $registry, $unavailable_secrets );
			$unavailable_built     = $unavailable_presenter->build( 'fixture' );
			self::assertTrue( $unavailable_built['secrets_storage_unavailable'] );
			self::assertSame( $false_message . ' ' . $remediation, $unavailable_built['provider']['invalid_constant_notice'] ?? null );
			self::assert_contains_all( $this->render_provider_view( $unavailable_built, $unavailable_presenter, 'credentials', self::WEBHOOK_URL ), array( 'data-ran-booster-invalid-constant-notice', $false_message . ' ' . $remediation ) );
		} finally {
			InMemorySiteKeyStore::reset( $path );
		}
	}

	private function presenter( ?string $secrets_path, ?SecretsStorageProvisioner $provisioner = null ): ProviderSettingsPresenter {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$policies = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ) ), $policies );
		$secrets  = new SecretsFile( $secrets_path, array(), $policies, new InMemorySiteKeyStore( $secrets_path ?? 'storage-notice-unconfigured' ) );
		return $this->presenter_for( $registry, $secrets, provisioner: $provisioner );
	}

	private function presenter_for(
		ProviderRegistry $registry,
		SecretsFile $secrets,
		?InMemoryCredentialExpiryObservationStore $observations = null,
		?CredentialExpiryReminder $reminders = null,
		?SecretsStorageProvisioner $provisioner = null
	): ProviderSettingsPresenter {
		return new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader(), new InMemoryPublicRepositoryLookupProfileStore(), $observations ?? new InMemoryCredentialExpiryObservationStore(), $reminders, secrets_storage: $provisioner );
	}

	/**
	 * @param array{message: string, settings_url: string}|null $storage_manual_setup
	 * @param array<string, mixed>                              $data_overrides
	 * @param array<string, mixed>                              $view_overrides
	 */
	private function render_provider_page( string $provider_view, string $webhook_endpoint, bool $storage_setup_on_save = false, ?array $storage_manual_setup = null, string $requested_repository_id = '', ?bool $storage_unavailable_override = null, ?string $credential_form_error = null, array $data_overrides = array(), array $view_overrides = array(), string $template = 'provider.php' ): string {
		$presenter                     = $this->presenter( '/configured/ran-booster-store.json' );
		$data                          = $presenter->build( 'fixture' );
		$data['storage_setup_on_save'] = $storage_setup_on_save;
		$data['storage_manual_setup']  = $storage_manual_setup;
		if ( null !== $storage_unavailable_override ) {
			$data['secrets_storage_unavailable'] = $storage_unavailable_override;
		}
		if ( null !== $credential_form_error ) {
			$data['credential_form_error'] = $credential_form_error;
		}
		$data['provider']['capabilities']['webhooks'] = true;
		$data['provider']['webhook_scopes']           = array(
			array(
				'code'               => 'repository',
				'label'              => 'Repository',
				'requires_target'    => true,
				'target_label'       => 'Repository',
				'target_placeholder' => 'owner/repo',
				'description'        => '',
			),
		);
		return $this->render_provider_view( array_merge( $data, $data_overrides ), $presenter, $provider_view, $webhook_endpoint, $requested_repository_id, $view_overrides, $template );
	}

	/**
	 * @param array<string, mixed> $provider_data
	 * @param array<string, mixed> $overrides
	 */
	private function render_provider_view( array $provider_data, ProviderSettingsPresenter $presenter, string $provider_view, string $webhook_endpoint, string $requested_repository_id = '', array $overrides = array(), string $template = 'provider.php' ): string {
		$data = $provider_data + array(
			'provider_view'           => $provider_view,
			'provider_task'           => 'repositories',
			'requested_repository_id' => $requested_repository_id,
			'provider_list_state'     => array_fill_keys( array( 'search', 'kind', 'scope', 'status', 'orderby', 'order' ), '' ) + array(
				'paged'    => 1,
				'per_page' => 20,
			),
		);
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
			),
			$overrides
		);

		return ( static function ( array $template_vars ) use ( $template ): string {
			foreach ( $template_vars as $ran_var_name => $ran_var_value ) {
				${$ran_var_name} = $ran_var_value;
			}
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/' . $template;
			return (string) ob_get_clean();
		} )( $data );
	}

	private function render_portability_page(): string {
		$portability_export_rows = array(
			array(
				'name'       => 'Example Plugin',
				'identifier' => 'example/example.php',
				'type'       => 'plugin',
			),
		);
		$portability_review_rows = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability.php';
		return (string) ob_get_clean();
	}
}
