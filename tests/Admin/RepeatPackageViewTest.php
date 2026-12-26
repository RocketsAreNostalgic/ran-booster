<?php
/**
 * Security, escaping, URL-encoding, capability, nonce, snapshot, and fail-closed tests for Package views.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\ManagedRepository;

/**
 * Compact security and invariant coverage for package create, edit, index, and recovery views.
 *
 * @phpstan-import-type PackageCredential from ProviderSettingsPresenter
 * @phpstan-import-type PackageProviderSettings from ProviderSettingsPresenter
 */
final class RepeatPackageViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_dashboard_test_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_dashboard_test_multisite'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_reserved_characters_stay_inside_return_values_and_row_names_escape_html(): void {
		$search = 'Rock&provider=bb&page=other#frag+more';
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package                   = $this->package( $package_view );
			$package->name             = 'First <b>package</b>';
			$package_provider_settings = $this->provider_settings();
			$package_return_list       = array_combine( array( 's', 'provider' ), array( $search, 'gh' ) );
			$package_return_args       = array_combine( array( 'return_type', 'return_s', 'return_provider' ), array( $package_view->get_type(), $search, 'gh' ) );
			$messages                  = array();
			$tabs                      = array();
			$view                      = 'packages/edit';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/base.php';
			$html                   = (string) ob_get_clean();
			$packages               = array( $package );
			$package_providers      = $package_provider_settings['providers'];
			$package_extension_rows = array( $package->get_identifier() => array( 'badges' => array( array_combine( array( 'label', 'tone' ), array( 'Release & "review"', 'warning' ) ) ) ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$index = (string) ob_get_clean();
			self::assertStringNotContainsString( 'First <b>', $index );
			self::assertStringContainsString( 'First &lt;b&gt;package&lt;/b&gt;', $index );
			self::assertStringContainsString( 'Release &amp; &quot;review&quot;', $index );

			preg_match_all( '/(?:href|hx-post)="([^"]*(?:return_s|[&?]s)=([^"]*))"/', $html . $index, $matches );
			self::assertNotEmpty( $matches[1] );
			foreach ( $matches[1] as $attribute ) {
				$parts = wp_parse_url( html_entity_decode( $attribute, ENT_QUOTES, 'UTF-8' ) );
				self::assertIsArray( $parts );
				if ( str_ends_with( $parts['path'] ?? '', '/plugins.php' ) ) {
					continue;
				}
				$query = array();
				wp_parse_str( $parts['query'] ?? '', $query );
				self::assertSame( $search, $query['return_s'] ?? $query['s'] ?? null );
				self::assertNotSame( 'bb', $query['provider'] ?? null );
				self::assertArrayNotHasKey( 'fragment', $parts );
			}
		}
	}

	public function test_edit_wordpress_activation_links_enforce_nonces_capabilities_multisite_and_encoding(): void {
		$plugin_view  = PackagePagePresenter::plugin();
		$plugin       = $this->package( $plugin_view );
		$full_caps    = array_fill_keys( array( 'activate_plugins', 'activate_plugin', 'deactivate_plugin', 'manage_network_plugins', 'switch_themes', 'manage_network_themes' ), true );
		$plugin->name = 'Acme & Sons + More #1';
		$encoded      = rawurlencode( $plugin->name );

		$inactive = $this->render_edit( $plugin_view, $plugin, $full_caps );
		self::assertStringContainsString( 'action=activate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'activate-plugin_example/example.php' ) ) . '&amp;s=' . $encoded, $inactive );

		$active = $this->render_edit( $plugin_view, $plugin, $full_caps, false, array( 'example/example.php' ) );
		self::assertStringContainsString( 'action=deactivate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'deactivate-plugin_example/example.php' ) ) . '&amp;s=' . $encoded, $active );

		$no_cap = $this->render_edit( $plugin_view, $plugin, array( 'activate_plugins' => false ), false, array( 'example/example.php' ) );
		self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $no_cap );
		self::assertStringNotContainsString( 'Open WordPress Plugins', $no_cap );

		$no_meta = $this->render_edit( $plugin_view, $plugin, array_combine( array( 'activate_plugins', 'deactivate_plugin' ), array( true, false ) ), false, array( 'example/example.php' ) );
		self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $no_meta );

		$ms_plugin = $this->render_edit( $plugin_view, $plugin, array( 'manage_network_plugins' => false ), true );
		self::assertStringNotContainsString( '>Activate in WordPress</a>', $ms_plugin );
		self::assertStringNotContainsString( 'Open WordPress Plugins', $ms_plugin );

		$theme_view = PackagePagePresenter::theme();
		$ms_theme   = $this->render_edit( $theme_view, $this->package( $theme_view ), $full_caps, true );
		self::assertStringContainsString( 'network/themes.php?action=enable&amp;theme=example-theme&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'enable-theme_example-theme' ) ), $ms_theme );
		self::assertStringNotContainsString( 'action=enable&amp;stylesheet=', $ms_theme );
	}

	public function test_credential_choices_never_leak_unauthorized_profiles_or_public_lookup_id(): void {
		foreach ( array(
			'authority'             => array( true, null, array( '', 'credential_1', 'credential_2' ) ),
			'package-only, no own'  => array( false, null, array( '' ) ),
			'package-only, own'     => array( false, 'credential_2', array( '', 'credential_2' ) ),
			'package-only, own gap' => array( false, 'credential_2 ', array( '' ) ),
		) as $label => [ $authority, $own, $expected ] ) {
			$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'activate_plugins' ), array( true, $authority ) );
			$package_view                             = PackagePagePresenter::plugin();
			$package                                  = $this->package( $package_view );
			$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'provider-id', 'main', true, $own ) );
			$package_provider_settings = ProviderSettingsPresenter::package_choices(
				$this->provider_settings( array_combine( array( 'default_credential_id', 'credential_profiles', 'public_lookup' ), array( 'credential_1', array( $this->profile( 'credential_1' ), $this->profile( 'credential_2' ) ), self::json_row( '{"supports_default":true,"configured_id":"credential_1","configured_label":"Lookup","stale":false}' ) ) ) ),
				'gh',
				(string) $own
			);
			$_POST['ran_booster']      = array( 'public_lookup_profile_id' => 'credential_1' );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'public_lookup_profile_id', $html );

			$dom  = new \DOMDocument();
			$prev = libxml_use_internal_errors( true );
			$dom->loadHTML( $html );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			$found  = ( new \DOMXPath( $dom ) )->query( '//select[@id="ran-booster-credential-id"]/option' );
			$values = array();
			foreach ( false === $found ? array() : $found as $opt ) {
				$values[] = $opt instanceof \DOMElement ? $opt->getAttribute( 'value' ) : null;
			}
			self::assertSame( $expected, $values, $label );
		}
	}

	public function test_edit_snapshots_stay_authoritative_and_non_scalar_post_fails_safely(): void {
		$package_view              = PackagePagePresenter::plugin();
		$package                   = $this->package( $package_view );
		$package_provider_settings = $this->provider_settings();
		$submitted_package         = self::json_row( '{"provider":"bb","repository":"owner/attempted","branch":"attempted-branch","subdirectory":"attempted/path","provider_repository_id":"attempted-id","provider_repository_identity_source":"manual"}' );
		$_POST['ran_booster']      = $submitted_package;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit = (string) ob_get_clean();

		self::assertStringContainsString( 'name="ran_booster[expected_provider]" value="gh"', $edit );
		self::assertStringContainsString( 'name="ran_booster[expected_provider_repository_id]" value="provider-id"', $edit );
		self::assertStringContainsString( 'name="ran_booster[expected_repository]" value="owner/example"', $edit );
		self::assertStringContainsString( 'name="ran_booster[expected_branch]" value="main"', $edit );
		self::assertStringContainsString( 'name="ran_booster[expected_source_revision]" value="1"', $edit );
		self::assertStringContainsString( 'name="_wpnonce"', $edit );
		self::assertStringContainsString( 'name="_ran_booster_reinstall_nonce"', $edit );
		self::assertStringNotContainsString( 'owner/attempted', $edit );
		self::assertStringContainsString( 'name="_wpnonce" value="' . PackageAdminController::package_nonce_action( 'unlink-plugin', 'example/example.php' ) . '"', $edit );
		self::assertStringContainsString( 'name="_wpnonce" value="' . PackageAdminController::package_nonce_action( 'unlink-delete-plugin', 'example/example.php' ) . '"', $edit );
		self::assertSame( 2, substr_count( $edit, 'name="ran_booster[confirm_package_removal]" value="1" required' ) );

		$explicit_provider      = false;
		$open_repository_picker = false;
		$submitted_package      = self::json_row( '{"action":["install-plugin"],"credential_id":["cred-1"],"repository":["owner/repo"],"branch":["main"],"subdirectory":["sub"],"provider":["gh"],"provider_repository_id":["42"],"provider_repository_identity_source":["picker"]}' );
		$_POST['ran_booster']   = $submitted_package;
		foreach ( array( 'create', 'edit' ) as $view ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/' . $view . '.php';
			self::assertStringNotContainsString( 'value="Array"', (string) ob_get_clean(), $view );
		}
	}

	public function test_recovery_views_enforce_exact_nonces_escaping_and_fail_closed_states(): void {
		$package_view          = PackagePagePresenter::plugin();
		$recovery_identifier   = 'example/example.php';
		$recovery_name         = 'Example <package>';
		$recovery_reason       = 'A bounded <reason>.';
		$recovery_blocker      = null;
		$recovery_state        = 'damaged';
		$recovery_confirmation = self::json_row( '{"id":"42","package":"example/example.php","type":1,"source":"branch","adoption_token":"lifetime-token","digest":"record-digest","installed_digest":"installed-digest"}' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
		$damaged = (string) ob_get_clean();
		self::assertStringContainsString( 'Example &lt;package&gt;', $damaged );
		self::assertStringNotContainsString( '<package>', $damaged );
		self::assertStringContainsString( 'name="ran_booster[confirm_package_removal]" value="1" required', $damaged );
		self::assertStringContainsString( 'name="_wpnonce" value="' . PackageAdminController::recovery_action( 'plugin', $recovery_identifier, 'lifetime-token', 'record-digest', 'installed-digest' ) . '"', $damaged );

		$recovery_state        = 'unregistered';
		$recovery_confirmation = self::json_row( '{"id":"42","package":"example/example.php","type":1,"source":"release_asset","adoption_token":"lifetime-token","digest":"record-digest","folder_absent":true}' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
		$unreg = (string) ob_get_clean();
		self::assertStringContainsString( 'name="_wpnonce" value="' . PackageAdminController::unregistered_recovery_action( 'plugin', $recovery_identifier, 'lifetime-token', 'record-digest' ) . '"', $unreg );
		self::assertStringNotContainsString( 'installed_digest', $unreg );

		foreach ( array( 'healthy', 'blocked', 'unknown' ) as $recovery_state ) {
			$recovery_confirmation = null;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
			$safe = (string) ob_get_clean();
			self::assertStringNotContainsString( '<form', $safe, $recovery_state );
			if ( 'healthy' !== $recovery_state ) {
				self::assertStringContainsString( 'A bounded &lt;reason&gt;.', $safe, $recovery_state );
			}
		}

		$packages                 = array();
		$package_providers        = array();
		$package_list_unavailable = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$unavail = (string) ob_get_clean();
		self::assertStringNotContainsString( 'recovery=1', $unavail );
		self::assertStringNotContainsString( $recovery_identifier, $unavail );
	}

	/** @return array<string, array{'plugin'|'theme', string, string}> */
	public static function missing_update_cap_provider(): array {
		return array_combine( array( 'plugin', 'theme' ), array( array( 'plugin', 'my-plugin/my-plugin.php', 'update_plugins' ), array( 'theme', 'my-theme', 'update_themes' ) ) );
	}

	#[DataProvider( 'missing_update_cap_provider' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_create_view_gates_connect_and_paused_links_and_pins_older_commit_and_encoding( string $type, string $identifier, string $missing_cap ): void {
		$package_view              = 'theme' === $type ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
		$package_provider_settings = $this->provider_settings();
		$explicit_provider         = true;
		$open_repository_picker    = false;
		$connect_identifier        = $identifier;
		$connect_repository        = 'Owner/example';
		$connect_subdirectory      = 'packages/example';
		$choice                    = array_replace( self::json_row( '{"name":"Example","eligible":true,"reason":"","provider":"gh","repository":"Owner/example","suggest_provider":"","suggest_repository":"","working_copy":""}' ), array( 'identifier' => $identifier ) );
		$connect_choices           = array_combine( array( 'choices', 'managed' ), array( array( $choice ), array() ) );

		$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'install_' . $type . 's', $missing_cap ), array( false, true, false ) );
		$package_branch_paused                    = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$denied = (string) ob_get_clean();
		self::assertStringNotContainsString( 'id="ran-booster-connect"', $denied );
		self::assertStringNotContainsString( 'Owner/example', $denied );
		self::assertStringContainsString( 'Branch installs and connections are paused by a site setting.', $denied );

		$GLOBALS['ran_booster_test_capabilities']      = array_fill_keys( array( 'manage_options', 'install_' . $type . 's', $missing_cap ), true );
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$connect_identifier                            = "my-plugin/bad\xFF.php";
		$blocked_commit                                = str_repeat( 'a', 40 );
		PackagePagePresenter::record_connect_older( $type, $blocked_commit );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$checked = (string) ob_get_clean();
		self::assertStringContainsString( 'wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources', $checked );
		self::assertStringNotContainsString( 'return_connect=', $checked );
		self::assertStringNotContainsString( "\u{FFFD}", $checked );
		self::assertStringContainsString( 'name="ran_booster[connect_older_commit]" value="' . $blocked_commit . '"', $checked );
		self::assertStringContainsString( 'name="ran_booster[confirm_older]" value="1" required', $checked );

		if ( 'plugin' === $type ) {
			foreach ( array(
				'my-plugin/a&amp;b.php' => 'my-plugin/a&amp;amp;b.php',
				'my-plugin/a&b.php'     => 'my-plugin/a&amp;b.php',
			) as $raw => $encoded ) {
				$connect_identifier = $raw;
				$connect_choices    = array_combine( array( 'choices', 'managed' ), array( array( array_replace( $choice, array( 'identifier' => $raw ) ) ), array() ) );
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/create.php';
				self::assertMatchesRegularExpression( '/<option value="' . preg_quote( $encoded, '/' ) . '"[^>]* selected="selected">/', (string) ob_get_clean() );
			}
		}
	}

	/** @return array<string, mixed> */
	private static function json_row( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/**
	 * @param array<string, mixed> $provider_overrides
	 * @return PackageProviderSettings
	 */
	private function provider_settings( array $provider_overrides = array() ): array {
		$provider = array_replace( self::json_row( '{"code":"gh","label":"GitHub","owner_label":"Owner","repository_url_base":"https://github.com/","credentials_url":"admin.php?page=ran-booster&tab=gh&view=credentials","available":true,"browse":true,"credentialed_public_browse":false,"provider_default_public_lookup_profile":false,"deploy":true,"webhooks":true,"default_credential_id":"","credential_profiles":[],"public_lookup":null}' ), $provider_overrides );
		/** @var PackageProviderSettings $settings */
		$settings = array_combine( array( 'default_provider', 'providers' ), array( 'gh', array( $provider ) ) );
		return $settings;
	}

	/** @return PackageCredential */
	private function profile( string $id ): array {
		/** @var PackageCredential $profile */
		$profile = array_replace( self::json_row( '{"kind":"pat","kind_label":"Token","detail":"","source":"sidecar","configured":true}' ), array_combine( array( 'id', 'label' ), array( $id, $id ) ) );
		return $profile;
	}

	/**
	 * @param array<string, bool> $capabilities
	 * @param list<string>        $active
	 */
	private function render_edit( PackagePagePresenter $package_view, \RAN\Package $package, array $capabilities, bool $multisite = false, array $active = array() ): string {
		self::assertNotSame( '', $package_view->get_type() );
		self::assertNotSame( '', (string) $package->get_identifier() );
		$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
		$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
		$GLOBALS['ran_booster_bulk_active_plugins']      = $active;
		$GLOBALS['ran_booster_test_capabilities']        = $capabilities;
		$package_provider_settings                       = $this->provider_settings();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}

	private function package( PackagePagePresenter $package_view ): RepeatPackageViewPackage {
		$package = new RepeatPackageViewPackage( 'plugin' === $package_view->get_type() ? 'example/example.php' : 'example-theme' );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'provider-id', 'main' ) );
		return $package;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused package fake stays beside shared view coverage.
final class RepeatPackageViewPackage extends AbstractPackage {
	public string $name = 'Example package';

	public function __construct( private readonly string $identifier = '' ) {}
	public function get_identifier(): string {
		return $this->identifier;
	}
	protected function runtime_slug(): string {
		return 'example';
	}
}
