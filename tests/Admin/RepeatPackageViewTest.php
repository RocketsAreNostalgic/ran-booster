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

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\ManagedRepository;
use RAN\Tests\Support\DomXPathTrait;

/**
 * Compact security and invariant coverage for package create, edit, index, and recovery views.
 *
 * @phpstan-import-type PackageCredential from ProviderSettingsPresenter
 * @phpstan-import-type PackageProviderSettings from ProviderSettingsPresenter
 */
final class RepeatPackageViewTest extends TestCase {
	use DomXPathTrait;

	#[Before]
	#[After]
	protected function reset_globals(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_dashboard_test_multisite'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_bulk_active_plugins'] );
	}

	public function test_reserved_characters_stay_inside_return_values_and_row_names_escape_html(): void {
		$search = 'Rock&provider=bb&page=other#frag+more';
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package     = $this->package( $package_view, 'First <b>package</b>' );
			$settings    = $this->provider_settings();
			$return_list = array_combine( array( 's', 'provider' ), array( $search, 'gh' ) );
			$return_args = array_combine( array( 'return_type', 'return_s', 'return_provider' ), array( $package_view->get_type(), $search, 'gh' ) );
			$html        = $this->render_base( 'packages/edit', $package_view, $package, $settings, $return_list, $return_args );
			$index       = $this->render_index( $package_view, array( $package ), $settings['providers'], array( $package->get_identifier() => array( 'badges' => array( array_combine( array( 'label', 'tone' ), array( 'Release & "review"', 'warning' ) ) ) ) ), $return_args );
			self::assert_html_markers( $index, array( 'First &lt;b&gt;package&lt;/b&gt;', 'Release &amp; &quot;review&quot;' ), array( 'First <b>' ) );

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
		$plugin_view = PackagePagePresenter::plugin();
		$theme_view  = PackagePagePresenter::theme();
		$plugin      = $this->package( $plugin_view, 'Acme & Sons + More #1' );
		$full_caps   = array_fill_keys( array( 'activate_plugins', 'activate_plugin', 'deactivate_plugin', 'manage_network_plugins', 'switch_themes', 'manage_network_themes' ), true );
		$encoded     = rawurlencode( $plugin->get_display_name() );

		foreach ( array(
			array( $plugin_view, $plugin, $full_caps, false, array(), array( 'action=activate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'activate-plugin_example/example.php' ) ) . '&amp;s=' . $encoded ), array() ),
			array( $plugin_view, $plugin, $full_caps, false, array( 'example/example.php' ), array( 'action=deactivate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'deactivate-plugin_example/example.php' ) ) . '&amp;s=' . $encoded ), array() ),
			array( $plugin_view, $plugin, array( 'activate_plugins' => false ), false, array( 'example/example.php' ), array(), array( '>Deactivate in WordPress</a>', 'Open WordPress Plugins' ) ),
			array( $plugin_view, $plugin, array_combine( array( 'activate_plugins', 'deactivate_plugin' ), array( true, false ) ), false, array( 'example/example.php' ), array(), array( '>Deactivate in WordPress</a>' ) ),
			array( $plugin_view, $plugin, array( 'manage_network_plugins' => false ), true, array(), array(), array( '>Activate in WordPress</a>', 'Open WordPress Plugins' ) ),
			array( $theme_view, $this->package( $theme_view ), $full_caps, true, array(), array( 'network/themes.php?action=enable&amp;theme=example-theme&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'enable-theme_example-theme' ) ) ), array( 'action=enable&amp;stylesheet=' ) ),
		) as [ $view, $pkg, $caps, $multisite, $active, $contains, $omits ] ) {
			$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
			$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
			$GLOBALS['ran_booster_bulk_active_plugins']      = $active;
			$GLOBALS['ran_booster_test_capabilities']        = $caps;
			self::assert_html_markers( $this->render_edit( $view, $pkg ), $contains, $omits );
		}
	}

	public function test_credential_choices_never_leak_unauthorized_profiles_or_public_lookup_id(): void {
		$package_view = PackagePagePresenter::plugin();
		$base         = $this->provider_settings( array_combine( array( 'default_credential_id', 'credential_profiles', 'public_lookup' ), array( 'credential_1', array( $this->profile( 'credential_1' ), $this->profile( 'credential_2' ) ), self::json_row( '{"supports_default":true,"configured_id":"credential_1","configured_label":"Lookup","stale":false}' ) ) ) );
		foreach ( array(
			'authority'             => array( true, null, array( '', 'credential_1', 'credential_2' ) ),
			'package-only, no own'  => array( false, null, array( '' ) ),
			'package-only, own'     => array( false, 'credential_2', array( '', 'credential_2' ) ),
			'package-only, own gap' => array( false, 'credential_2 ', array( '' ) ),
		) as $label => [ $authority, $own, $expected ] ) {
			$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'activate_plugins' ), array( true, $authority ) );
			$package                                  = $this->package( $package_view, 'Example package', new ManagedRepository( 'gh', 'owner/example', 'provider-id', 'main', true, $own ) );
			$_POST['ran_booster']                     = array( 'public_lookup_profile_id' => 'credential_1' );
			$html                                     = $this->render_edit( $package_view, $package, ProviderSettingsPresenter::package_choices( $base, 'gh', (string) $own ) );
			self::assertStringNotContainsString( 'public_lookup_profile_id', $html );

			$found  = self::dom_xpath( $html )->query( '//select[@id="ran-booster-credential-id"]/option' );
			$values = array();
			foreach ( false === $found ? array() : $found as $opt ) {
				$values[] = $opt instanceof \DOMElement ? $opt->getAttribute( 'value' ) : null;
			}
			self::assertSame( $expected, $values, $label );
		}
	}

	public function test_edit_snapshots_stay_authoritative_and_non_scalar_post_fails_safely(): void {
		$package_view         = PackagePagePresenter::plugin();
		$package              = $this->package( $package_view );
		$submitted            = self::json_row( '{"provider":"bb","repository":"owner/attempted","branch":"attempted-branch","subdirectory":"attempted/path","provider_repository_id":"attempted-id","provider_repository_identity_source":"manual"}' );
		$_POST['ran_booster'] = $submitted;
		$edit                 = $this->render_edit( $package_view, $package, null, $submitted );

		foreach ( array_combine( array( 'expected_provider', 'expected_provider_repository_id', 'expected_repository', 'expected_branch', 'expected_source_revision' ), array( 'gh', 'provider-id', 'owner/example', 'main', '1' ) ) as $field => $value ) {
			self::assertStringContainsString( 'name="ran_booster[' . $field . ']" value="' . $value . '"', $edit );
		}
		self::assert_html_markers( $edit, array( 'name="_wpnonce"', 'name="_ran_booster_reinstall_nonce"', 'name="_wpnonce" value="' . PackageAdminController::package_nonce_action( 'unlink-plugin', 'example/example.php' ) . '"', 'name="_wpnonce" value="' . PackageAdminController::package_nonce_action( 'unlink-delete-plugin', 'example/example.php' ) . '"' ), array( 'owner/attempted' ) );
		self::assertSame( 2, substr_count( $edit, 'name="ran_booster[confirm_package_removal]" value="1" required' ) );

		$submitted            = self::json_row( '{"action":["install-plugin"],"credential_id":["cred-1"],"repository":["owner/repo"],"branch":["main"],"subdirectory":["sub"],"provider":["gh"],"provider_repository_id":["42"],"provider_repository_identity_source":["picker"]}' );
		$_POST['ran_booster'] = $submitted;
		self::assertStringNotContainsString( 'value="Array"', $this->render_create( $package_view ), 'create' );
		self::assertStringNotContainsString( 'value="Array"', $this->render_edit( $package_view, $package, null, $submitted ), 'edit' );
	}

	public function test_recovery_views_enforce_exact_nonces_escaping_and_fail_closed_states(): void {
		$plugin_view = PackagePagePresenter::plugin();
		$theme_view  = PackagePagePresenter::theme();
		$identifier  = 'example/example.php';

		$damaged_confirmation = self::json_row( '{"id":"42","package":"example/example.php","type":1,"source":"branch","adoption_token":"lifetime-token","digest":"record-digest","installed_digest":"installed-digest"}' );
		$damaged              = $this->render_recovery( $plugin_view, 'damaged', $damaged_confirmation );
		self::assert_html_markers(
			$damaged,
			array(
				'<code>Example &lt;package&gt;</code>',
				'data-ran-booster-badge-intent="high">Settings unreadable</span>',
				'<div class="ran-booster-card__content ran-booster-card__content--footed">',
				'<dl class="ran-booster-summary-grid">',
				'<dt>Plugin file</dt>',
				'<dd><code>example/example.php</code></dd>',
				'<dt>Problem</dt><dd>A bounded &lt;reason&gt;.</dd>',
				'<dt>What happens</dt>',
				'Removes Booster’s record only. Installed files, activation state, credentials, and activity history stay untouched.',
				'name="_wpnonce" value="' . PackageAdminController::recovery_action( 'plugin', $identifier, 'lifetime-token', 'record-digest', 'installed-digest' ) . '"',
				'<div class="ran-booster-card-footer"',
				'is-brand is-solid',
				'>Stop managing</button>',
				'is-brand is-outline',
				'>Back to Plugins</a>',
			),
			array( '<package>', '<reason>', 'confirm_package_removal', 'ran-booster-button--danger', 'Stop managing Example' )
		);
		self::assert_html_markers(
			$this->render_recovery( $plugin_view, 'damaged', $damaged_confirmation, null, '   ', '   ' ),
			array(
				'Package management settings unavailable',
				'<dt>Problem</dt><dd>Booster’s saved management settings are invalid and cannot be used for updates.</dd>',
			),
			array( '<code></code>', '<code>   </code>' )
		);

		$unregistered_theme = $this->render_recovery( $theme_view, 'unregistered', self::json_row( '{"id":"42","package":"example/example.php","type":2,"source":"release_asset","adoption_token":"lifetime-token","digest":"record-digest","folder_absent":true}' ) );
		self::assert_html_markers(
			$unregistered_theme,
			array(
				'<code>Example &lt;package&gt;</code>',
				'data-ran-booster-badge-intent="medium">Missing or damaged</span>',
				'<div class="ran-booster-card__content ran-booster-card__content--footed">',
				'<dl class="ran-booster-summary-grid">',
				'<dt>Theme</dt>',
				'<dt>On disk</dt>',
				'Folder not found — ready to reinstall once removed.',
				'name="_wpnonce" value="' . PackageAdminController::unregistered_recovery_action( 'theme', $identifier, 'lifetime-token', 'record-digest' ) . '"',
				'>Stop managing</button>',
				'>Back to Themes</a>',
			),
			array( 'installed_digest', 'confirm_package_removal', 'ran-booster-button--danger' )
		);

		foreach ( array( 'healthy', 'blocked', 'unknown' ) as $state ) {
			$blocker = 'blocked' === $state ? 'Queued, running or unresolved deployment work prevents disconnection.' : null;
			self::assert_html_markers(
				$this->render_recovery( $plugin_view, $state, null, $blocker ),
				'healthy' === $state
					? array( '<code>Example &lt;package&gt;</code>', 'Open package settings' )
					: array_values( array_filter( array( 'A bounded &lt;reason&gt;.', $blocker ) ) ),
				array( '<form', 'ran-booster-card-footer', 'ran-booster-card__content--footed' ),
				$state
			);
		}

		self::assert_html_markers( $this->render_index( $plugin_view, array(), array(), array(), array(), true ), array(), array( 'recovery=1', $identifier ) );
	}

	/** @return array<string, array{'plugin'|'theme', string, string}> */
	public static function missing_update_cap_provider(): array {
		return array_combine( array( 'plugin', 'theme' ), array( array( 'plugin', 'my-plugin/my-plugin.php', 'update_plugins' ), array( 'theme', 'my-theme', 'update_themes' ) ) );
	}

	#[DataProvider( 'missing_update_cap_provider' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_create_view_gates_connect_and_paused_links_and_pins_older_commit_and_encoding( string $type, string $identifier, string $missing_cap ): void {
		$package_view = 'theme' === $type ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
		$choice       = array_replace( self::json_row( '{"name":"Example","eligible":true,"reason":"","provider":"gh","repository":"Owner/example","suggest_provider":"","suggest_repository":"","working_copy":""}' ), array( 'identifier' => $identifier ) );
		$choices      = array_combine( array( 'choices', 'managed' ), array( array( $choice ), array() ) );

		$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'install_' . $type . 's', $missing_cap ), array( false, true, false ) );
		self::assert_html_markers( $this->render_create( $package_view, $identifier, $choices, true, true ), array( 'Branch installs and connections are paused by a site setting.' ), array( 'id="ran-booster-connect"', 'Owner/example' ) );

		$GLOBALS['ran_booster_test_capabilities']      = array_fill_keys( array( 'manage_options', 'install_' . $type . 's', $missing_cap ), true );
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$blocked_commit                                = str_repeat( 'a', 40 );
		PackagePagePresenter::record_connect_older( $type, $blocked_commit );
		self::assert_html_markers( $this->render_create( $package_view, "my-plugin/bad\xFF.php", $choices, true, true ), array( 'wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources', 'name="ran_booster[connect_older_commit]" value="' . $blocked_commit . '"', 'name="ran_booster[confirm_older]" value="1" required' ), array( 'return_connect=', "\u{FFFD}" ) );

		if ( 'plugin' === $type ) {
			foreach ( array(
				'my-plugin/a&amp;b.php' => 'my-plugin/a&amp;amp;b.php',
				'my-plugin/a&b.php'     => 'my-plugin/a&amp;b.php',
			) as $raw => $encoded ) {
				$raw_choices = array_combine( array( 'choices', 'managed' ), array( array( array_replace( $choice, array( 'identifier' => $raw ) ) ), array() ) );
				$html        = $this->render_create( $package_view, $raw, $raw_choices, true, true );
				self::assertMatchesRegularExpression( '/<option value="' . preg_quote( $encoded, '/' ) . '"[^>]* selected="selected">/', $html );
			}
		}
	}

	/**
	 * @param list<string> $contains
	 * @param list<string> $omits
	 */
	private static function assert_html_markers( string $html, array $contains = array(), array $omits = array(), string $message = '' ): void {
		foreach ( $contains as $needle ) {
			self::assertStringContainsString( $needle, $html, $message );
		}
		foreach ( $omits as $needle ) {
			self::assertStringNotContainsString( $needle, $html, $message );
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
	 * @param PackageProviderSettings $settings
	 * @param array<string, string>   $return_list
	 * @param array<string, string>   $return_args
	 */
	private function render_base( string $target_view, PackagePagePresenter $view_presenter, AbstractPackage $target_package, array $settings, array $return_list = array(), array $return_args = array() ): string {
		$view                      = $target_view;
		$package_view              = $view_presenter;
		$package                   = $target_package;
		$package_provider_settings = $settings;
		$package_return_list       = $return_list;
		$package_return_args       = $return_args;
		$messages                  = array();
		$tabs                      = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param list<AbstractPackage>               $items
	 * @param array<int, array<string, mixed>>    $providers
	 * @param array<string, array<string, mixed>> $extension_rows
	 * @param array<string, string>               $return_args
	 */
	private function render_index( PackagePagePresenter $target_view, array $items = array(), array $providers = array(), array $extension_rows = array(), array $return_args = array(), bool $unavailable = false ): string {
		$package_view             = $target_view;
		$packages                 = $items;
		$package_providers        = $providers;
		$package_extension_rows   = $extension_rows;
		$package_return_args      = $return_args;
		$package_list_unavailable = $unavailable;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param ?PackageProviderSettings $settings
	 * @param ?array<string, mixed>    $submitted
	 */
	private function render_edit( PackagePagePresenter $target_view, AbstractPackage $target_package, ?array $settings = null, ?array $submitted = null ): string {
		$package_view              = $target_view;
		$package                   = $target_package;
		$package_provider_settings = $settings ?? $this->provider_settings();
		$submitted_package         = $submitted;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}

	/** @param ?array<string, mixed> $choices */
	private function render_create( PackagePagePresenter $target_view, ?string $identifier = null, ?array $choices = null, bool $explicit = false, bool $paused = false ): string {
		$package_view              = $target_view;
		$package_provider_settings = $this->provider_settings();
		$explicit_provider         = $explicit;
		$open_repository_picker    = false;
		$connect_identifier        = $identifier;
		$connect_repository        = null === $identifier ? '' : 'Owner/example';
		$connect_subdirectory      = null === $identifier ? '' : 'packages/example';
		$connect_choices           = $choices;
		$package_branch_paused     = $paused;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		return (string) ob_get_clean();
	}

	/** @param ?array<string, mixed> $confirmation */
	private function render_recovery( PackagePagePresenter $target_view, string $state, ?array $confirmation = null, ?string $blocker = null, string $reason = 'A bounded <reason>.', string $name = 'Example <package>' ): string {
		$package_view          = $target_view;
		$recovery_identifier   = 'example/example.php';
		$recovery_name         = $name;
		$recovery_reason       = $reason;
		$recovery_blocker      = $blocker;
		$recovery_state        = $state;
		$recovery_confirmation = $confirmation;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
		return (string) ob_get_clean();
	}

	private function package( PackagePagePresenter $package_view, string $name = 'Example package', ?ManagedRepository $repository = null ): AbstractPackage {
		$package = new class( 'plugin' === $package_view->get_type() ? 'example/example.php' : 'example-theme', $name ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '', public string $name = 'Example package' ) {}
			public function get_identifier(): string {
				return $this->identifier;
			}
			protected function runtime_slug(): string {
				return 'example';
			}
		};
		$package->set_repository( $repository ?? new ManagedRepository( 'gh', 'owner/example', 'provider-id', 'main' ) );
		return $package;
	}
}
