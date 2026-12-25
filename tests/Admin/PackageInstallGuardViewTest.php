<?php
/**
 * Install/edit guard, capability, provider trust-notice, URL-escaping, and recovery wording view tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\ManagedRepository;

/**
 * Guards for create/edit capability isolation, provider trust notices, wrong-action disabling, URL escaping, and recovery copy.
 *
 * @phpstan-import-type PackageProviderSettings from ProviderSettingsPresenter
 */
final class PackageInstallGuardViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_dashboard_test_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_POST = array();
		PackagePagePresenter::record_install_lookup_result( 'plugin', null );
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_dashboard_test_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	/** @return array<string, array{'plugin'|'theme', string, string, string, string}> */
	public static function connect_capability_provider(): array {
		return array(
			'plugin' => array( 'plugin', 'my-plugin/my-plugin.php', 'install_plugins', 'update_plugins', 'update_themes' ),
			'theme'  => array( 'theme', 'my-theme', 'install_themes', 'update_themes', 'update_plugins' ),
		);
	}

	#[DataProvider( 'connect_capability_provider' )]
	public function test_create_connect_requires_type_specific_update_capability_when_manage_options_is_granted( string $type, string $identifier, string $install_cap, string $update_cap, string $other_update_cap ): void {
		$package_view              = 'theme' === $type ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
		$package_provider_settings = $this->provider_settings();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$connect_identifier        = $identifier;
		$choice                    = array_replace( self::json_row( '{"name":"Example","eligible":true,"reason":"","provider":"gh","repository":"Owner/example","suggest_provider":"","suggest_repository":"","working_copy":""}' ), array( 'identifier' => $identifier ) );
		$connect_choices           = array_combine( array( 'choices', 'managed' ), array( array( $choice ), array() ) );

		// Grant manage_options, install_*, and the OTHER package type's update_* cap, but deny ONLY this type's update_* cap.
		$GLOBALS['ran_booster_test_capabilities'] = array_combine(
			array( 'manage_options', $install_cap, $update_cap, $other_update_cap ),
			array( true, true, false, true )
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$denied = (string) ob_get_clean();
		self::assertStringNotContainsString( 'id="ran-booster-connect"', $denied );

		$GLOBALS['ran_booster_test_capabilities'][ $update_cap ] = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$allowed = (string) ob_get_clean();
		self::assertStringContainsString( 'id="ran-booster-connect"', $allowed );
	}

	/** @return array<string, array{'plugin'|'theme', string, string, string}> */
	public static function wporg_connect_view_provider(): array {
		return array(
			'plugin' => array( 'plugin', 'akismet/akismet.php', 'akismet-wc/akismet.php', 'Akismet' ),
			'theme'  => array( 'theme', 'twentytwentyfive', 'twentytwentyfive-wc', 'Twenty Twenty-Five' ),
		);
	}

	#[DataProvider( 'wporg_connect_view_provider' )]
	public function test_wordpress_org_connect_renders_clean_option_text_warnings_no_js_fallback_and_reasons( string $type, string $id, string $wc_id, string $name ): void {
		$package_view              = 'theme' === $type ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
		$package_provider_settings = $this->provider_settings();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$base_choice               = self::json_row( '{"eligible":true,"reason":"","provider":"","repository":"","suggest_provider":"","suggest_repository":"","working_copy":"","wordpress_org":false}' );
		$connect_choices           = array_combine(
			array( 'choices', 'managed' ),
			array(
				array(
					array_replace( $base_choice, array_combine( array( 'identifier', 'name', 'wordpress_org' ), array( $id, $name, true ) ) ),
					array_replace( $base_choice, array_combine( array( 'identifier', 'name', 'working_copy', 'wordpress_org' ), array( $wc_id, $name . ' WC', '.git', true ) ) ),
					array_replace( $base_choice, array_combine( array( 'identifier', 'name', 'eligible', 'reason' ), array( 'paused-wporg', 'Paused Directory Package', false, 'wordpress_org' ) ) ),
					array_replace( $base_choice, array_combine( array( 'identifier', 'name', 'eligible', 'reason' ), array( 'rival-pkg', 'Rival Updater Package', false, 'external_updater' ) ) ),
				),
				array(),
			)
		);
		$expected_base             = 'theme' === $type
			? 'Connect this theme on Branch. Releases can’t connect a WordPress.org theme. WordPress.org updates pause while Booster manages it. If you stop managing it or deactivate Booster, Booster stops pausing them — if the installed package is still eligible on WordPress.org, updates can return and replace the branch copy.'
			: 'Connect this plugin on Branch. Releases can’t connect a WordPress.org plugin. WordPress.org updates pause while Booster manages it. If you stop managing it or deactivate Booster, Booster stops pausing them — if the installed package is still eligible on WordPress.org, updates can return and replace the branch copy.';
		$expected_exec             = 'theme' === $type ? 'If the theme is active, replacing its files runs the branch code immediately.' : 'If the plugin is active, replacing its files runs the branch code immediately.';

		// 1. Initial render: clean <option> text, hidden dynamic warning, visible <noscript> fallback, explicit disabled reasons.
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$initial = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<option value="' . preg_quote( $id, '/' ) . '"[^>]* data-wordpress-org="1"[^>]*>' . preg_quote( $name, '/' ) . '<\/option>/', $initial );
		self::assertMatchesRegularExpression( '/id="ran-booster-connect-wordpress-org"[^>]*data-ran-booster-connect-wordpress-org-notice[^>]*hidden/', $initial );
		self::assertStringContainsString( $expected_base, $initial );
		self::assertStringContainsString( $expected_exec, $initial );
		self::assertStringContainsString( 'tab=documentation#ran-booster-connecting-packages">Learn more about connecting packages.</a>', $initial );
		self::assertStringContainsString( '<noscript>', $initial );
		self::assertStringContainsString( 'data-ran-booster-connect-wordpress-org-no-js-notice', $initial );
		self::assertStringNotContainsString( 'role="alert"', substr( $initial, (int) strpos( $initial, 'id="ran-booster-connect-wordpress-org"' ), 300 ) );
		self::assertStringContainsString( '<option value="" disabled>Paused Directory Package (Updated by WordPress.org)</option>', $initial );
		self::assertStringContainsString( '<option value="" disabled>Rival Updater Package (Gets updates another way)</option>', $initial );

		// 2. No-JS retry: normal WP.org shows dynamic warning + exec sentence; working copy hides exec sentence; both omit <noscript> duplicate.
		foreach ( array( array( $id, $name, false ), array( $wc_id, $name . ' WC', true ) ) as [ $selected_id, $selected_name, $exec_hidden ] ) {
			$_POST = array( 'ran_booster' => array_combine( array( 'action', 'connect', 'provider', 'repository' ), array( $package_view->get_action( 'install' ), $selected_id, 'gh', 'owner/repo' ) ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$retry = (string) ob_get_clean();
			self::assertMatchesRegularExpression( '/<option value="' . preg_quote( $selected_id, '/' ) . '"[^>]* data-wordpress-org="1"[^>]* selected="selected">' . preg_quote( $selected_name, '/' ) . '<\/option>/', $retry );
			self::assertMatchesRegularExpression( '/id="ran-booster-connect-wordpress-org"(?![^>]*\bhidden\b)[^>]*data-ran-booster-connect-wordpress-org-notice/', $retry );
			self::assertSame( $exec_hidden, preg_match( '/<span data-ran-booster-connect-wordpress-org-exec hidden>/', $retry ) === 1 );
			self::assertStringNotContainsString( 'data-ran-booster-connect-wordpress-org-no-js-notice', $retry );
		}
	}

	public function test_third_party_provider_trust_notice_renders_visibly_hidden_when_mixed_and_omitted_on_edit(): void {
		$third_party = self::provider_choice(
			array(
				'code'         => 'alt',
				'label'        => 'AltGit',
				'trust_notice' => 'Third-party <provider> warning.',
			)
		);
		$bundled     = self::provider_choice();

		$visible = $this->render_create(
			array(
				'package_provider_settings' => $this->provider_settings( array( $third_party ), 'alt' ),
			)
		);
		self::assertStringContainsString( 'data-ran-booster-provider-trust-notice', $visible );
		self::assertStringContainsString( 'Third-party &lt;provider&gt; warning.', $visible );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice hidden', $visible );

		$mixed = $this->render_create(
			array(
				'package_provider_settings' => $this->provider_settings( array( $bundled, $third_party ), 'gh' ),
			)
		);
		self::assertStringContainsString( 'data-ran-booster-provider-trust-notice hidden', $mixed );

		$only_bundled = $this->render_create(
			array(
				'package_provider_settings' => $this->provider_settings( array( $bundled ), 'gh' ),
			)
		);
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $only_bundled );

		// Edit mode locks provider and never prints the install-time trust notice.
		$package_view = PackagePagePresenter::plugin();
		$package      = new PackageInstallGuardFakePackage( 'example/example.php' );
		$package->set_repository( new ManagedRepository( 'alt', 'owner/example', 'repo-1', 'main' ) );
		$package_provider_settings = $this->provider_settings( array( $third_party ), 'alt' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $edit );
		self::assertMatchesRegularExpression( '/<select id="ran-booster-provider" name="ran_booster\[provider\]" aria-describedby="ran-booster-repository-fixed-description"\s+disabled="disabled">/', $edit );
	}

	public function test_install_disables_wrong_actions_for_managed_match_blocking_error_and_missing_repository(): void {
		$managed_choices = self::json_row( '{"choices":[{"identifier":"installed/installed.php","name":"Installed Plugin","eligible":true,"reason":"","provider":"gh","repository":"owner/installed","suggest_provider":"","suggest_repository":"","working_copy":""}],"managed":[{"provider":"gh","repository_id":"repo-7","subdirectory":"sub","name":"Wrong ID","url":"https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=wrong-id"},{"provider":"bb","repository_id":"repo-42","subdirectory":"sub","name":"Wrong Provider","url":"https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=wrong-provider"},{"provider":"gh","repository_id":"repo-42","subdirectory":"sub","name":"Managed Plugin","url":"https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=managed%2Fmanaged.php"}]}' );
		$found_lookup    = self::json_row( '{"mode":"lookup","success":true,"data":{"repository":{"provider":"gh","provider_repository_id":"repo-42","locator":"owner/managed","default_branch":"main"}}}' );

		$matched = $this->render_create( array_combine( array( 'connect_choices', 'install_lookup_result', 'subdirectory_value' ), array( $managed_choices, $found_lookup, '/sub/' ) ) );
		self::assertStringContainsString( 'data-ran-booster-managed-match-link', $matched );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=managed%2Fmanaged.php"', $matched );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="primary"[^>]* hidden [^>]*disabled/', $matched );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="another"[^>]* hidden [^>]*disabled/', $matched );

		// Unmanaged lookup matching a single eligible installed plugin pivots to Connect.
		$installed_lookup = self::json_row( '{"mode":"lookup","success":true,"data":{"repository":{"provider":"gh","provider_repository_id":"repo-99","locator":"owner/installed","default_branch":"main"}}}' );
		$pivoted          = $this->render_create( array_combine( array( 'connect_choices', 'install_lookup_result' ), array( $managed_choices, $installed_lookup ) ) );
		self::assertStringContainsString( 'data-ran-booster-auto-selected-connect', $pivoted );
		self::assertStringNotContainsString( 'data-ran-booster-managed-match-link', $pivoted );

		// Different subdirectory does not match and enables install buttons.
		$ready = $this->render_create( array_combine( array( 'connect_choices', 'install_lookup_result', 'subdirectory_value' ), array( $managed_choices, $found_lookup, 'other' ) ) );
		self::assertStringNotContainsString( 'data-ran-booster-managed-match-link', $ready );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="primary"(?![^>]*disabled)[^>]*>/', $ready );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="another"(?![^>]*disabled)[^>]*>/', $ready );

		// Missing repository disables both primary and "Install and add another".
		$missing = $this->render_create();
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="primary"[^>]*disabled/', $missing );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="another"[^>]*disabled/', $missing );

		// Blocking lookup error disables primary, "Install and add another", and post-install "Install another" even when subdirectory error keeps repository_found true.
		$blocking_error = self::json_row( '{"success":false,"data":{"field":"repository","message":"Repository lookup failed."}}' );
		$blocked        = $this->render_create( array_combine( array( 'install_lookup_result', 'install_subdirectory_error' ), array( $blocking_error, 'Subdirectory error.' ) ) );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="primary"[^>]*disabled/', $blocked );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="another"[^>]*disabled/', $blocked );

		$post_blocked = $this->render_create( array_combine( array( 'managed_package_identifier', 'package_return_args', 'install_lookup_result', 'install_subdirectory_error' ), array( 'example/example.php', array( 'view' => 'all' ), $blocking_error, 'Subdirectory error.' ) ) );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=example/example.php&amp;view=all"', $post_blocked );
		self::assertMatchesRegularExpression( '/name="ran_booster\[install_another\]" value="1"\s+disabled/', $post_blocked );

		$post_missing = $this->render_create( array( 'managed_package_identifier' => 'example/example.php' ) );
		self::assertMatchesRegularExpression( '/name="ran_booster\[install_another\]" value="1"\s+disabled/', $post_missing );

		$post_ready = $this->render_create( array_combine( array( 'managed_package_identifier', 'install_lookup_result' ), array( 'example/example.php', $found_lookup ) ) );
		self::assertMatchesRegularExpression( '/name="ran_booster\[install_another\]" value="1" >Install another plugin<\/button>/', $post_ready );
	}

	public function test_url_escaping_and_recovery_and_unavailable_list_wording_contracts(): void {
		$package_view = PackagePagePresenter::plugin();
		$package      = new PackageInstallGuardFakePackage( 'example/example.php' );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repo-1', 'main' ) );
		$package_return_args = array( 'view' => 'branch' );

		// Edit normal save-card install-another URL and source-choices navigation link escaping.
		$package_provider_settings = $this->provider_settings();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit_normal = (string) ob_get_clean();
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;provider=gh&amp;open_picker=1&amp;view=branch"', $edit_normal );

		$package_source_mode    = 'edit';
		$package_source_view    = 'branch';
		$package_current_source = 'branch';
		$package_source_choices = array(
			'branch'        => self::json_row( '{"heading":"Branch","description":"Branch updates","url":"https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&source=branch","disabled":false,"client_hydratable":false}' ),
			'release_asset' => self::json_row( '{"heading":"Releases","description":"Release updates","url":"https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&source=release_asset","disabled":false,"client_hydratable":false}' ),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
		$source_nav = (string) ob_get_clean();
		self::assertStringContainsString( 'href="/wp-admin/admin.php?page=ran-booster-plugins&amp;package=example%2Fexample.php&amp;source=release_asset&amp;view=branch#ran-booster-advanced-source-settings"', $source_nav );
		self::assertStringContainsString( 'hx-get="/wp-admin/admin.php?page=ran-booster-plugins&amp;package=example%2Fexample.php&amp;source=release_asset&amp;view=branch"', $source_nav );

		// Edit unavailable-source branch also escapes install-another URL.
		$package_source = array( 'unavailable' => true );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit_unavail = (string) ob_get_clean();
		unset( $package_source );
		self::assertStringContainsString( 'Update source unavailable', $edit_unavail );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;provider=gh&amp;open_picker=1&amp;view=branch"', $edit_unavail );

		// Index row edit URL escaping + unavailable vs filtered-empty wording.
		$packages                 = array( $package );
		$package_providers        = $this->provider_settings()['providers'];
		$package_list_unavailable = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$index_with_row = (string) ob_get_clean();
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=example%2Fexample.php&amp;view=branch"', $index_with_row );

		$packages                 = array();
		$package_list_unavailable = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		self::assertStringContainsString( 'Package settings could not be loaded. Review the notice above.', (string) ob_get_clean() );

		$package_list_unavailable = false;
		$package_list_total       = 1;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		self::assertStringContainsString( 'No managed plugins match the current filters.', (string) ob_get_clean() );

		// Recovery folder on disk vs absent wording.
		$recovery_identifier = 'example/example.php';
		$recovery_name       = 'Example';
		$recovery_reason     = 'Not registered.';
		$recovery_blocker    = null;
		$recovery_state      = 'unregistered';
		foreach ( array(
			array( true, 'Its folder is not on disk.' ),
			array( false, 'Its folder is still on disk.' ),
		) as [ $absent, $expected_copy ] ) {
			$recovery_confirmation = array_replace(
				self::json_row( '{"id":"42","package":"example/example.php","type":1,"source":"release_asset","adoption_token":"lifetime-token","digest":"record-digest"}' ),
				array( 'folder_absent' => $absent )
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
			self::assertStringContainsString( $expected_copy, (string) ob_get_clean() );
		}
	}

	/** @param array<string, mixed> $overrides */
	private function render_create( array $overrides = array() ): string {
		$package_view               = PackagePagePresenter::plugin();
		$package_provider_settings  = $overrides['package_provider_settings'] ?? $this->provider_settings();
		$explicit_provider          = false;
		$open_repository_picker     = false;
		$connect_choices            = $overrides['connect_choices'] ?? null;
		$managed_package_identifier = $overrides['managed_package_identifier'] ?? '';
		$package_return_args        = $overrides['package_return_args'] ?? array();
		$lookup_result              = is_array( $overrides['install_lookup_result'] ?? null ) ? $overrides['install_lookup_result'] : null;
		PackagePagePresenter::record_install_lookup_result( 'plugin', $lookup_result );
		PackagePagePresenter::record_install_subdirectory_error( 'plugin', is_string( $overrides['install_subdirectory_error'] ?? null ) ? $overrides['install_subdirectory_error'] : null );
		$_POST = isset( $overrides['subdirectory_value'] ) ? array( 'ran_booster' => array( 'subdirectory' => $overrides['subdirectory_value'] ) ) : array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$_POST = array();
		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private static function json_row( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function provider_choice( array $overrides = array() ): array {
		return array_replace(
			self::json_row( '{"code":"gh","label":"GitHub","owner_label":"Owner","repository_url_base":"https://github.com/","credentials_url":"admin.php?page=ran-booster&tab=gh&view=credentials","available":true,"browse":true,"credentialed_public_browse":false,"provider_default_public_lookup_profile":false,"deploy":true,"webhooks":true,"default_credential_id":"","credential_profiles":[],"public_lookup":null}' ),
			$overrides
		);
	}

	/**
	 * @param list<array<string, mixed>>|null $providers
	 * @return PackageProviderSettings
	 */
	private function provider_settings( ?array $providers = null, string $default_provider = 'gh' ): array {
		/** @var PackageProviderSettings $settings */
		$settings = array_combine( array( 'default_provider', 'providers' ), array( $default_provider, $providers ?? array( self::provider_choice() ) ) );
		return $settings;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused package fake stays beside install-guard view coverage.
final class PackageInstallGuardFakePackage extends AbstractPackage {
	public string $name = 'Example package';

	public function __construct( private readonly string $identifier = '' ) {}
	public function get_identifier(): string {
		return $this->identifier;
	}
	protected function runtime_slug(): string {
		return 'example';
	}
}
