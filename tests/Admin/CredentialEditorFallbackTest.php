<?php
/**
 * Tests for no-JS credential editor fallback draft projection, return-target hygiene, and non-echo safety.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\{AdminTabRegistry, ProviderProfileAdminController, ProviderProfileListPresenter, ProviderSettingsPresenter};
use RAN\Booster;
use RAN\RepositoryProvider\Admin\{CredentialFieldMetadata, CredentialKindMetadata, ProviderAdminMetadata};
use RAN\RepositoryProvider\{ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog, RepositoryProvider};
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, Database, PluginRepository, ThemeRepository};
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Support\{CredentialUsageDatabase, DomXPathTrait, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};

/** Verifies allowlisted draft restoration, URL/return-target sanitization, capability gating, and secret non-echo. */
final class CredentialEditorFallbackTest extends TestCase {
	use DomXPathTrait;

	private const EMPTY_REQUEST = array(
		'id'                => '',
		'open'              => false,
		'require_secret'    => false,
		'return_page'       => '',
		'return_repository' => '',
		'return_connect'    => '',
		'return_relink'     => '',
	);

	private const VALID_DRAFT_POST = array(
		'action'   => 'save-access-profile',
		'provider' => 'fixture',
		'id'       => '',
		'label'    => 'Draft',
		'kind'     => 'token',
	);

	/** @var array<string, mixed>|null */
	private ?array $fixture_provider = null;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->reset_request_globals();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->reset_request_globals();
	}

	public function test_native_failure_restores_only_allowlisted_non_secret_fields(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['ran_booster']      = array_replace(
			self::VALID_DRAFT_POST,
			array(
				'label'         => 'Draft <b>label</b>',
				'expires_on'    => '2027-06-01',
				'self_destruct' => '1',
				'configuration' => array(
					'account' => 'Draft account',
					'other'   => 'DROP-ME',
					'nested'  => array( 'SECRET' ),
				),
				'secret'        => 'NEVER-REDISPLAY',
				'_wpnonce'      => 'DO-NOT-REUSE',
			)
		);
		$dashboard                 = $this->dashboard( 'ran_booster_credentials_error' );

		$request = $this->request( $dashboard );
		self::assertSame( array( 'open', 'draft', 'configuration', 'self_destruct', 'require_secret', 'return_page', 'return_repository', 'return_connect', 'return_relink', 'id', 'label', 'kind', 'expires_on' ), array_keys( $request ) );
		self::assertSame( array( 'account' => 'Draft account' ), $request['configuration'] );

		$html = $this->render( $this->project( $request ) );
		self::assertStringNotContainsString( 'NEVER-REDISPLAY', $html );
		self::assertStringNotContainsString( 'DO-NOT-REUSE', $html );
		self::assertStringNotContainsString( 'DROP-ME', $html );

		$xpath = self::dom_xpath( $html );
		self::assertSame( 'Draft account', $xpath->evaluate( 'string(//input[@name="ran_booster[configuration][account]"]/@value)' ) );
		self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[secret]"]/@value)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[self_destruct]"][@checked])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//input[@name="_wpnonce"])' ) );

		$dashboard->messages = array();
		$dashboard->add_message( 'Saved' );
		self::assertSame( self::EMPTY_REQUEST, $this->request( $dashboard ) );
	}

	/** @return array<string, array{array<string, mixed>, bool}> */
	public static function rejected_draft_requests(): array {
		return array(
			'wrong provider'   => array( array( 'provider' => 'other' ), false ),
			'array id'         => array( array( 'id' => array( 'bad' ) ), false ),
			'traversal id'     => array( array( 'id' => '../bad' ), false ),
			'different action' => array( array( 'action' => 'delete-access-profile' ), false ),
			'htmx request'     => array( array(), true ),
		);
	}

	/** @param array<string, mixed> $override */
	#[DataProvider( 'rejected_draft_requests' )]
	public function test_rejected_or_htmx_requests_do_not_project_native_drafts( array $override, bool $is_htmx ): void {
		$dashboard                 = $this->dashboard( 'ran_booster_credentials_error' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		if ( $is_htmx ) {
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
		}
		$_POST['ran_booster'] = array_replace( self::VALID_DRAFT_POST, $override );

		self::assertSame( self::EMPTY_REQUEST, $this->request( $dashboard ) );
	}

	public function test_malformed_draft_configuration_and_unknown_kind_are_sanitized(): void {
		$dashboard                             = $this->dashboard( 'ran_booster_credentials_error' );
		$_SERVER['REQUEST_METHOD']             = 'POST';
		$_POST['ran_booster']                  = self::VALID_DRAFT_POST;
		$_POST['ran_booster']['configuration'] = array( 'account' => array( 'NOT-A-STRING' ) );
		self::assertSame( array( 'account' => '' ), $this->request( $dashboard )['configuration'] );

		$_POST['ran_booster']['kind'] = 'unknown';
		self::assertSame( array(), $this->request( $dashboard )['configuration'] );
	}

	public function test_draft_url_sanitization_suppresses_userinfo_and_malformed_urls_while_preserving_percent_encoding(): void {
		$rejected_urls = array(
			'https://user:pass@git.example.test/api',
			'https:user:pass@git.example.test',
			'https:/user:pass@git.example.test',
			'https:\\\\user:pass@git.example.test',
			'https://token@git.example.test',
			'javascript:alert(1)',
		);
		$valid_percent = 'https://git.example.test/api/my%20org/v4';

		foreach ( $rejected_urls as $bad_url ) {
			self::assertSame( '', ProviderProfileAdminController::sanitize_draft_url_field( $bad_url ), $bad_url );
		}
		self::assertSame( $valid_percent, ProviderProfileAdminController::sanitize_draft_url_field( $valid_percent ) );

		$dashboard                 = $this->dashboard( 'ran_booster_credentials_error', include_url_field: true );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['view']              = 'credentials';

		foreach ( $rejected_urls as $bad_url ) {
			$_POST['ran_booster'] = array_replace(
				self::VALID_DRAFT_POST,
				array(
					'configuration' => array(
						'account'      => 'acme',
						'instance_url' => addslashes( $bad_url ),
					),
				)
			);
			$draft                = $this->request( $dashboard );
			self::assertSame( '', $draft['configuration']['instance_url'] ?? null, $bad_url );
			self::assertSame( 'acme', $draft['configuration']['account'] ?? null );
		}

		$_POST['ran_booster']['configuration']['instance_url'] = $valid_percent;
		self::assertSame( $valid_percent, $this->request( $dashboard )['configuration']['instance_url'] ?? null );
	}

	public function test_return_connect_and_relink_survive_projection_while_invalid_targets_drop(): void {
		$dashboard = $this->dashboard();

		$_GET    = array(
			'add_credential'    => '1',
			'return_page'       => 'ran-booster-plugins-create',
			'return_repository' => 'acme/private-plugin',
			'return_connect'    => 'acme-plugin/acme-plugin.php',
		);
		$request = $this->request( $dashboard );
		self::assertSame( 'acme-plugin/acme-plugin.php', $request['return_connect'] );
		self::assertSame( '', $request['return_relink'] );
		$xpath = $this->render_xpath( $request );
		self::assertSame( 'acme-plugin/acme-plugin.php', $xpath->evaluate( 'string(//input[@name="ran_booster[return_connect]"]/@value)' ) );
		self::assertStringContainsString( 'connect=acme-plugin%2Facme-plugin.php', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//a[normalize-space()="Cancel"]/@href)' ) );

		// Failed POST draft with relink takes precedence over connect.
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$dashboard->messages       = array( array( 'code' => 'ran_booster_credentials_error' ) );
		$_POST['ran_booster']      = array_replace(
			self::VALID_DRAFT_POST,
			array(
				'return_page'       => 'ran-booster-themes-create',
				'return_repository' => 'acme/private-theme',
				'return_relink'     => 'acme-theme',
				'return_connect'    => 'ignored-theme',
			)
		);
		$relink_request            = $this->request( $dashboard );
		self::assertSame( 'acme-theme', $relink_request['return_relink'] );
		self::assertSame( '', $relink_request['return_connect'] );

		// Path-traversal targets are dropped across GET and presenter projection.
		$this->reset_request_globals();
		$dashboard->messages = array();
		$_GET                = array(
			'add_credential' => '1',
			'return_page'    => 'ran-booster-plugins-create',
			'return_connect' => '../evil.php',
		);
		self::assertSame( '', $this->request( $dashboard )['return_connect'] );
		$invalid = $this->project(
			array(
				'open'           => true,
				'return_page'    => 'ran-booster-plugins-create',
				'return_connect' => '../evil.php',
				'return_relink'  => '../evil.php',
			)
		);
		self::assertSame( '', $invalid['return_connect'] );
		self::assertSame( '', $invalid['return_relink'] );
	}

	public function test_replace_credential_query_requires_secret_allowlists_return_page_and_gates_on_authority(): void {
		$dashboard = $this->dashboard();
		$_GET      = array(
			'replace_credential' => 'saved',
			'require_secret'     => '1',
			'return_page'        => 'ran-booster-plugins-create',
			'return_repository'  => 'acme/private-plugin',
		);

		$request = $this->request( $dashboard );
		self::assertSame( array( 'saved', false, true, 'ran-booster-plugins-create', 'acme/private-plugin' ), array( $request['id'], $request['open'], $request['require_secret'], $request['return_page'], $request['return_repository'] ) );

		$form = $this->project( $request );
		self::assertTrue( $form['open'] );
		self::assertTrue( $form['require_secret'] );
		self::assertSame( '', $form['expires_on'] );
		self::assertFalse( $form['self_destruct'] );
		$xpath = self::dom_xpath( $this->render( $form ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[secret]"][@required])' ) );
		self::assertSame( '1', $xpath->evaluate( 'string(//input[@name="ran_booster[require_secret]"]/@value)' ) );

		$retry_form = $this->project(
			array(
				'id'             => 'saved',
				'open'           => true,
				'draft'          => true,
				'require_secret' => true,
				'expires_on'     => '2028-06-30',
				'self_destruct'  => true,
			)
		);
		self::assertSame( array( true, '2028-06-30', true ), array( $retry_form['require_secret'], $retry_form['expires_on'], $retry_form['self_destruct'] ) );

		$_GET['return_page'] = 'ran-booster-untrusted';
		self::assertSame( '', $this->request( $dashboard )['return_page'] );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		self::assertFalse( $this->project( $request )['open'] );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function add_and_edit_requests(): array {
		return array(
			'add'  => array( array( 'open' => true ) ),
			'edit' => array( array( 'id' => 'saved' ) ),
		);
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'add_and_edit_requests' )]
	public function test_add_and_edit_forms_keep_nojs_contract_empty_secrets_and_error_region( array $request ): void {
		$xpath = $this->render_xpath( $request, 'Save failed', true );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"][@hidden])' ) );
		self::assertSame( '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@action)' ) );
		self::assertSame( '', $xpath->evaluate( 'string(//input[@id="ran-booster-access-secret"]/@value)' ) );
		self::assertSame( '', $xpath->evaluate( 'string(//input[@id="ran-booster-webhook-secret"]/@value)' ) );
		self::assertSame( isset( $request['id'] ) ? 0.0 : 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//input[@name="ran_booster[secret]"][@required])' ) );
		self::assertSame( $request['id'] ?? '', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//input[@name="ran_booster[id]"]/@value)' ) );
		self::assertSame( 'Save failed', trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-access-profile-error"])' ) ) );
		self::assertSame( 'ran-booster-access-profile-error', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@aria-describedby)' ) );
	}

	public function test_form_action_sanitizes_request_uri_and_refuses_uneditable_or_missing_profiles(): void {
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials&edit_credential=saved#ran-booster-credential-editor';
		self::assertSame( '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials&edit_credential=saved', $this->render_xpath( array( 'id' => 'saved' ) )->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@action)' ) );

		$_SERVER['REQUEST_URI'] = '//evil.test/steal';
		self::assertSame( '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials', $this->render_xpath( array( 'open' => true ) )->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@action)' ) );

		foreach ( array( 'immutable', 'missing' ) as $id ) {
			self::assertFalse(
				$this->project(
					array(
						'id'   => $id,
						'open' => true,
					)
				)['open']
			);
		}
	}

	private function reset_request_globals(): void {
		$_GET                   = array();
		$_POST                  = array();
		$this->fixture_provider = null;
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'], $_SERVER['REQUEST_URI'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	private function dashboard( ?string $error_code = null, bool $include_url_field = false ): RoutingDashboard {
		$code   = ProviderCode::parse( 'fixture' );
		$policy = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturn( $code );
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class ) );
		$provider->method( 'get_credential_policy' )->willReturn( $policy );
		$token_fields = array( new CredentialFieldMetadata( 'account', 'Account', 'text', true ) );
		if ( $include_url_field ) {
			$token_fields[] = new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', false, 'https://git.example', 'API base URL.', true );
		}
		$kinds = array(
			new CredentialKindMetadata( 'token', 'Token', 'Secret', '', $token_fields ),
			new CredentialKindMetadata( 'second', 'Second', 'Secret', '', array( new CredentialFieldMetadata( 'other', 'Account', 'email', true ) ) ),
		);
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( $code, 'Fixture', 'https://fixture.test/', 'Owner', admin: new ProviderAdminMetadata( $kinds, array() ) ) );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$providers = new ProviderRegistry( array( $provider ) );
		$policies  = new ProviderSecretPolicyCatalog();
		$policies->register( $code, $policy, null );
		$secrets   = new SecretsFile( '/path/that/does/not/exist.php', array(), $policies, new InMemorySiteKeyStore( '/path/that/does/not/exist.php' ) );
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$settings  = new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore(), null, $plugins, $themes );
		$dashboard = new RoutingDashboard( new Database(), $plugins, new Booster(), $themes, $settings, new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ), new AdminTabRegistry( $providers ) );
		if ( null !== $error_code ) {
			$dashboard->messages = array(
				array(
					'type' => 'error',
					'code' => $error_code,
				),
			);
		}
		return $dashboard;
	}

	/**
	 * @phpstan-impure
	 * @return array<string, mixed>
	 */
	private function request( RoutingDashboard $dashboard ): array {
		$data = $dashboard->get_index( 'fixture' )['data'];
		self::assertIsArray( $data['credential_form_request'] ?? null );
		return $data['credential_form_request'];
	}

	/** @return array<string, mixed> */
	private function provider(): array {
		if ( null === $this->fixture_provider ) {
			$provider = $this->dashboard()->get_index( 'fixture' )['data']['provider'] ?? null;
			self::assertIsArray( $provider );
			$this->fixture_provider = $provider;
		}
		return $this->fixture_provider;
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array<string, mixed>
	 */
	private function project( array $request ): array {
		$rows = array(
			array(
				'id'                  => 'saved',
				'label'               => 'Stored label',
				'kind'                => 'token',
				'configuration'       => array( 'account' => 'Stored account' ),
				'editable'            => true,
				'provider_expires_on' => '2027-07-01',
				'expiry'              => array( 'manual_expires_on' => '2027-06-01' ),
			),
			array(
				'id'       => 'immutable',
				'editable' => false,
			),
		);
		return ( new ProviderProfileListPresenter() )->credential_form( $this->provider(), $rows, $request );
	}

	/** @param array<string, mixed> $credential_form */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Included view reads local template bindings.
	private function render( array $credential_form, ?string $credential_form_error = null, bool $has_webhook_settings = false ): string {
		$provider                   = $this->provider();
		$has_credential_settings    = true;
		$provider['webhook_scopes'] = array();
		$webhook_profiles           = array();
		$credentials_url            = '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		return (string) ob_get_clean();
	}

	/** @param array<string, mixed> $request */
	private function render_xpath( array $request, ?string $error = null, bool $has_webhook_settings = false ): DOMXPath {
		return self::dom_xpath( $this->render( $this->project( $request ), $error, $has_webhook_settings ) );
	}
}
