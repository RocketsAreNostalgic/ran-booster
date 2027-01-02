<?php
/**
 * Behavioral, security, custody, and controller-boundary tests for the Transporter PortabilityController.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use ArrayObject;
use Closure;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\{After, Before, DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\{ManagedRepository, Package, PackageOperationService, PackageRepositoryRequestResolver, PackageSource, Plugin};
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\{AdminTabRegistry, DeploymentOutcomeMessage, PortabilityController, ProviderSettingsPresenter, ProviderTabLinks};
use RAN\Deployment\{DeploymentCoordinator, DeploymentPolicy, RepositoryBranchCheckEvidenceStore};
use RAN\Extension\ExtensionMetadata;
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\Portability\{BlueprintArchive, BlueprintCredential, BlueprintPackage, BlueprintPlanItem, BlueprintRepositoryVerifier, BlueprintReviewer, LocalSecretStoreUnavailable, ManagedPackageBlueprintExporter, PackageBlueprint, PortabilityApplicationService, TargetPackageAction, TargetPackageReason};
use RAN\RepositoryProvider\{ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderCredentialStore, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog, PublicRepositoryBrowseMetadata, RepositoryBrowseRequest, RepositoryBrowseResult, RepositoryBrowser, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider, RepositoryReleaseInspection, RepositoryReleaseSupport};
use RAN\RepositoryProvider\Admin\{CredentialKindMetadata, ProviderAdminMetadata};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\{CredentialUsageReader, Database, PackageMutationResult, PackageStorageFailure, PackageStorageOperation, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Portability\TemporaryCredentialProvider;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, AssertsNoPhpWarnings, CapturesBoosterLog, CredentialUsageDatabase, DomXPathTrait, FakeProtocol13ReleaseBridge, HtmxResponseCapture, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore, InMemoryWpdb, RepositorySourceGuardDatabase, StubRepositoryProvider, TempDirectoryTrait};
use RAN\WordPress\{ManagedReleaseConfiguration, WordPressUpdaterLock};
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use ZipArchive;

require_once __DIR__ . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositorySourceGuardDatabase.php';
require_once __DIR__ . '/../Support/WpThemeStub.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

final class PortabilityControllerTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use AssertsNoPhpWarnings;
	use CapturesBoosterLog;
	use DomXPathTrait;
	use TempDirectoryTrait;

	private const PASSWORD              = 'correct-horse-battery-staple';
	private const INVALID_DECISIONS_MSG = 'The repository credential decisions are invalid. Review the Blueprint again.';
	private const INVALID_INDEX_KEYS    = array( '00', '01', ' 0 ', '+0', '-0', -1, '9223372036854775808', '9999999999999999999' );
	private const CAP_NAMES             = array( 'manage_options', 'install_plugins', 'update_plugins', 'install_themes', 'update_themes', 'activate_plugins', 'manage_network_plugins' );
	private const RESET_GLOBALS         = array( 'ran_booster_repository_admin_allowed', 'ran_booster_repository_admin_nonce_valid', 'ran_booster_repository_admin_nonce_result', 'ran_booster_repository_admin_capabilities', 'ran_booster_repository_admin_uploaded_files', 'ran_booster_repository_admin_file_read', 'ran_booster_repository_admin_temporary_files', 'ran_booster_repository_admin_temp_dir', 'ran_booster_package_mutation_guard_file_mods', 'ran_booster_package_view_multisite', 'ran_booster_test_without_blueprint_sodium', 'ran_booster_activity_options', 'ran_booster_activity_listeners', 'ran_booster_plugin_repository_test_plugins', 'ran_booster_theme_repository_test_themes', 'ran_booster_wp_theme_stub_data' );

	/** @var array<string, string> */
	private static array $archive_cache          = array();
	private ?ActivityConnection $export_activity = null;
	private mixed $original_request_method       = null;

	#[Before]
	protected function reset_controller_state(): void {
		$this->original_request_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$this->reset_test_globals();
	}

	#[After]
	protected function restore_controller_state(): void {
		$this->stop_log_capture();
		$this->reset_test_globals();
		if ( null === $this->original_request_method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->original_request_method;
		}
		( new ReflectionProperty( ActivityStore::class, 'discarding' ) )->setValue( null, false );
	}

	private function reset_test_globals(): void {
		$_FILES = array();
		$_POST  = array();
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		foreach ( self::RESET_GLOBALS as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		$this->export_activity = null;
	}

	// --- C1: export_filename() ---

	#[DataProvider( 'export_filename_sites' )]
	public function test_export_filename_uses_the_site_host_and_utc( string $site_url, string $host ): void {
		$timezone = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC output is independent of the PHP process timezone.
		date_default_timezone_set( 'Pacific/Auckland' );
		try {
			$filename = $this->invoke_private( $this->make_controller(), 'export_filename', $site_url, 1793181600 );
			self::assertSame( '20261028-100000_' . $host . '_ran_booster_blueprint.zip', $filename );
			self::assertSame( 1, substr_count( (string) $filename, '.' ) );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $timezone );
		}
	}

	/** @return array<string, array{string, string}> */
	public static function export_filename_sites(): array {
		$has_idna = function_exists( 'idn_to_ascii' ) && defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) && defined( 'INTL_IDNA_VARIANT_UTS46' );
		$four_50s = array_fill( 0, 4, str_repeat( 'a', 50 ) );

		return array(
			'domain and port'   => array( 'https://WWW.Example.com:8443/path', 'wwwexamplecom' ),
			'subdomain'         => array( 'https://a.b.example.com/', 'abexamplecom' ),
			'ipv4 site'         => array( 'http://192.0.2.1:8080/', '192021' ),
			'local site'        => array( 'http://localhost:10008/', 'localhost' ),
			'ipv6 site'         => array( 'http://[::1]:8080/', 'ipv6---1' ),
			'mapped ipv6'       => array( 'http://[::ffff:192.0.2.1]/', 'ipv6---ffff-192021' ),
			'ipv6 lookalike'    => array( 'https://ipv6---1-address/', 'ipv6---1-address' ),
			'utf8 lookalike'    => array( 'https://utf8-42c39c434845522e6465/', 'utf8-42c39c434845522e6465' ),
			'reserved marker'   => array( 'https://utf8__42c39c434845522e6465/', 'site' ),
			'reserved ipv6'     => array( 'https://ipv6__--1/', 'site' ),
			'no host'           => array( '/relative', 'site' ),
			'only dots'         => array( 'https://.../', 'site' ),
			'empty label'       => array( 'https://example..com/', 'site' ),
			'bad label'         => array( 'https://-example.com/', 'site' ),
			'label too long'    => array( 'https://' . str_repeat( 'a', 64 ) . '.com/', 'site' ),
			'unsafe host'       => array( 'https://foo_bar.example/', 'site' ),
			'userinfo'          => array( 'https://user:pass@EXAMPLE.com/', 'site' ),
			'maximum host'      => array( 'https://' . implode( '.', array_merge( $four_50s, array( str_repeat( 'b', 13 ) ) ) ) . '/', str_repeat( 'a', 200 ) . str_repeat( 'b', 13 ) ),
			'oversized host'    => array( 'https://' . implode( '.', array_merge( $four_50s, array( str_repeat( 'b', 14 ) ) ) ) . '/', 'site' ),
			'header control'    => array( "https://example.com\r\nX-Forged.example/", 'site' ),
			'idn uppercase'     => array( 'https://BÜCHER.de/', $has_idna ? 'xn--bcher-kvade' : 'utf8-' . bin2hex( 'BÜCHER.de' ) ),
			'idn sharp s'       => array( 'https://faß.de/', $has_idna ? 'xn--fa-hiade' : 'utf8-' . bin2hex( 'faß.de' ) ),
			'idn encoded slash' => array( 'https://bücher%2f.example/', 'site' ),
			'idn underscore'    => array( 'https://bücher_unsafe.example/', 'site' ),
			'idn invalid utf8'  => array( "https://bad\xc3.example/", 'site' ),
		);
	}

	// --- C2: Row projection, Update URI warnings, linked reasons, review rendering ---

	public function test_adopt_row_projects_verified_repository_local_name_and_update_uri_warning(): void {
		$GLOBALS['ran_booster_plugin_repository_test_plugins'] = array(
			'example/example.php' => array(
				'Name'      => 'Local <script>Plugin</script>',
				'UpdateURI' => 'https://provider.example.test/other/repo',
			),
		);
		$GLOBALS['ran_booster_wp_theme_stub_data']             = array(
			'example-theme' => array(
				'headers' => array(
					'Name'      => 'Local Theme',
					'UpdateURI' => 'https://wordpress.org/themes/example',
				),
			),
		);
		$GLOBALS['ran_booster_theme_repository_test_themes']   = array( 'example-theme' => new \WP_Theme( 'example-theme' ) );
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), true );
		$url        = 'https://provider.example.test/owner/canonical';
		$p_row      = $this->invoke_private( $controller, 'row', new BlueprintPlanItem( $this->blueprint_package(), TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/canonical', verified_web_url: $url ) );
		$t_row      = $this->invoke_private( $controller, 'row', new BlueprintPlanItem( $this->blueprint_package( 'theme', 'example-theme' ), TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/canonical', verified_web_url: $url ) );
		$rel_row    = $this->invoke_private( $controller, 'row', new BlueprintPlanItem( $this->release_package( 'demo', 'plugin.php', 'stable', locator: 'owner/alias' ), TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/canonical' ) );

		self::assertSame( 'Repository owner/canonical verified; ready to connect. Existing files and activation will be preserved.', $p_row['reason'] ?? null );
		self::assertSame( 'Repository owner/canonical verified. Release readiness will be checked when applying; files and activation will be preserved.', $rel_row['reason'] ?? null );
		self::assertSame( array( 'Local <script>Plugin</script>', 'Local Theme' ), array( $p_row['installed_name'] ?? null, $t_row['installed_name'] ?? null ) );
		self::assertStringContainsString( 'https://provider.example.test/other/repo', (string) ( $p_row['update_uri_warning'] ?? '' ) );
		self::assertStringContainsString( 'https://wordpress.org/themes/example', (string) ( $t_row['update_uri_warning'] ?? '' ) );
	}

	/** @return iterable<string, array{string, ?string, bool, ?string}> */
	public static function update_uri_warning_cases(): iterable {
		$expected = 'https://provider.example.test/owner/repository';
		yield 'matching repository' => array( $expected, $expected, false, null );
		yield 'matching with .git suffix' => array( $expected . '.git', $expected, false, null );
		yield 'literal false' => array( 'false', $expected, false, null );
		yield 'empty string' => array( '', $expected, false, null );
		yield 'missing expected URL' => array( 'https://provider.example.test/other/repo', null, false, null );
		yield 'mismatched repo' => array( 'https://provider.example.test/other/repo', $expected, true, 'https://provider.example.test/other/repo' );
		yield 'long multibyte truncated safely' => array( 'https://updates.example.test/' . str_repeat( 'é', 140 ), $expected, true, 'https://updates.example.test/' );
	}

	#[DataProvider( 'update_uri_warning_cases' )]
	public function test_update_uri_mismatch_warning_detects_mismatches_and_truncates_multibyte( string $update_uri, ?string $expected_url, bool $expect_warning, ?string $expected_fragment ): void {
		$warning = $this->invoke_private( PortabilityController::class, 'update_uri_mismatch_warning', $update_uri, $expected_url, 'owner/repository' );
		if ( ! $expect_warning ) {
			self::assertNull( $warning );
			return;
		}
		self::assertIsString( $warning );
		self::assert_contains_all( $warning, array( 'Warning: the installed package’s Update URI (', (string) $expected_fragment, 'points to a different source than owner/repository.' ) );
		self::assertLessThanOrEqual( 420, strlen( $warning ) );
	}

	/** @return iterable<string, array{TargetPackageReason, bool, array<string, bool>, ?string, ?string}> */
	public static function reason_html_cases(): iterable {
		yield 'single-site branch_sources_paused' => array( TargetPackageReason::BRANCH_SOURCES_PAUSED, false, self::caps(), 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources', 'Settings' );
		yield 'single-site lock_unavailable' => array( TargetPackageReason::LOCK_UNAVAILABLE, false, self::caps(), 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity', 'Activity' );
		yield 'single-site conflicting_plugin_active' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, false, self::caps(), 'https://example.test/wp-admin/plugins.php', 'conflicting deployment plugins' );
		yield 'single-site local_secret_store_unavailable' => array( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, false, self::caps(), 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', 'secure storage' );
		yield 'multisite settings link' => array( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, true, self::caps(), 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', 'secure storage' );
		yield 'multisite plugins link' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, true, self::caps(), 'https://example.test/wp-admin/network/plugins.php', 'conflicting deployment plugins' );
		yield 'unlinked reason stays plain' => array( TargetPackageReason::REPOSITORY_ACCESS_FAILED, false, self::caps(), null, null );
		yield 'single-site missing activate_plugins' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, false, self::caps( array( 'activate_plugins' => false ) ), null, null );
		yield 'multisite missing manage_network_plugins' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, true, self::caps( array( 'manage_network_plugins' => false ) ), null, null );
		yield 'missing manage_options omits settings link' => array( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, false, self::caps( array( 'manage_options' => false ) ), null, null );
		yield 'activate_plugins only still links plugins' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, false, self::caps( array( 'manage_options' => false ) ), 'https://example.test/wp-admin/plugins.php', 'conflicting deployment plugins' );
	}

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'reason_html_cases' )]
	public function test_reason_html_links_destinations_with_multisite_and_capability_guards( TargetPackageReason $reason, bool $multisite, array $capabilities, ?string $expected_href, ?string $expected_label ): void {
		$GLOBALS['ran_booster_package_view_multisite']        = $multisite;
		$GLOBALS['ran_booster_repository_admin_capabilities'] = $capabilities;
		$row = $this->invoke_private( $this->make_controller(), 'row', new BlueprintPlanItem( $this->blueprint_package(), TargetPackageAction::BLOCKED, $reason ) );
		self::assertIsArray( $row );
		$reason_html = (string) ( $row['reason_html'] ?? '' );
		self::assertStringNotContainsString( '<a', (string) ( $row['reason'] ?? '' ) );
		self::assertSame( (string) ( $row['reason'] ?? '' ), html_entity_decode( wp_strip_all_tags( $reason_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		self::assertArrayNotHasKey( 'storage_settings_url', $row );
		if ( null === $expected_href ) {
			self::assertStringNotContainsString( '<a', $reason_html );
			return;
		}
		self::assertStringContainsString( '<a href="' . esc_url( $expected_href ) . '">' . $expected_label . '</a>', $reason_html );
	}

	public function test_render_review_strips_disallowed_tags_and_forwards_provider_extension_icons(): void {
		$brand_path = 'M2 2h12v12H2z';
		$link       = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">secure storage</a>';
		$registry   = new ProviderRegistry(
			array(
				new StubRepositoryProvider(
					new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com', 'Owner', null, 1, new ExtensionMetadata( icon_paths: array( $brand_path ), icon_view_box: '0 0 16 16' ) )
				),
			)
		);
		$html       = (string) $this->invoke_private(
			$this->make_controller( registry: $registry ),
			'render_review',
			array(
				array(
					'name'        => 'Example',
					'identifier'  => 'example/example.php',
					'type'        => 'Plugin',
					'action'      => 'blocked',
					'reason'      => 'Plain fallback',
					'reason_html' => 'Check ' . $link . '<script>alert(1)</script>.',
				),
			),
			array(
				array(
					'provider'       => 'gh',
					'provider_label' => 'GitHub',
					'label'          => 'Deploy token',
					'kind_label'     => 'Personal access token (classic)',
					'status'         => 'ready',
				),
			)
		);
		self::assert_contains_all( $html, array( $link, 'd="' . $brand_path . '"', 'Deploy token' ) );
		self::assertStringNotContainsString( '<script>', $html );
	}

	// --- C3: Stateless HMAC review-nonce binding (Branch, Release, Secret-swap, AJAX Lookup) ---

	public function test_controller_generated_release_review_nonce_accepts_its_exact_apply_round_trip_and_refuses_changed_intent(): void {
		$blueprint     = new PackageBlueprint( array( $this->release_package( 'release', 'release.php', 'stable', locator: 'owner/repository' ), $this->release_package( 'release-theme', 'style.css', 'stable', 'theme', 'owner/repository', 'Release theme' ) ) );
		$install_calls = 0;
		$facade        = $this->make_release_prospective_facade(
			'owner/repository',
			'release',
			'v1.2.3<script>',
			'1.2.3',
			self::release_inspect_callback( 'release', 'release.php', 'v1.2.3<script>', '1.2.3', 'release-theme', 'style.css' ),
			static function () use ( &$install_calls ): array {
				++$install_calls;
				return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'invalid_release' ), 'complete' );
			}
		);
		$controller    = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), provider: $provider, prospective: $facade );
		$html          = $this->preview_blueprint_html( $controller, $blueprint );
		self::assertStringContainsString( 'Reviewed release 1.2.3 (v1.2.3&lt;script&gt;) — installs inactive, Updates Disabled.', $html );
		self::assertStringNotContainsString( '<script>', $html );
		$xpath = self::dom_xpath( $html );
		self::assert_xpath_count( 2, $xpath, '//td[contains(@class,"ran-booster-portability__review-state")]/div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]' );
		self::assert_xpath_count( 0, $xpath, '//p//details[@data-ran-booster-popover]' );
		$labels = array(
			self::xpath_text( $xpath, '//tr[@data-portability-row="0"]//details[@data-ran-booster-popover]/summary' ),
			self::xpath_text( $xpath, '//tr[@data-portability-row="1"]//details[@data-ran-booster-popover]/summary' ),
		);
		self::assertSame( array( 'About Blueprint release installs for Release', 'About Blueprint release installs for Release theme' ), $labels );
		self::assertStringContainsString( 'first matching release candidate', self::xpath_text( $xpath, '//tr[@data-portability-row="0"]//*[@data-ran-booster-popover-content]' ) );
		$release_post = array(
			'release_review'       => self::extract_attr( $html, '/data-portability-release-review="([^"]+)"/' ),
			'release_review_nonce' => self::extract_attr( $html, '/data-portability-release-review-nonce="([^"]+)"/' ),
		);
		self::assertIsArray( json_decode( $release_post['release_review'], true ) );

		$file = $this->blueprint_archive( $blueprint );
		$base = self::row_apply_post( 'install', extra: $release_post );
		$skip = function ( array $post, ?string $upload, int $calls, bool $log, string $label ) use ( $controller, $file, &$install_calls, &$provider ): void {
			$provider->credential_ids = array();
			$this->set_uploaded_blueprint( $upload ?? $file );
			$_POST             = $post;
			list( $r, $lines ) = $this->capture_logs( static fn (): mixed => $controller->handle_apply() );
			self::assertSame( array( true, 'skipped', array(), $calls ), array( $r['success'] ?? null, $r['data']['status'] ?? null, $provider->credential_ids, $install_calls ), $label );
			self::assertStringContainsString( 'reviewed release evidence changed or expired', (string) ( $r['data']['message'] ?? '' ), $label );
			if ( $log ) {
				self::assertSame( array( '[ran-booster] Blueprint package apply finished. {"operation":"portability_apply","outcome_code":"skipped","state":"none","package_slug":"release"}' ), $lines, $label );
			}
		};
		$skip( array_diff_key( $base, array( 'release_review_nonce' => true ) ), null, 0, true, 'missing nonce' );
		$skip( array( 'release_review_nonce' => 'forged-release-review-nonce' ) + $base, null, 0, true, 'forged nonce' );

		$this->assert_nonce_ticks(
			array( null, 2 ),
			static function () use ( $base, $controller ): array {
				$_POST = $base;
				return $controller->handle_apply();
			},
			static function ( array $r, int $i ) use ( &$install_calls ): void {
				self::assertSame( array( true, 'failed', $i + 1 ), array( $r['success'], $r['data']['status'], $install_calls ) );
			}
		);

		$changed = $this->blueprint_archive( new PackageBlueprint( array( $this->release_package( 'release', 'release.php', 'stable', locator: 'owner/repository', name: 'Changed release' ), $blueprint->packages[1] ) ) );
		$skip( $base, $changed, 2, false, 'changed artifact' );
		$skip( array( 'row' => '1' ) + $base, null, 2, false, 'changed row' );
		$skip( array( 'target_credentials' => array( 0 => 'other-profile' ) ) + $base, null, 2, false, 'changed credential intent' );
	}

	#[TestWith( array( false ), 'branch install' )]
	#[TestWith( array( true ), 'branch adopt' )]
	public function test_branch_review_nonce_binds_package_intent_and_credential_decisions( bool $installed ): void {
		$action     = $installed ? 'adopt' : 'install';
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package(), $this->blueprint_package( 'plugin', 'second/second.php' ) ) );
		$secrets    = new PortabilityReadinessSpySecretsFile( true );
		$controller = $this->preview_controller( $secrets, $installed, provider: $provider, provider_credentials: $this->createConfiguredStub( ProviderCredentialStore::class, array( 'credential_material' => array( 'secret' => 'sentinel-portability-token' ) ) ) );
		$html       = $this->preview_blueprint_html( $controller, $blueprint );
		self::assertStringContainsString( 'data-portability-action="' . $action . '"', $html );
		self::assertStringNotContainsString( 'data-portability-release-review-nonce', $html );
		$file     = $this->blueprint_archive( $blueprint );
		$reviewed = self::row_apply_post( $action, self::extract_attr( $html, '/<tr data-portability-row="0"[^>]*\sdata-portability-review-nonce="([^"]+)"/' ), $installed );
		$apply    = function ( array $post, ?string $upload = null ) use ( $controller, $file, $secrets, &$provider ): array {
			$this->reset_apply_spies( $secrets, $provider );
			$this->set_uploaded_blueprint( $upload ?? $file );
			$_POST = $post;
			return $controller->handle_apply();
		};
		$this->assert_nonce_ticks(
			array( 1, 2, null ),
			static fn (): array => $apply( $reviewed ),
			static function ( array $r ) use ( &$provider ): void {
				self::assertTrue( $r['success'] );
				self::assertStringNotContainsString( 'reviewed selection changed or expired', $r['data']['message'] );
				self::assertNotSame( array(), $provider->credential_ids );
			}
		);
		foreach ( array(
			array( 'missing nonce', array_diff_key( $reviewed, array( 'review_nonce' => true ) ) ),
			array( 'forged nonce', array( 'review_nonce' => 'forged-review-nonce' ) + $reviewed ),
			array( 'release nonce field', array( 'release_review_nonce' => $reviewed['review_nonce'] ) + array_diff_key( $reviewed, array( 'review_nonce' => true ) ) ),
			array( 'changed row', array( 'row' => '1' ) + $reviewed ),
			array( 'changed action', array( 'review_action' => 'install' === $action ? 'adopt' : 'install' ) + $reviewed ),
			array( 'changed adoption', array( 'adopt' => $installed ? '0' : '1' ) + $reviewed ),
			array( 'added target credential', array( 'target_credentials' => array( 0 => 'other-profile' ) ) + $reviewed ),
		) as list( $label, $post ) ) {
			$this->assert_review_again( $apply( $post ), $secrets, $provider, $label );
		}
		foreach ( array(
			array( 'changed display name', 'Changed', 'owner/repository', 'main', null ),
			array( 'changed repository', 'Example', 'owner/other', 'main', null ),
			array( 'changed branch', 'Example', 'owner/repository', 'develop', null ),
			array( 'changed subdirectory', 'Example', 'owner/repository', 'main', 'packages/example' ),
		) as list( $label, $name, $repo, $branch, $subdir ) ) {
			$variant = new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', $name, 'gh', 'repository-id', $repo, $branch, $subdir ), $blueprint->packages[1] ) );
			$this->assert_review_again( $apply( $reviewed, $this->blueprint_archive( $variant ) ), $secrets, $provider, $label );
		}

		// Credential decisions are bound to the same branch review nonce.
		$cred_bp   = $this->credential_blueprint();
		$import    = array( self::decision( 'import' ) );
		$cred_html = $this->preview_blueprint_html( $controller, $cred_bp, array( 'credential_decisions' => $import ), self::PASSWORD );
		$cred_base = self::row_apply_post( $action, self::extract_attr( $cred_html, '/<tr data-portability-row="0"[^>]*\sdata-portability-review-nonce="([^"]+)"/' ), $installed, self::PASSWORD, $import );
		$this->with_uploaded_blueprint(
			$cred_bp,
			function () use ( $cred_base, $controller, $secrets, &$provider ): void {
				foreach ( array( array( 'existing target', array( self::decision( 'target', 'saved-profile' ) ) ), array( 'no credential', array( self::decision( 'leave' ) ) ), array( 'no decision', array() ) ) as list( $label, $decisions ) ) {
					$this->reset_apply_spies( $secrets, $provider );
					$_POST = array( 'credential_decisions' => $decisions ) + $cred_base;
					$this->assert_review_again( $controller->handle_apply(), $secrets, $provider, $label );
				}
				$this->reset_apply_spies( $secrets, $provider );
				$_POST    = $cred_base;
				$accepted = $controller->handle_apply();
				self::assertTrue( $accepted['success'] );
				self::assertStringNotContainsString( 'reviewed selection changed or expired', $accepted['data']['message'] );
				self::assertGreaterThan( 0, $secrets->temporary_credential_uses );
			},
			self::PASSWORD
		);
	}

	public function test_review_nonces_reject_secret_only_replacement_in_uploaded_blueprint(): void {
		$make       = fn ( BlueprintPackage $pkg, string $secret ): PackageBlueprint => new PackageBlueprint( array( $pkg ), array( $this->blueprint_credential( 'gh', 'Portable token', $secret, array( $pkg ), 'classic', array( 'owner' => '' ) ) ) );
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = new PortabilityReadinessSpySecretsFile( true, catalog: $catalog );
		$facade     = $this->make_release_prospective_facade( 'owner/repository', 'release', 'v1.2.3', '1.2.3', self::release_inspect_callback( 'release', 'release.php' ) );
		$controller = $this->preview_controller( $secrets, false, provider: $provider, prospective: $facade, provider_credentials: $this->createConfiguredStub( ProviderCredentialStore::class, array( 'credential_material' => array( 'secret' => 'sentinel-portability-token' ) ) ), catalog: $catalog );
		$import     = array( self::decision( 'import' ) );
		$secret_a   = 'ghp_' . str_repeat( 'a', 36 );
		$secret_z   = 'ghp_' . str_repeat( 'z', 36 );

		foreach ( array(
			'branch'  => array( $this->blueprint_package(), false ),
			'release' => array( $this->release_package( 'release', 'release.php', 'stable', locator: 'owner/repository' ), true ),
		) as $label => list( $pkg, $is_release ) ) {
			$base = $make( $pkg, $secret_a );
			$swap = $make( $pkg, $secret_z );
			self::assertSame( $base->artifact_identity(), $swap->artifact_identity(), $label );
			$html = $this->preview_blueprint_html( $controller, $base, array( 'credential_decisions' => $import ), self::PASSWORD );
			$this->with_uploaded_blueprint(
				$swap,
				function () use ( $controller, $html, $import, $is_release, $label, $secrets, &$provider ): void {
					$this->reset_apply_spies( $secrets, $provider );
					$_POST = $is_release
						? self::row_apply_post(
							'install',
							password: self::PASSWORD,
							credential_decisions: $import,
							extra: array(
								'release_review'       => self::extract_attr( $html, '/data-portability-release-review="([^"]+)"/' ),
								'release_review_nonce' => self::extract_attr( $html, '/data-portability-release-review-nonce="([^"]+)"/' ),
							)
						)
						: self::row_apply_post( 'install', self::extract_attr( $html, '/<tr data-portability-row="0"[^>]*\sdata-portability-review-nonce="([^"]+)"/' ), false, self::PASSWORD, $import );
					$r     = $controller->handle_apply();
					$msg   = $is_release ? 'The reviewed release evidence changed or expired. Review the Blueprint again.' : 'The reviewed selection changed or expired. Review the Blueprint again.';
					self::assertSame( array( true, 'skipped', $msg, 0, 0 ), array( $r['success'], $r['data']['status'], $r['data']['message'], $secrets->import_calls, $secrets->temporary_credential_uses ), $label );
				},
				self::PASSWORD
			);
		}
	}

	public function test_ajax_lookup_review_nonce_admits_reviewed_apply_and_refuses_missing_tampered_or_cross_scope_nonces(): void {
		$cred_0     = $this->blueprint_credential( 'gh', 'GitHub lookup', 'ghp_' . str_repeat( 'a', 36 ), array(), 'classic', array( 'owner' => '' ), true );
		$cred_1     = $this->blueprint_credential( 'bb', 'Bitbucket lookup', 'bb_' . str_repeat( 'b', 36 ), array(), 'token', array( 'workspace' => 'acme' ), true );
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package() ), array( $cred_0, $cred_1 ) );
		$file       = $this->blueprint_archive( $blueprint, self::PASSWORD );
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = new PortabilityReadinessSpySecretsFile( true, has_available_callback: static fn ( string $p, ?string $id ): bool => ( 'gh' === $p && 'saved-profile' === $id ) || ( 'bb' === $p && 'saved-bb' === $id ), catalog: $catalog );
		$registry   = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets, 'gh' ) ), $this->make_browsable_provider( 'bb', 'Bitbucket', $this->provider_policy( $secrets, 'bb' ) ) ), $catalog );
		$lookups    = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps      = 0;
		$controller = $this->make_controller( registry: $registry, secrets: $secrets, providers: $registry, public_lookup_profiles: $lookups, branch_check_evidence: $this->evidence_spy( $bumps ) );

		$html         = $this->preview_blueprint_html( $controller, $blueprint, array(), self::PASSWORD );
		$card_nonce_0 = self::extract_attr( $html, '/id="ran-booster-portability-credentials-lookup-0"[^>]*\sdata-portability-lookup-review-nonce="([^"]+)"/' );
		$native_nonce = self::extract_attr( $html, '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/' );
		self::assertNotSame( $native_nonce, $card_nonce_0 );

		$reviewed = self::lookup_apply_post( '0', 'target', 'saved-profile', '', $card_nonce_0 );
		$apply    = function ( array $post, ?string $upload = null ) use ( $controller, $file ): array {
			$this->set_uploaded_blueprint( $upload ?? $file );
			$_POST = $post;
			return $controller->handle_apply();
		};
		$refused  = static function ( array $r, string $l ) use ( $lookups, $secrets, &$bumps ): void {
			self::assertSame( array( true, 'skipped', 'The reviewed selection changed or expired. Review the Blueprint again.', 'none', array(), 0, 0 ), array( $r['success'], $r['data']['status'] ?? null, $r['data']['message'] ?? null, $r['data']['credential_state'] ?? null, $lookups->profiles, $secrets->import_calls, $bumps ), $l );
		};
		foreach ( array(
			array( 'missing nonce', array_diff_key( $reviewed, array( 'lookup_review_nonce' => true ) ) ),
			array( 'non-string nonce', array( 'lookup_review_nonce' => array( $card_nonce_0 ) ) + $reviewed ),
			array( 'forged nonce', array( 'lookup_review_nonce' => 'forged-lookup-review-nonce' ) + $reviewed ),
			array( 'native lookup review nonce', array( 'lookup_review_nonce' => $native_nonce ) + $reviewed ),
			array( 'cross-expected setting', array( 'lookup_expected' => 'other-profile' ) + $reviewed ),
			array( 'missing expected setting', array_diff_key( $reviewed, array( 'lookup_expected' => true ) ) ),
			array( 'cross-ordinal replay', self::lookup_apply_post( '1', 'target', 'saved-bb', '', $card_nonce_0 ) ),
		) as list( $label, $post ) ) {
			$refused( $apply( $post ), $label );
		}
		foreach ( array(
			array( 'changed package', new PackageBlueprint( array( $this->blueprint_package( 'plugin', 'other/other.php' ) ), array( $cred_0, $cred_1 ) ) ),
			array( 'secret-only credential swap', new PackageBlueprint( array( $this->blueprint_package() ), array( $this->blueprint_credential( 'gh', 'GitHub lookup', 'ghp_' . str_repeat( 'z', 36 ), array(), 'classic', array( 'owner' => '' ), true ), $cred_1 ) ) ),
			array( 'changed provider', new PackageBlueprint( array( $this->blueprint_package() ), array( $this->blueprint_credential( 'bb', 'GitHub lookup', 'ghp_' . str_repeat( 'a', 36 ), array(), 'classic', array( 'owner' => '' ), true ) ) ) ),
		) as list( $label, $variant_bp ) ) {
			$refused( $apply( $reviewed, $this->blueprint_archive( $variant_bp, self::PASSWORD ) ), $label );
		}
		$this->assert_nonce_ticks(
			array( 1, 2, null ),
			static function () use ( $apply, $lookups, $reviewed, &$bumps ): array {
				$lookups->profiles = array();
				$bumps             = 0;
				return $apply( $reviewed );
			},
			static function ( array $r ) use ( $lookups, &$bumps ): void {
				self::assertSame( array( true, 'lookup_set', array( 'gh' => 'saved-profile' ), 1 ), array( $r['success'], $r['data']['status'] ?? null, $lookups->profiles, $bumps ) );
			}
		);
	}

	// --- C4: Auth/nonce/upload/method refusals, notice markup, strict bounded parsers ---

	#[TestWith( array( 'handle_export', false, true, 'none', 403, 'You do not have permission to manage Blueprints.' ), 'export unauthorized' )]
	#[TestWith( array( 'handle_export', true, false, 'none', 403, 'Your session expired. Reload the page and try again.' ), 'export invalid nonce' )]
	#[TestWith( array( 'handle_preview', false, true, 'none', 403, 'You do not have permission to manage Blueprints.' ), 'preview unauthorized' )]
	#[TestWith( array( 'handle_preview', true, true, 'none', 400, 'Choose a valid Blueprint ZIP.' ), 'preview missing upload' )]
	#[TestWith( array( 'handle_preview', true, true, 'non_zip', 400, 'Choose a valid Blueprint ZIP.' ), 'preview non-zip upload' )]
	#[TestWith( array( 'handle_preview', true, false, 'unreadable', 403, 'Your session expired. Reload the page and try again.' ), 'preview invalid nonce' )]
	#[TestWith( array( 'handle_apply', false, true, 'none', 403, 'You do not have permission to manage Blueprints.' ), 'apply unauthorized' )]
	#[TestWith( array( 'handle_apply', true, false, 'none', 403, 'Your session expired. Reload the page and try again.' ), 'apply invalid nonce' )]
	#[TestWith( array( 'handle_apply', true, true, 'none', 400, 'Choose the same Blueprint and package row to apply.' ), 'apply missing upload' )]
	public function test_handlers_refuse_unauthorised_invalid_nonce_and_invalid_upload_requests( string $handler, bool $allowed, bool $nonce_valid, string $upload_mode, int $expected_status, string $expected_message ): void {
		$GLOBALS['ran_booster_repository_admin_allowed']     = $allowed;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = $nonce_valid;
		if ( 'handle_export' === $handler ) {
			$this->set_json_export_post();
		} elseif ( 'unreadable' === $upload_mode ) {
			$this->set_uploaded_blueprint( '/not-readable' );
		} elseif ( 'non_zip' === $upload_mode ) {
			$this->set_uploaded_blueprint( $this->make_temp_file( 'ran-booster-nonzip-', 'not-a-zip' ), 'blueprint.txt' );
		}
		$controller = $this->make_controller();
		$result     = match ( $handler ) {
			'handle_export'  => $controller->handle_export(),
			'handle_preview' => $controller->handle_preview(),
			default          => $controller->handle_apply(),
		};
		self::assertSame( array( false, $expected_status, $expected_message ), array( $result['success'], $result['status'], $result['data']['message'] ) );
	}

	#[TestWith( array( 'installed', 'Plugin <script>x</script>', 'Installed.', 'is-success' ), 'installed_success' )]
	#[TestWith( array( 'skipped', 'Row 1', 'Selection <b>changed</b>.', 'is-warning' ), 'skipped_warning' )]
	#[TestWith( array( 'failed', 'Row 2', 'Refused <img src=x>.', 'is-error' ), 'failed_error' )]
	public function test_apply_result_notice_markup_maps_intents_and_escapes_html( string $status, string $label, string $message, string $expected_class ): void {
		$html = PortabilityController::apply_result_notice_markup( $status, $label, $message, 'transferred_available', false );
		self::assert_contains_all( $html, array( $expected_class, 'data-portability-apply-status="' . $status . '"' ) );
		self::assert_omits_all( $html, array( '<script>', '<img', '<b>' ) );
	}

	public function test_apply_result_notice_markup_deep_links_activity_id_only_for_authorized_administrators(): void {
		$ref  = str_repeat( 'e', 32 );
		$html = PortabilityController::apply_result_notice_markup( 'failed', 'Row 1', 'Deployment failed. Activity ID: ' . $ref . '.', '', false );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_id=' . $ref . '">View in Activity</a>', $html );

		$prev_caps                                = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$denied = PortabilityController::apply_result_notice_markup( 'failed', 'Row 1', 'Deployment failed. Activity ID: ' . $ref . '.', '', false );
			self::assertStringNotContainsString( 'activity_id=', $denied );
			self::assertStringContainsString( 'Activity ID: ' . $ref . '.', $denied );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev_caps ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev_caps;
			}
		}
	}

	public function test_selected_row_input_is_bounded_and_strictly_typed(): void {
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $this->blueprint_package() ) ),
			function () use ( $controller ): void {
				$row_post = self::row_apply_post();
				foreach ( array( null, array( '0', '127' ) ) as $valid ) {
					$_POST = null !== $valid ? array( 'selected_rows' => $valid ) + $row_post : array_diff_key( $row_post, array( 'selected_rows' => true ) );
					self::assertSame( 'skipped', $controller->handle_apply()['data']['status'] ?? null );
				}
				$native = $this->native_post( $controller, PortabilityController::APPLY_ACTION, array( 'selected_rows' => array( '0', '127' ) ) )['portability_native_apply_results'] ?? array();
				self::assertSame( array( 'Example (example/example.php)', 'Row 128' ), array_column( is_array( $native ) ? $native : array(), 'label' ) );
				foreach ( array( array(), array( '128' ), array( '-1' ), array( '01' ), array( 0 ), array( '0' => array() ), '0' ) as $invalid ) {
					$_POST = array( 'selected_rows' => $invalid ) + $row_post;
					self::assertSame( 'failed', $controller->handle_apply()['data']['status'] ?? null );
				}
			}
		);
	}

	public function test_target_credential_ids_accept_only_explicit_canonical_choices(): void {
		$controller = $this->preview_controller( $this->saved_profile_secrets() );
		$invalid    = array_merge( array( 'not-an-array', array( 128 => 'profile' ), array( 0 => array( 'profile' ) ), array( 0 => '<profile>' ), array( 0 => SecretsFile::CONSTANT_PROFILE ), array( 0 => str_repeat( 'x', 65 ) ) ), array_map( static fn ( int|string $k ): array => array( $k => 'profile' ), self::INVALID_INDEX_KEYS ) );
		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $this->blueprint_package() ) ),
			function () use ( $controller, $invalid ): void {
				$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
				$_POST['target_credentials']                          = array( 0 => '' );
				self::assertTrue( $controller->handle_preview()['success'] ?? false );
				foreach ( array( array( 0 => 'saved-profile' ), array( 127 => 'last-profile' ) ) as $retained ) {
					$_POST['target_credentials'] = $retained;
					self::assertSame( 403, $controller->handle_preview()['status'] ?? null );
				}
				unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );

				$_POST['target_credentials'] = array(
					0   => 'saved-profile',
					127 => 'last-profile',
					2   => '',
				);
				$accepted                    = $controller->handle_preview();
				self::assertTrue( $accepted['success'] ?? false );
				self::assertStringContainsString( 'value="saved-profile" selected', (string) ( $accepted['data']['html'] ?? '' ) );

				$_POST = self::row_apply_post( extra: array( 'target_credentials' => array( 0 => '<invalid>' ) ) );
				$apply = $controller->handle_apply();
				self::assertSame( array( 400, self::INVALID_DECISIONS_MSG ), array( $apply['status'] ?? null, $apply['data']['message'] ?? null ) );
				$this->assert_preview_invalid_decisions( $controller, 'target_credentials', $invalid );
			}
		);
	}

	public function test_credential_decision_parser_accepts_closed_shape_and_rejects_malformed_input(): void {
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = $this->saved_profile_secrets( $catalog );
		$controller = $this->make_controller( registry: new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets ) ) ), $catalog ), secrets: $secrets );
		$blueprint  = $this->credential_blueprint();
		self::assert_contains_all( $this->preview_blueprint_html( $controller, $blueprint, array( 'credential_decisions' => array( '0' => self::decision( 'target', 'saved-profile' ) ) ), self::PASSWORD ), array( 'value="target" data-portability-credential-action', 'value="saved-profile" selected' ) );
		$invalid = array_merge( array( 'import', array( 1 => self::decision( 'import' ) ), array( 0 => self::decision( 'automatic' ) ), array( 0 => self::decision( 'import' ) + array( 'fallback' => 'target' ) ), array( 0 => self::decision( 'target' ) ), array( 0 => self::decision( 'import', 'saved-profile' ) ), array( 0 => self::decision( 'target', SecretsFile::CONSTANT_PROFILE ) ) ), array_map( static fn ( int|string $k ): array => array( $k => self::decision( 'import' ) ), self::INVALID_INDEX_KEYS ) );
		$this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $controller, $invalid ): void {
				$_POST['password'] = self::PASSWORD;
				$this->assert_preview_invalid_decisions( $controller, 'credential_decisions', $invalid );
			},
			self::PASSWORD
		);
	}

	public function test_requested_index_enforces_package_and_lookup_bounds_without_php_warnings(): void {
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $this->blueprint_package() ) ),
			static function () use ( $controller ): void {
				self::assert_no_php_warnings(
					static function () use ( $controller ): void {
						$invalid = array( '', '00', '01', '007', ' 0 ', ' 5 ', '+0', '+5', '-0', '-1', '1.0', '1e2', 'abc', true, false, 1.0, array( '0' ), (string) PackageBlueprint::MAX_PACKAGES, (string) PHP_INT_MAX, '9223372036854775808', '9999999999999999999' );
						foreach ( array( 'row', 'lookup' ) as $field ) {
							foreach ( $invalid as $value ) {
								$_POST = array( $field => $value );
								$r     = $controller->handle_apply();
								self::assertSame( array( 400, 'Choose the same Blueprint and package row to apply.' ), array( $r['status'] ?? null, $r['data']['message'] ?? null ) );
							}
						}
						$_POST = array( 'lookup' => (string) PackageBlueprint::MAX_CREDENTIALS );
						self::assertSame( 400, $controller->handle_apply()['status'] ?? null );
						$_POST = array( 'row' => (string) ( PackageBlueprint::MAX_PACKAGES - 1 ) );
						self::assertTrue( $controller->handle_apply()['success'] ?? false );
						foreach ( array( array( 'row' => '0' ), array( 'row' => '1' ), array( 'lookup' => '0' ) ) as $post ) {
							$_POST = $post;
							self::assertNotSame( 'Choose the same Blueprint and package row to apply.', $controller->handle_apply()['data']['message'] ?? null );
						}
					}
				);
			}
		);
	}

	public function test_export_parses_bounded_package_and_credential_selections(): void {
		$plugin_map = array();
		foreach ( array( array( 'one/one.php', 'gh', 'classic-profile' ), array( 'two/two.php', 'gh', 'fine_grained-profile' ), array( 'three/three.php', 'bb', 'bitbucket-profile' ) ) as list( $id, $prov, $cred ) ) {
			$plugin_map[ $id ] = $this->package_stub( $id, $id, $prov, 'owner/' . $cred, 'repo-' . $cred, $cred, true );
		}
		$plugins    = $this->createConfiguredStub( PluginRepository::class, array( 'all_deployment_plugins' => $plugin_map ) );
		$themes     = $this->createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array( 'example-theme' => $this->package_stub( 'example-theme', 'Example Theme', 'gh', 'owner/theme', 'theme-repo-id', '' ) ) ) );
		$secrets    = new PortabilityReadinessSpySecretsFile( true, material_override: static fn ( string $p, ?string $id ): ?array => is_string( $id ) ? self::material_record( $id, $p, 'classic', 'secret-for-' . $id, 'Label ' . $id, 'file' ) : null );
		$controller = $this->export_controller( $secrets, $plugins, $themes );
		$password   = self::PASSWORD;
		$captured   = null;
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$captured, &$password ): false {
			$captured = ( new BlueprintArchive() )->read_from( $path, $password );
			return false;
		};
		$this->set_json_export_post(
			array(
				'packages' => array(
					'plugin' => array( 'one/one.php', 'two/two.php', 'three/three.php' ),
					'theme'  => array( 'example-theme' ),
				),
			),
			array(
				'gh' => array( 'classic-profile', 'fine_grained-profile' ),
				'bb' => array( 'bitbucket-profile' ),
			),
			self::PASSWORD
		);
		$controller->handle_export();
		self::assertInstanceOf( PackageBlueprint::class, $captured );
		self::assertSame( array( 'Label bitbucket-profile', 'Label classic-profile', 'Label fine_grained-profile' ), array_map( static fn ( BlueprintCredential $c ): string => $c->label, $captured->credentials ) );
		self::assertSame( array( 'one/one.php', 'three/three.php', 'two/two.php', 'example-theme' ), array_map( static fn ( BlueprintPackage $p ): string => $p->identifier, $captured->packages ) );

		$password = null;
		$captured = null;
		$this->set_json_export_post( array( 'packages' => array( 'plugin' => array( 'one/one.php' ) ) ) );
		$controller->handle_export();
		self::assertInstanceOf( PackageBlueprint::class, $captured );
		self::assertSame( array(), $captured->credentials );
	}

	/** @return iterable<string, array{string, mixed}> */
	public static function invalid_export_selections(): iterable {
		yield 'packages: not an array' => array( 'packages', 'example/example.php' );
		yield 'packages: empty' => array( 'packages', array() );
		yield 'packages: unknown group' => array( 'packages', array( 'vendor' => array( 'example/example.php' ) ) );
		yield 'packages: non-list group' => array( 'packages', array( 'plugin' => array( 'chosen' => 'example/example.php' ) ) );
		yield 'packages: non-string identity' => array( 'packages', array( 'plugin' => array( 7 ) ) );
		yield 'packages: duplicate identity' => array( 'packages', array( 'plugin' => array( 'example/example.php', 'example/example.php' ) ) );
		yield 'packages: over bound' => array( 'packages', array( 'plugin' => array_map( static fn ( int $i ): string => 'example-' . $i . '/example.php', range( 0, PackageBlueprint::MAX_PACKAGES ) ) ) );
		yield 'credentials: scalar root' => array( 'credentials', 'gh' );
		yield 'credentials: invalid provider' => array( 'credentials', array( 'GitHub' => array( 'valid-profile' ) ) );
		yield 'credentials: scalar provider selection' => array( 'credentials', array( 'gh' => 'valid-profile' ) );
		yield 'credentials: empty provider selection' => array( 'credentials', array( 'gh' => array() ) );
		yield 'credentials: associative provider selection' => array( 'credentials', array( 'gh' => array( 'profile' => 'valid-profile' ) ) );
		yield 'credentials: constant profile' => array( 'credentials', array( 'gh' => array( SecretsFile::CONSTANT_PROFILE ) ) );
		yield 'credentials: malformed profile' => array( 'credentials', array( 'gh' => array( 'invalid profile' ) ) );
		yield 'credentials: duplicate profile' => array( 'credentials', array( 'gh' => array( 'valid-profile', 'valid-profile' ) ) );
		yield 'credentials: over bound' => array( 'credentials', array( 'gh' => array_map( static fn ( int $i ): string => 'profile_' . $i, range( 0, PackageBlueprint::MAX_CREDENTIALS ) ) ) );
	}

	#[DataProvider( 'invalid_export_selections' )]
	public function test_export_rejects_malformed_package_and_credential_selections( string $field, mixed $value ): void {
		$this->set_json_export_post( array( $field => $value ) );
		$result = $this->export_controller()->handle_export();
		self::assertSame( array( 400, 'The selected packages or repository credentials changed or are invalid. Reload this page and try again.' ), array( $result['status'] ?? null, $result['data']['message'] ?? null ) );
	}

	// --- C5: Native No-JS HTTP method guard, atomic pre-flight refusal & switched-ZIP guard ---

	public function test_native_no_js_method_guard_atomic_preflight_refusal_and_exact_apply(): void {
		list( $file, $controller, $secrets, $lookups, $pub_pkg, $mgmt_pkg ) = $this->mixed_native_fixture();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = array( 'action' => PortabilityController::APPLY_ACTION );
		self::assertSame( array(), $controller->handle_native_request() );

		$import = array( 0 => self::decision( 'import', '' ) );
		$lookup = static fn ( string $a = 'target', string $t = 'saved-profile', ?string $nonce = null ): array => array( 0 => self::lookup_decision( $a, $t, '', $nonce ) );

		$this->set_uploaded_blueprint( $file );
		$updated      = $this->native_post(
			$controller,
			PortabilityController::PREVIEW_ACTION,
			array(
				'preview_nonce'           => 'preview-nonce',
				'password'                => self::PASSWORD,
				'selected_rows_submitted' => '1',
				'selected_rows'           => array( '1' ),
				'credential_decisions'    => $import,
				'lookup_decisions'        => $lookup(),
			)
		);
		$rows         = is_array( $updated['portability_native_review_rows'] ?? null ) ? $updated['portability_native_review_rows'] : array();
		$r0_nonce     = (string) ( $rows[0]['review_nonce'] ?? '' );
		$r1_nonce     = (string) ( $rows[1]['review_nonce'] ?? '' );
		$lookup_nonce = self::extract_attr( (string) ( $updated['portability_native_review_html'] ?? '' ), '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/' );
		self::assertTrue( (bool) ( $rows[1]['credential_recovery'] ?? false ) );

		$base_apply = array(
			'nonce'                => 'apply-nonce',
			'password'             => self::PASSWORD,
			'selected_rows'        => array( '1' ),
			'row_actions'          => array( 'adopt', 'managed' ),
			'row_review_nonces'    => array( $r0_nonce, $r1_nonce ),
			'credential_decisions' => $import,
			'lookup_decisions'     => $lookup( nonce: $lookup_nonce ),
		);
		foreach ( array(
			array( 'changed lookup choice', 'Public repository lookup “Mixed PAT”', array( '1' ), array( $r0_nonce, $r1_nonce ), $lookup( 'import', '', $lookup_nonce ) ),
			array( 'missing lookup nonce', 'Public repository lookup “Mixed PAT”', array( '1' ), array( $r0_nonce, $r1_nonce ), $lookup() ),
			array( 'invalid lookup nonce', 'Public repository lookup “Mixed PAT”', array( '0', '1' ), array( $r0_nonce, $r1_nonce ), $lookup( nonce: 'invalid-lookup-nonce' ) ),
			array( 'invalid row nonce', 'Managed Plugin (zeta/zeta.php)', array( '1' ), array( $r0_nonce, 'invalid-row-nonce' ), $lookup( nonce: $lookup_nonce ) ),
			array( 'missing row nonce', 'Public Plugin (alpha/alpha.php)', array( '0', '1' ), array( 1 => $r1_nonce ), $lookup( nonce: $lookup_nonce ) ),
		) as list( $case, $label, $sel, $rnonces, $ldec ) ) {
			$results = $this->native_post(
				$controller,
				PortabilityController::APPLY_ACTION,
				array(
					'selected_rows'     => $sel,
					'row_review_nonces' => $rnonces,
					'lookup_decisions'  => $ldec,
				) + $base_apply
			)['portability_native_apply_results'] ?? array();
			self::assertCount( 1, is_array( $results ) ? $results : array(), $case );
			self::assertSame( array( $label, 'skipped', 0, null ), array( $results[0]['label'] ?? null, $results[0]['status'] ?? null, $secrets->import_calls, $lookups->get( 'gh' ) ), $case );
			self::assertStringContainsString( 'No changes were applied. Update the review before applying.', (string) ( $results[0]['message'] ?? '' ), $case );
		}

		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $pub_pkg, $mgmt_pkg ), array( $this->blueprint_credential( 'gh', 'Replacement PAT', 'ghp_' . str_repeat( 'z', 36 ), array( $mgmt_pkg ), 'classic', array( 'owner' => '' ), true ) ) ),
			function () use ( $base_apply, $controller, $lookups, $secrets ): void {
				$switched = $this->native_post( $controller, PortabilityController::APPLY_ACTION, $base_apply )['portability_native_apply_results'] ?? array();
				self::assertSame( array( array( 'skipped', 'skipped' ), 0, null ), array( array_column( is_array( $switched ) ? $switched : array(), 'status' ), $secrets->import_calls, $lookups->get( 'gh' ) ) );
			},
			self::PASSWORD
		);
		$this->set_uploaded_blueprint( $file );
		$applied = $this->native_post( $controller, PortabilityController::APPLY_ACTION, $base_apply )['portability_native_apply_results'] ?? array();
		self::assertSame( array( array( 'credential_available', 'lookup_set' ), array( 'Managed Plugin (zeta/zeta.php)', 'Public repository lookup “Mixed PAT”' ), 'saved-profile', 1 ), array( array_column( is_array( $applied ) ? $applied : array(), 'status' ), array_column( is_array( $applied ) ? $applied : array(), 'label' ), $lookups->get( 'gh' ), $secrets->import_calls ) );
	}

	// --- C6: staged_export_bytes() & archive_bytes() custody probes ---

	public function test_export_reads_the_complete_bounded_archive_before_sending_download_headers(): void {
		$path = $this->make_temp_file( 'ran-booster-controller-archive-', 'complete-archive-bytes' );
		self::assertSame( 'complete-archive-bytes', $this->invoke_private( $this->make_controller(), 'archive_bytes', $path ) );
		$GLOBALS['ran_booster_repository_admin_file_read'] = static fn (): string => 'short';
		self::assert_throws( InvalidArgumentException::class, fn (): mixed => $this->invoke_private( $this->make_controller(), 'archive_bytes', $path ) );
		$GLOBALS['ran_booster_repository_admin_file_read'] = false;
		self::assert_throws( InvalidArgumentException::class, fn (): mixed => $this->invoke_private( $this->make_controller(), 'archive_bytes', $path ) );
	}

	public function test_failed_archive_read_returns_a_controller_error_and_removes_the_temporary_zip(): void {
		$this->set_json_export_post();
		$staged_path                                       = '';
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$staged_path ): false {
			$staged_path = $path;
			return false;
		};
		list( $result, $lines )                            = $this->capture_logs( fn (): mixed => $this->export_controller()->handle_export() );
		self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"archive_read","http_status":"500","exception_class":"InvalidArgumentException","exception_code":"0"}' ), $lines );
		self::assertSame( array( false, 500, 'Booster could not read the Blueprint ZIP. Try again.', array() ), array( $result['success'], $result['status'], $result['data']['message'], $this->export_activity?->inserted ) );
		self::assertNotSame( '', $staged_path );
		self::assertFileDoesNotExist( $staged_path );
		self::assertDirectoryDoesNotExist( dirname( $staged_path ) );
	}

	public function test_package_only_export_uses_a_fresh_private_directory_resolves_symlinks_and_cleans_up_without_sodium(): void {
		$directories = array();
		$blueprint   = new PackageBlueprint( array( $this->blueprint_package() ) );
		$controller  = $this->export_controller();
		$GLOBALS['ran_booster_repository_admin_file_read']    = function ( string $path ) use ( &$directories, $blueprint ): string|false {
			$directory     = dirname( $path );
			$directories[] = $directory;
			self::assertSame( array( realpath( sys_get_temp_dir() ), 0700, $blueprint->canonical_json() ), array( dirname( $directory ), fileperms( $directory ) & 0777, ( new BlueprintArchive() )->read_from( $path, null )->canonical_json() ) );
			return $this->read_temp_file( $path );
		};
		$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		for ( $export = 0; $export < 2; ++$export ) {
			$this->assert_staged_zip( $controller, $blueprint );
			self::assertDirectoryDoesNotExist( $directories[ $export ] );
		}
		self::assertNotSame( $directories[0], $directories[1] );

		$target = $this->make_temp_dir( 'ran-booster-canonical-root-' );
		$alias  = $this->track_temp_path( sys_get_temp_dir() . '/ran-booster-alias-root-' . bin2hex( random_bytes( 4 ) ) );
		self::assertTrue( symlink( $target, $alias ) );
		$staged_dir = $this->stage_into_dir( $alias . '/', $blueprint );
		self::assertSame( realpath( $target ), dirname( $staged_dir ) );
		self::assertDirectoryDoesNotExist( $staged_dir );
	}

	public function test_export_refuses_an_unavailable_temporary_root_without_staging_elsewhere(): void {
		$this->set_json_export_post();
		$GLOBALS['ran_booster_repository_admin_file_read'] = false;
		$roots      = array( sys_get_temp_dir() . '/ran-booster-missing-' . bin2hex( random_bytes( 4 ) ) . '/' );
		$restricted = array( $this->make_temp_dir( 'ran-booster-restricted-', 0500 ), $this->make_temp_dir( 'ran-booster-restricted-', 0600 ) );
		if ( ! is_writable( $restricted[0] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Native fixture probe.
			$roots[] = $restricted[0] . '/';
		}
		if ( ! is_readable( $restricted[1] . '/.' ) ) {
			$roots[] = $restricted[1] . '/';
		}
		$link = $this->track_temp_path( sys_get_temp_dir() . '/blueprint-broken-root-link-' . bin2hex( random_bytes( 4 ) ) );
		self::assertTrue( symlink( sys_get_temp_dir() . '/blueprint-missing-target-' . bin2hex( random_bytes( 4 ) ), $link ) );
		$shared = $this->make_temp_dir( 'blueprint-unsafe-root-' );
		$this->chmod_path( $shared, 0777 );
		array_push( $roots, $link . '/', $shared );
		list( , $lines ) = $this->capture_logs(
			fn (): null => self::assert_no_php_warnings(
				function () use ( $roots ): null {
					foreach ( $roots as $root ) {
						$GLOBALS['ran_booster_repository_admin_temp_dir'] = $root;
						$r = $this->export_controller()->handle_export();
						self::assertSame( array( 500, 'Booster could not create the Blueprint ZIP. Try again.' ), array( $r['status'], $r['data']['message'] ) );
					}
					return null;
				}
			)
		);
		self::assertSame( array_fill( 0, count( $roots ), '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"temp_dir","http_status":"500"}' ), $lines );
	}

	public function test_export_succeeds_under_site_scoped_open_basedir(): void {
		$outer = $this->make_temp_dir( 'ran-booster-open-basedir-' );
		$root  = (string) realpath( self::make_dir( $outer . '/site-tmp' ) );
		$space = (string) realpath( self::make_dir( $outer . '/site-tmp ' ) );
		$bad   = self::make_dir( $root . '/unsafe-777' );
		$this->chmod_path( $bad, 0777 );
		$actual = $this->run_staged_export_probe(
			'function get_temp_dir(): string { return $GLOBALS[\'probe_temp_dir\']; }',
			'$w = array(); set_error_handler( static function ( int $l, string $m ) use ( &$w ): bool { $w[] = $l . \':\' . $m; return true; }, E_WARNING | E_NOTICE ); $stage = static function ( string $d ) use ( $method, $controller, $blueprint ): bool { $GLOBALS[\'probe_temp_dir\'] = $d . \'/\'; $s = \'temp_dir\'; $b = $method->invokeArgs( $controller, array( $blueprint, null, &$s ) ); return is_string( $b ) && str_starts_with( $b, \'PK\' ) && array() === glob( $d . \'/ran-booster-blueprint-*\' ); }; $ok = $stage( $argv[2] ); $sp = $stage( $argv[4] ); $GLOBALS[\'probe_temp_dir\'] = $argv[3] . \'/\'; $bs = \'temp_dir\'; $ref = false; try { $method->invokeArgs( $controller, array( $blueprint, null, &$bs ) ); } catch ( \InvalidArgumentException ) { $ref = \'temp_dir\' === $bs; } echo json_encode( array( $ok, $sp, $ref, $w ) );',
			array( $root, $bad, $space ),
			array( 'open_basedir=' . $root . PATH_SEPARATOR . $space . PATH_SEPARATOR . (string) realpath( dirname( __DIR__, 2 ) ) )
		);
		self::assertSame( array( true, true, true, array() ), $actual );
	}

	public function test_export_evaluates_configured_posix_root_instead_of_discarding_slash(): void {
		$actual = $this->run_staged_export_probe(
			'function get_temp_dir(): string { return \'/\'; } function lstat( string $p ): array|false { $GLOBALS[\'probe_lstats\'][] = $p; return \lstat( $p ); } function mkdir( string $d, int $m = 0777, bool $r = false ): bool { unset( $m, $r ); $GLOBALS[\'probe_mkdirs\'][] = $d; return false; }',
			'$GLOBALS[\'probe_lstats\'] = array(); $GLOBALS[\'probe_mkdirs\'] = array(); $s = \'temp_dir\'; $f = false; try { $method->invokeArgs( $controller, array( $blueprint, null, &$s ) ); } catch ( \InvalidArgumentException ) { $f = \'temp_dir\' === $s; } echo json_encode( array( $f, $GLOBALS[\'probe_lstats\'], 1 === count( $GLOBALS[\'probe_mkdirs\'] ) && 1 === preg_match( \'/^\\/ran-booster-blueprint-[0-9a-f]{32}$/D\', $GLOBALS[\'probe_mkdirs\'][0] ) ) );'
		);
		self::assertSame( array( true, array( '/' ), true ), $actual );
	}

	public function test_export_preserves_literal_posix_backslash_in_root_and_open_basedir(): void {
		if ( 'Windows' === PHP_OS_FAMILY || '\\' === DIRECTORY_SEPARATOR ) {
			self::markTestSkipped( 'Backslash is a path separator on Windows.' );
		}
		$outer               = $this->make_temp_dir( 'ran-booster-backslash-' );
		$canonical_sibling   = (string) realpath( self::make_dir( $outer . '/ending' ) );
		$canonical_backslash = (string) realpath( self::make_dir( $outer . '/ending\\' ) );
		$staged_dir          = $this->stage_into_dir( $canonical_backslash . '/', new PackageBlueprint( array( $this->blueprint_package() ) ) );
		self::assertSame( $canonical_backslash, dirname( $staged_dir ) );
		self::assertDirectoryDoesNotExist( $staged_dir );

		$observe_ns    = 'function file_get_contents( string $f ): string|false { $GLOBALS[\'o\'] = array( is_file( $f ), $f, dirname( $f ), dirname( dirname( $f ) ) ); return \file_get_contents( $f ); }';
		$observe_body  = '$step = \'temp_dir\'; $bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) ); $o = $GLOBALS[\'o\'] ?? array( false, \'\', \'\', \'\' ); echo json_encode( array( is_string( $bytes ) && str_starts_with( $bytes, \'PK\' ), $o[0], $o[3], \'\' !== $o[1] && ! file_exists( $o[1] ) && ! is_dir( $o[2] ), array() === array_values( array_diff( (array) scandir( $argv[2] ), array( \'.\', \'..\' ) ) ) && array() === array_values( array_diff( (array) scandir( $argv[3] ), array( \'.\', \'..\' ) ) ) ) );';
		$precedence_ns = "function get_temp_dir(): string { if ( function_exists( 'sys_get_temp_dir' ) ) { \$t = sys_get_temp_dir(); if ( is_dir( \$t ) && is_writable( \$t ) ) { return rtrim( \$t, '/\\\\' ) . '/'; } } \$t = ini_get( 'upload_tmp_dir' ); return ( is_string( \$t ) && is_dir( \$t ) && is_writable( \$t ) ) ? rtrim( \$t, '/\\\\' ) . '/' : '/tmp/'; }\n" . $observe_ns;

		self::assertSame( array( true, true, $canonical_backslash, true, true ), $this->run_staged_export_probe( "function get_temp_dir(): string { return rtrim( (string) constant( 'WP_TEMP_DIR' ), '/\\\\' ) . '/'; }\n" . $observe_ns, "define( 'WP_TEMP_DIR', \$argv[2] );\n" . $observe_body, array( $canonical_backslash, $canonical_sibling ), array( 'open_basedir=' . $canonical_backslash . PATH_SEPARATOR . $canonical_sibling . PATH_SEPARATOR . (string) realpath( dirname( __DIR__, 2 ) ) ) ) );
		foreach ( array( array( array( 'sys_temp_dir=' . $canonical_sibling, 'upload_tmp_dir=' . $canonical_backslash ), $canonical_sibling ), array( array( 'disable_functions=sys_get_temp_dir', 'upload_tmp_dir=' . $canonical_backslash ), $canonical_backslash ) ) as list( $ini, $parent ) ) {
			self::assertSame( array( true, true, $parent, true, true ), $this->run_staged_export_probe( $precedence_ns, $observe_body, array( $canonical_backslash, $canonical_sibling ), $ini ) );
		}
	}

	#[TestWith( array( true ), 'cleanup fails after archive read' )]
	#[TestWith( array( false ), 'read and cleanup both fail' )]
	public function test_export_reports_archive_cleanup_and_refuses_delivery_when_staging_cleanup_fails( bool $read_succeeds ): void {
		$this->set_json_export_post();
		$staged_dir                                        = '';
		$GLOBALS['ran_booster_repository_admin_file_read'] = function ( string $path ) use ( &$staged_dir, $read_succeeds ): string|false {
			$staged_dir = $this->track_temp_path( dirname( $path ) );
			self::make_dir( $staged_dir . '/blocker' );
			return $read_succeeds ? $this->read_temp_file( $path ) : false;
		};
		list( $result, $lines )                            = $this->capture_logs( fn (): mixed => self::assert_no_php_warnings( fn (): mixed => $this->export_controller()->handle_export() ) );
		self::assertSame( array( 500, 'Booster could not create the Blueprint ZIP. Try again.' ), array( $result['status'], $result['data']['message'] ) );
		self::assertDirectoryExists( $staged_dir );
		self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"archive_cleanup","http_status":"500","exception_class":"InvalidArgumentException","exception_code":"0"}' ), $lines );
	}

	public function test_export_refuses_delivery_when_staging_directory_loses_private_mode_or_vanishes(): void {
		$probe    = $this->make_temp_dir( 'ran-booster-identity-probe-' );
		$expected = lstat( $probe );
		self::assertIsArray( $expected );
		self::assert_no_php_warnings(
			function () use ( $probe, $expected ): void {
				self::assertSame( 'private', $this->invoke_private( PortabilityController::class, 'directory_identity_state', $probe, $expected ) );
				$this->chmod_path( $probe, 0750 );
				self::assertSame( 'widened', $this->invoke_private( PortabilityController::class, 'directory_identity_state', $probe, $expected ) );
				self::remove_tree( $probe );
				self::assertSame( 'mismatch', $this->invoke_private( PortabilityController::class, 'directory_identity_state', $probe, $expected ) );
			}
		);

		$this->set_json_export_post();
		$staged_dir                                        = '';
		$GLOBALS['ran_booster_repository_admin_file_read'] = function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir = $this->track_temp_path( dirname( $path ) );
			$this->chmod_path( $staged_dir, 0750 );
			return $this->read_temp_file( $path );
		};
		self::assertSame( 500, $this->export_controller()->handle_export()['status'] );
		self::assertNotSame( '', $staged_dir );
		self::assertDirectoryDoesNotExist( $staged_dir );
	}

	public function test_export_enforces_root_ownership_when_posix_geteuid_is_disabled(): void {
		$root   = (string) realpath( $this->make_temp_dir( 'ran-booster-no-posix-' ) );
		$actual = $this->run_staged_export_probe(
			'function get_temp_dir(): string { return $GLOBALS[\'probe_temp_dir\']; } function lstat( string $p ): array|false { $s = \lstat( $p ); if ( is_array( $s ) && ( $GLOBALS[\'foreign\'] ?? \'\' ) === $p ) { ++$s[\'uid\']; } return $s; }',
			'$GLOBALS[\'probe_temp_dir\'] = $argv[2] . \'/\'; $step = \'temp_dir\'; $bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) ); $ok = is_string( $bytes ) && str_starts_with( $bytes, \'PK\' ) && array() === glob( $argv[2] . \'/ran-booster-blueprint-*\' ); $GLOBALS[\'foreign\'] = $argv[2]; $fstep = \'temp_dir\'; $ref = false; try { $method->invokeArgs( $controller, array( $blueprint, null, &$fstep ) ); } catch ( \InvalidArgumentException ) { $ref = \'temp_dir\' === $fstep && array() === glob( $argv[2] . \'/ran-booster-blueprint-*\' ); } echo json_encode( array( ! function_exists( \'posix_geteuid\' ), $ok, $ref ) );',
			array( $root ),
			array( 'disable_functions=posix_geteuid' )
		);
		self::assertSame( array( true, true, true ), $actual );
	}

	public function test_export_preserves_package_only_exports_on_windows_without_relaxing_credential_custody(): void {
		$root   = (string) realpath( $this->make_temp_dir( 'ran-booster-win-model-' ) );
		$actual = $this->run_staged_export_probe(
			<<<'PHP'
	function get_temp_dir(): string { return $GLOBALS['probe_temp_dir']; }
	function lstat( string $p ): array|false {
		if ( ( $GLOBALS['unstatable'] ?? '' ) === $p ) { return false; }
		$s = \lstat( $p );
		if ( is_array( $s ) && 0040000 === ( $s['mode'] & 0170000 ) ) {
			$s['mode'] = 0040777; $s['uid'] = 0;
			if ( ! empty( $GLOBALS['zero'] ) && str_contains( basename( $p ), 'ran-booster-blueprint-' ) ) { $s['dev'] = 0; $s['ino'] = 0; }
		}
		return $s;
	}
PHP,
			<<<'PHP'
	$creds = new \RAN\Portability\PackageBlueprint( array( $package ), array( new \RAN\Portability\BlueprintCredential( 'gh', 'Token', 'token', array(), 'secret-value-for-test', array( array( 'type' => 'plugin', 'identifier' => 'example/example.php' ) ) ) ) );
	$GLOBALS['probe_temp_dir'] = $argv[2] . '/';
	$ref = static function ( \RAN\Portability\PackageBlueprint $bp, ?string $pw, bool $win ) use ( $method, $controller, $argv ): bool {
		$step = 'temp_dir';
		try { $method->invokeArgs( $controller, array( $bp, $pw, &$step, $win ) ); return false; } catch ( \InvalidArgumentException ) { return 'temp_dir' === $step && array() === glob( $argv[2] . '/ran-booster-blueprint-*' ); }
	};
	$GLOBALS['unstatable'] = dirname( $argv[2] ); $step = 'temp_dir'; $bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step, true ) );
	$ok = is_string( $bytes ) && str_starts_with( $bytes, 'PK' ) && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	unset( $GLOBALS['unstatable'] );
	$GLOBALS['zero'] = true; $zref = $ref( $blueprint, null, true );
	$zstate = 'mismatch' === ( new \ReflectionClass( \RAN\Admin\PortabilityController::class ) )->getMethod( 'directory_identity_state' )->invoke( null, $argv[2], array( 'dev' => 0, 'ino' => 0, 'uid' => 0, 'mode' => 0040777 ), false );
	unset( $GLOBALS['zero'] );
	echo json_encode( array( $ok, $zref, $zstate, $ref( $creds, 'correct-horse-battery-staple', true ), $ref( $blueprint, null, false ) ) );
PHP,
			array( $root )
		);
		self::assertSame( array( true, true, true, true, true ), $actual );
	}

	// --- C7: record_export(), export_names(), ActivityStore::discard_output() isolation ---

	public function test_record_export_stores_site_row_with_counts_redacted_labels_prefix_budgets_and_token_skipping(): void {
		$pkg = static fn ( string $t, string $id, string $name, string $p = 'gh' ): BlueprintPackage => new BlueprintPackage( $t, $id, $name, $p, 'repository-id', 'owner/repository', 'main', null );
		$db1 = new ActivityConnection();
		self::assertSame( array( '[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":2,"theme_count":1,"credential_count":0}' ), $this->record_export( new PackageBlueprint( array( $pkg( 'plugin', 'one/one.php', 'Alpha' ), $pkg( 'plugin', 'two/two.php', 'Beta' ), $pkg( 'theme', 'three', 'Gamma' ) ) ), $db1 ) );
		$f1 = $this->assert_one_site_row( $db1 );
		$d1 = DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( $f1 ) );
		self::assertSame( array( 0, "Alpha\x1FBeta", 'Gamma', 2, 1, '2 (Alpha and Beta)', '1 (Gamma)', '0' ), array( $f1['credential_count'], $f1['exported_plugins'], $f1['exported_themes'], $f1['plugin_count'], $f1['theme_count'], $d1['Plugins'], $d1['Themes'], $d1['Credentials'] ) );

		$db2    = new ActivityConnection();
		$p1     = $pkg( 'plugin', 'one/one.php', 'Alpha', 'gh' );
		$p3     = $pkg( 'plugin', 'three/three.php', 'Gamma', 'bb' );
		$lines2 = $this->record_export( new PackageBlueprint( array( $p1, $pkg( 'theme', 'two', 'Beta', 'gh' ), $p3 ), array( $this->blueprint_credential( 'gh', 'Work account', 'secret-alpha-canary', array( $p1 ), 'api-key' ), $this->blueprint_credential( 'bb', 'token: hidden-label-canary', 'secret-beta-canary', array( $p3 ), 'api-key' ) ) ), $db2 );
		$f2     = $this->assert_one_site_row( $db2 );
		self::assertSame( array( 2, 'Work account', "Alpha\x1FGamma", 'Beta', '2 (Work account and 1 more)' ), array( $f2['credential_count'], $f2['exported_credentials'], $f2['exported_plugins'], $f2['exported_themes'], DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( $f2 ) )['Credentials'] ) );
		self::assert_omits_all( (string) wp_json_encode( array( $lines2, $db2->inserted, $db2->prepared ) ), array( 'secret-', 'hidden-label-canary', 'one/one.php', 'three/three.php', 'owner/repository', 'repository-id' ) );
		self::assert_omits_all( implode( "\n", $lines2 ), array( 'Alpha', 'Beta', 'Gamma', 'Work account' ) );

		$db3   = new ActivityConnection();
		$pkgs  = array();
		$creds = array();
		for ( $i = 0; $i < 40; ++$i ) {
			$name    = 'Ünïcödé 插件 ' . $i . ' ' . str_repeat( '名', 40 );
			$p       = $pkg( 'plugin', 'plugin-' . $i . '/plugin.php', $name );
			$pkgs[]  = $p;
			$pkgs[]  = $pkg( 'theme', 'theme-' . $i, $name );
			$creds[] = $this->blueprint_credential( 'gh', mb_substr( $name, 0, 40 ), 'secret-' . $i, array( $p ), 'api-key' );
		}
		$this->record_export( new PackageBlueprint( $pkgs, $creds ), $db3 );
		$f3  = $this->assert_one_site_row( $db3 );
		$enc = (string) wp_json_encode( $f3 );
		self::assertLessThanOrEqual( 4096, strlen( $enc ) );
		foreach ( array( 'exported_plugins', 'exported_themes', 'exported_credentials' ) as $key ) {
			self::assertIsString( $f3[ $key ] );
			self::assertLessThanOrEqual( 1300, strlen( (string) wp_json_encode( $f3[ $key ] ) ) );
			self::assertLessThan( 40, count( explode( "\x1F", $f3[ $key ] ) ) );
		}
		foreach ( DeploymentOutcomeMessage::activity_facts( $enc ) as $value ) {
			self::assertMatchesRegularExpression( '/\A40 \(Ünïcödé .* and \d+ more\)\z/u', $value );
		}

		// Prefix order + skipping token shapes while keeping ordinary punctuation/URLs/emails.
		$long     = static fn ( string $w ): string => trim( str_repeat( $w . ' ', 31 ) );
		$packages = array_merge(
			array( $pkg( 'plugin', 'one/one.php', 'Alpha' ) ),
			array_map( static fn ( string $w ): BlueprintPackage => $pkg( 'plugin', $w . '/' . $w . '.php', $long( $w ) ), array( 'bravo', 'charl', 'delta', 'echoo', 'foxtr', 'golfy', 'hotel' ) ),
			array( $pkg( 'plugin', 'eight/eight.php', 'Zed' ), $pkg( 'theme', 'zero', '0' ) )
		);
		$t_creds  = array();
		foreach ( array( 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'Docs https://example.com', 'team@example.com', 'Work account' ) as $i => $label ) {
			$t_creds[] = $this->blueprint_credential( 'gh', $label, 'secret-' . $i, array( $packages[ $i ] ), 'api-key' );
		}
		$db4 = new ActivityConnection();
		$this->record_export( new PackageBlueprint( $packages, $t_creds ), $db4 );
		$f4 = $this->assert_one_site_row( $db4 );
		self::assertSame( array( 'Alpha', $long( 'bravo' ), $long( 'charl' ), $long( 'delta' ), $long( 'echoo' ), $long( 'foxtr' ), $long( 'golfy' ) ), explode( "\x1F", $f4['exported_plugins'] ) );
		self::assertSame( array( '0', "Docs https://example.com\x1Fteam@example.com\x1FWork account" ), array( $f4['exported_themes'], $f4['exported_credentials'] ) );

		$ordinary = array( 'Health Check & Troubleshooting', 'Basic Theme', 'WooCommerce MailChimp', 'A/B Testing', 'Import/Export', 'Staging & Production', 'Plugin | Pro', '[Staging] GitHub', 'Café Menu' );
		$tokens   = array( 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'github_pat_11ABCDEFG0123456789abcdef', 'sk_live_abcdefghijklmnop1234', str_repeat( '0123456789', 4 ) );
		$pkgs5    = array();
		foreach ( array_merge( $ordinary, $tokens ) as $i => $name ) {
			$pkgs5[] = $pkg( 'plugin', 'plugin-' . $i . '/plugin.php', $name );
		}
		$db5 = new ActivityConnection();
		$this->record_export( new PackageBlueprint( $pkgs5 ), $db5 );
		$f5 = $this->assert_one_site_row( $db5 );
		self::assertSame( array( $ordinary, 13 ), array( explode( "\x1F", $f5['exported_plugins'] ), $f5['plugin_count'] ) );
	}

	public function test_export_activity_write_failure_and_listener_output_never_corrupt_zip_stream(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$blueprint                               = new PackageBlueprint( array( $this->blueprint_package() ) );
		$failing_db                              = new InMemoryWpdb();
		$failing_db->handle_query                = static fn (): int => 1;
		$failing_db->handle_insert               = static function (): never {
			echo '<div id="error">DB error</div>';
			throw new RuntimeException( 'Database unavailable.', 2006 );
		};
		$run_buffered                            = function ( string $bytes, callable $op ): array {
			return $this->capture_logs(
				static function () use ( $bytes, $op ): array {
					$level = ob_get_level();
					ob_start();
					echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Stands in for emitted ZIP bytes.
					try {
						$op();
					} finally {
						$out = array( ob_get_level() - $level, (string) ob_get_clean() );
					}
					return $out;
				}
			);
		};
		$finished_log                            = '[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":1,"theme_count":0,"credential_count":0}';
		self::assertSame( array( array( 1, 'ZIP-BYTES' ), array( '[ran-booster] Blueprint export Activity not recorded. {"operation":"portability_export","step":"activity","exception_class":"RuntimeException","exception_code":"2006"}', $finished_log ) ), $run_buffered( 'ZIP-BYTES', fn (): mixed => $this->invoke_private( $this->make_controller( activity: new ActivityStore( $failing_db, 'test_activity' ) ), 'record_export', $blueprint ) ) );

		$make_recording = function (): PortabilityController {
			$db               = new ActivityConnection();
			$db->read_results = array( array( self::activity_row( 'blueprint.export', 'site', 'site', 'succeeded', 'blueprint.exported', str_repeat( 'e', 32 ) ) ) );
			return $this->make_controller( activity: new ActivityStore( $db, 'test_activity' ) );
		};
		$heard          = new ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record['operation'] . ' ' . $record['reason'] );
			echo 'trailing';
			ob_flush();
			throw new DomainException( 'Listener failure.' );
		};
		$zip = 'ZIP-BYTES' . "PK\x05\x06" . str_repeat( "\0", 18 );
		self::assertSame( array( array( 1, $zip ), array( $finished_log ) ), $run_buffered( $zip, fn (): Throwable => self::assert_throws( DomainException::class, fn (): mixed => $this->invoke_private( $make_recording(), 'record_export', $blueprint ) ) ) );
		self::assertSame( array( 'blueprint.export blueprint.exported' ), $heard->getArrayCopy() );

		$heard_held = new ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static fn ( array $r ) => $heard_held->append( $r['operation'] . ' ' . $r['reason'] );
		$run_buffered(
			'',
			fn () => ActivityStore::announce_after(
				function () use ( $blueprint, $make_recording, $heard_held ): void {
					$this->invoke_private( $make_recording(), 'record_export', $blueprint );
					self::assertSame( array( 'blueprint.export blueprint.exported' ), $heard_held->getArrayCopy() );
				}
			)
		);
		self::assertCount( 1, $heard_held );
	}

	/** @param array{int, string|null} $shutdown */
	#[TestWith( array( 'unremovable', array( 2, null ) ), 'unremovable buffer' )]
	#[TestWith( array( 'own handler', array( 1, 'Handler failure.' ) ), 'buffer with own handler' )]
	#[TestWith( array( 'held, then saved', array( 0, null ) ), 'held throws then saved' )]
	#[TestWith( array( 'held', array( 0, null ) ), 'held throws then shutdown' )]
	public function test_nothing_follows_the_export_zip_and_the_listener_exception_escapes_intact( string $buffer, array $shutdown ): void {
		$probe  = "namespace RAN\\Admin { function get_current_user_id(): int { return 0; } function wp_json_encode( mixed \$v ): string|false { return json_encode( \$v ); } }\nnamespace {\n"
			. 'function add_action( string $h, callable $cb, int $p = 10 ): bool { $GLOBALS[\'ran_booster_shutdown\'][] = array( $p, $cb ); return true; }' . "\n"
			. 'require $argv[1] . \'/vendor/autoload.php\'; require $argv[1] . \'/tests/Activity/ActivityWordPressFunctions.php\'; require $argv[1] . \'/tests/Activity/ActivityConnection.php\';' . "\n"
			. 'set_error_handler( static function ( int $l, string $m ): never { throw new \ErrorException( $m, 0, $l ); } );' . "\n"
			. '$GLOBALS[\'ran_booster_activity_options\'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );' . "\n"
			. '$database = new \RAN\Tests\Activity\ActivityConnection(); $database->read_results = array( array( (object) array( \'correlation\' => str_repeat( \'e\', 32 ), \'operation\' => \'blueprint.export\', \'provider\' => \'\', \'subject_type\' => \'site\', \'subject_identity\' => \'site\', \'status\' => \'succeeded\', \'stage\' => \'\', \'reason\' => \'blueprint.exported\', \'actor\' => \'0\', \'started_at\' => \'2026-12-03 10:00:00\', \'completed_at\' => \RAN\Tests\Activity\ActivityConnection::WRITTEN, \'facts\' => \RAN\Tests\Activity\ActivityConnection::WRITTEN, \'provenance\' => \'core\' ) ) );' . "\n"
			. $this->probe_controller_php( 'new \\RAN\\Activity\\ActivityStore( $database, \'test_activity\' )' ) . "\n"
			. <<<'PHP'
	$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $argv ): void {
		$GLOBALS['ran_booster_heard'][] = $record['operation'];
		if ( str_starts_with( $argv[2], 'held' ) ) { echo 'printed'; return; }
		if ( 'unremovable' === $argv[2] ) { ob_start( null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE ); }
		else { ob_start( static function (): never { throw new \RuntimeException( 'Handler failure.' ); } ); }
		echo 'trailing'; throw new \DomainException( 'Listener failure.' );
	};
	add_action( 'shutdown', array( \RAN\Activity\ActivityStore::class, 'announce_at_shutdown' ), PHP_INT_MAX );
	if ( str_starts_with( $argv[2], 'held' ) ) { ( new \ReflectionProperty( \RAN\Activity\ActivityStore::class, 'held' ) )->setValue( null, array( static function (): never { throw new \DomainException( 'Listener failure.' ); } ) ); }
	echo 'ZIP-BYTES'; $caught = null;
	try { \RAN\Activity\ActivityStore::announce_after( static fn () => ( new \ReflectionClass( $controller ) )->getMethod( 'record_export' )->invoke( $controller, new \RAN\Portability\PackageBlueprint( array( new \RAN\Portability\BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'R_example', 'owner/example', 'main', null ) ) ) ) ); } catch ( \Throwable $e ) { $caught = $e; }
	$open = ob_get_level();
	if ( 'held, then saved' === $argv[2] ) { \RAN\Activity\ActivityStore::update_checks_saved( 'update_themes' ); }
	$failure = null; set_error_handler( static fn (): bool => true );
	try {
		for ( $n = ob_get_level(), $i = 0; $i < $n; $i++ ) { ob_end_flush(); }
		usort( $GLOBALS['ran_booster_shutdown'], static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		foreach ( $GLOBALS['ran_booster_shutdown'] as $a ) { ( $a[1] )(); }
	} catch ( \Throwable $e ) { $failure = $e->getMessage(); }
	fwrite( STDERR, json_encode( array( get_debug_type( $caught ), $caught?->getMessage(), null === $caught?->getPrevious(), $open, array( ob_get_level(), $failure ), $GLOBALS['ran_booster_heard'] ?? array() ) ) );
}
PHP;
		$result = $this->run_php_probe( $probe, array( $buffer ), array( 'max_execution_time=20' ) );
		self::assertSame( 'ZIP-BYTES', $result['stdout'] );
		self::assertSame( array( 'DomainException', 'Listener failure.', true, str_starts_with( $buffer, 'held' ) ? 0 : 2, $shutdown, array( 'blueprint.export' ) ), json_decode( $result['stderr'], true, 4, JSON_THROW_ON_ERROR ) );
	}

	public function test_apply_announcement_propagates_listener_exceptions_verbatim_and_delivers_json_on_readback_failure(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$run_fixture                             = function ( ActivityConnection $database, string $cid ): mixed {
			$plugins     = $this->package_repo_stub( PluginRepository::class );
			$themes      = $this->package_repo_stub( ThemeRepository::class );
			$activity    = new ActivityStore( $database, 'test_activity' );
			$coordinator = $this->createMock( DeploymentCoordinator::class );
			$coordinator->expects( self::once() )->method( 'execute_manual' )->willReturnCallback(
				static fn (): array => ActivityStore::announce_after(
					static function () use ( $activity, $cid ): array {
						self::assertTrue( $activity->complete( 1, 'failed', 'provider_unavailable' ) );
						return array(
							'status'         => 'failed',
							'outcome_code'   => 'provider_unavailable',
							'correlation_id' => $cid,
						);
					}
				)
			);
			$catalog    = new ProviderSecretPolicyCatalog();
			$secrets    = new SecretsFile( null, array(), $catalog );
			$registry   = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets ) ) ), $catalog );
			$controller = $this->make_controller( plugins: $plugins, themes: $themes, registry: $registry, secrets: $secrets, operations: $this->package_operations( $plugins, $themes, $coordinator, $activity ), activity: $activity );
			$blueprint  = new PackageBlueprint( array( $this->blueprint_package() ) );
			$nonce      = self::extract_attr( $this->preview_blueprint_html( $controller, $blueprint ), '/<tr data-portability-row="0"[^>]*\sdata-portability-review-nonce="([^"]+)"/' );
			return $this->with_uploaded_blueprint(
				$blueprint,
				static function () use ( $controller, $nonce ): mixed {
					$_POST = self::row_apply_post( 'install', $nonce );
					return $controller->handle_apply();
				}
			);
		};

		$db1               = new ActivityConnection();
		$db1->read_results = array( array( self::activity_row( 'install', 'plugin', 'example/example.php', 'failed', 'provider_unavailable', str_repeat( 'b', 32 ), 'gh', '1', '[]' ) ) );
		$heard             = new ArrayObject();
		$preconstructed    = new DomainException( 'Preconstructed listener failure.' );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard, $preconstructed ): void {
			$heard->append( $record['operation'] . ' ' . $record['status'] . ' ' . $record['reason'] );
			throw $preconstructed;
		};
		list( $caught, $lines1 ) = $this->capture_logs( static fn (): Throwable => self::assert_throws( DomainException::class, static fn (): mixed => $run_fixture( $db1, str_repeat( 'b', 32 ) ) ) );
		self::assertSame( array( $preconstructed, array( 'package.install failed provider_unavailable' ), array( '[ran-booster] Blueprint package apply finished. {"operation":"portability_apply","outcome_code":"failed","state":"none","package_slug":"example"}' ) ), array( $caught, $heard->getArrayCopy(), $lines1 ) );

		$db2               = new ActivityConnection();
		$db2->read_failure = new RuntimeException( 'Activity readback unavailable.' );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function (): void {};
		list( $res, $lines2 ) = $this->capture_logs( static fn (): mixed => $run_fixture( $db2, str_repeat( 'c', 32 ) ) );
		self::assertSame( array( true, 'failed', 2 ), array( $res['success'] ?? null, $res['data']['status'] ?? null, count( $lines2 ) ) );
		self::assertStringNotContainsString( 'Activity readback unavailable.', (string) ( $res['data']['message'] ?? '' ) );
		self::assertStringContainsString( 'Blueprint package apply finished.', $lines2[0] );
		self::assertStringContainsString( 'An Activity action was not fired.', $lines2[1] );
	}

	// --- C8: CredentialAuthority + file_mods_disabled, archive refusals, apply_failure(), linked export 409/wp_die ---

	public function test_export_authority_password_logging_and_sodium_gates(): void {
		$creds = array( 'gh' => array( 'valid-profile' ) );
		$this->set_json_export_post( credentials: $creds, password: 'marker-password-one', confirm: 'marker-password-two' );
		list( $pwd_refusal, $pwd_lines ) = $this->capture_logs( fn (): mixed => $this->export_controller()->handle_export() );
		self::assertSame( array( 400, array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"password","http_status":"400"}' ), array() ), array( $pwd_refusal['status'] ?? null, $pwd_lines, $this->export_activity?->inserted ) );

		$this->set_json_export_post( credentials: $creds, password: 'too-short-password' );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$no_auth = $this->export_controller()->handle_export();
		self::assertSame( array( 403, 'You do not have permission to export repository credentials.', array() ), array( $no_auth['status'], $no_auth['data']['message'], $this->export_activity?->inserted ) );
		unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		self::assertSame( 400, $this->export_controller()->handle_export()['status'] );

		$this->set_json_export_post();
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$GLOBALS['ran_booster_repository_admin_file_read']    = false;
		self::assertSame( 500, $this->export_controller()->handle_export()['status'] );

		unset( $GLOBALS['ran_booster_repository_admin_capabilities'], $GLOBALS['ran_booster_repository_admin_file_read'] );
		$this->set_json_export_post( credentials: $creds, password: self::PASSWORD );
		$secrets    = new PortabilityReadinessSpySecretsFile( false );
		$controller = $this->export_controller( $secrets );
		$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		list( $no_sodium, $sodium_lines )                     = $this->capture_logs( static fn (): mixed => $controller->handle_export() );
		unset( $GLOBALS['ran_booster_test_without_blueprint_sodium'] );
		self::assertSame( array( 503, 'Enable the PHP Sodium extension to use Blueprints that include credentials.', 0, array(), array( '[ran-booster] Blueprint archive refused. {"operation":"portability_archive","outcome_code":"sealing_unavailable"}' ) ), array( $no_sodium['status'] ?? null, $no_sodium['data']['message'] ?? null, $secrets->readiness_checks, $secrets->material_reads, $sodium_lines ) );
		self::assertSame( array( 409, 1 ), array( $controller->handle_export()['status'], $secrets->readiness_checks ) );
	}

	#[TestWith( array( 'missing_sodium', 'Enable the PHP Sodium extension to use Blueprints that include credentials.', 'Enable the PHP Sodium extension to use Blueprints that include credentials.' ), 'missing sodium' )]
	#[TestWith( array( 'legacy_zip', 'This Blueprint uses an older format and must be exported again.', 'This Blueprint uses an older format and must be exported again.' ), 'legacy zip encryption' )]
	#[TestWith( array( 'malformed_sealed', 'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.', 'Booster could not apply this package. Review the Blueprint again and check repository access.' ), 'malformed sealed no sodium' )]
	#[TestWith( array( 'wrong_password', 'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.', 'Booster could not apply this package. Review the Blueprint again and check repository access.' ), 'wrong password' )]
	public function test_preview_and_apply_explain_actionable_and_malformed_archive_refusals( string $mode, string $preview_message, string $apply_message ): void {
		if ( 'legacy_zip' === $mode ) {
			if ( ! ZipArchive::isEncryptionMethodSupported( ZipArchive::EM_AES_256, true ) ) {
				self::markTestSkipped( 'This libzip cannot write an AES-256 fixture.' );
			}
			$file = $this->make_temp_file( 'ran-booster-legacy-archive-' );
			$zip  = new ZipArchive();
			self::assertTrue( $zip->open( $file, ZipArchive::OVERWRITE ) && $zip->addFromString( BlueprintArchive::ENTRY, '{}' ) && $zip->setEncryptionName( BlueprintArchive::ENTRY, ZipArchive::EM_AES_256, 'archive-test-password' ) && $zip->close() );
		} elseif ( 'malformed_sealed' === $mode ) {
			$file = $this->track_temp_path( sys_get_temp_dir() . '/ran-booster-malformed-sealed-' . bin2hex( random_bytes( 4 ) ) . '.zip' );
			$zip  = new ZipArchive();
			self::assertTrue( $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) && $zip->addFromString( BlueprintArchive::SEALED_ENTRY, '{}' ) && $zip->close() );
			$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		} else {
			$file = $this->blueprint_archive( $this->credential_blueprint(), self::PASSWORD );
			if ( 'wrong_password' === $mode ) {
				$_POST['password'] = 'wrong-password-value';
			} else {
				$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
			}
		}
		$this->set_uploaded_blueprint( $file );
		$_POST['row']             = '0';
		$secrets                  = new PortabilityReadinessSpySecretsFile( false );
		$controller               = $this->export_controller( $secrets );
		list( $outcomes, $lines ) = $this->capture_logs( static fn (): array => array( $controller->handle_preview(), $controller->handle_apply() ) );
		list( $preview, $apply )  = $outcomes;
		self::assertSame( array( false, 400, $preview_message, true, 'failed', $apply_message ), array( $preview['success'], $preview['status'], $preview['data']['message'], $apply['success'], $apply['data']['status'], $apply['data']['message'] ) );
		if ( 'wrong_password' === $mode ) {
			self::assertSame( array( 0, 0 ), array( $secrets->readiness_checks, $secrets->import_calls ) );
			self::assert_omits_all( (string) wp_json_encode( array( $preview, $apply, $lines ) ), array( 'sentinel-portability-token', 'wrong-password-value' ) );
		}
	}

	public function test_credential_authority_and_file_mods_gates_across_apply_preview_and_native_lookup(): void {
		$controller            = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$denied_msg            = 'You cannot use or import repository credentials on this site. Choose another credential decision.';
		$apply_cases           = array(
			array( false, true, self::decision( 'import' ), 'credential_authority_missing' ),
			array( true, false, self::decision( 'import' ), 'file_mods_disallowed' ),
			array( false, true, self::decision( 'target', 'saved-profile' ), 'credential_authority_missing' ),
		);
		list( , $apply_lines ) = $this->capture_logs(
			fn (): null => $this->with_uploaded_blueprint(
				$this->credential_blueprint(),
				static function () use ( $apply_cases, $controller, $denied_msg ): null {
					$_POST = self::row_apply_post( 'install', password: self::PASSWORD );
					foreach ( $apply_cases as list( $authority, $file_mods, $decision ) ) {
						$GLOBALS['ran_booster_repository_admin_capabilities']    = array( 'activate_plugins' => $authority );
						$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods;
						$_POST['credential_decisions']                           = array( $decision );
						$r = $controller->handle_apply();
						self::assertSame( array( 403, $denied_msg ), array( $r['status'], $r['data']['message'] ) );
					}
					return null;
				},
				self::PASSWORD
			)
		);
		self::assertSame( array_map( static fn ( array $c ): string => '[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"' . $c[3] . '"}', $apply_cases ), $apply_lines );

		$GLOBALS['ran_booster_repository_admin_capabilities']    = array( 'activate_plugins' => false );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		list( $preview_statuses, $preview_lines )                = $this->capture_logs(
			fn (): array => $this->with_uploaded_blueprint(
				$this->credential_blueprint(),
				static function () use ( $controller ): array {
					$_POST['password'] = self::PASSWORD;
					return array_map(
						static function ( array $decisions ) use ( $controller ): int {
							$_POST['credential_decisions'] = $decisions;
							$r                             = $controller->handle_preview();
							return $r['success'] ? 200 : (int) $r['status'];
						},
						array( array(), array( self::decision( 'leave' ) ), array( self::decision( 'import' ) ), array( self::decision( 'target', 'saved-profile' ) ) )
					);
				},
				self::PASSWORD
			)
		);
		self::assertSame( array( array( 200, 200, 403, 403 ), array_fill( 0, 2, '[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"credential_authority_missing"}' ) ), array( $preview_statuses, $preview_lines ) );

		$this->with_uploaded_blueprint(
			$this->dual_use_lookup_blueprint( 'Dual-use lookup credential' ),
			function () use ( $controller, $denied_msg ): void {
				$run = fn ( string $a, string $t = '' ): array => $this->native_post(
					$controller,
					PortabilityController::PREVIEW_ACTION,
					array(
						'preview_nonce'        => 'preview-nonce',
						'password'             => self::PASSWORD,
						'credential_decisions' => array( 0 => self::decision( 'leave', '' ) ),
						'lookup_decisions'     => array( 0 => self::lookup_decision( $a, $t ) ),
					)
				);
				$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
				self::assertSame( array( 'Blueprint reviewed.', $denied_msg, $denied_msg ), array( $run( 'leave' )['portability_native_preview_message'] ?? null, $run( 'import' )['portability_native_preview_error'] ?? null, $run( 'target', 'saved-profile' )['portability_native_preview_error'] ?? null ) );
				$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => true );
				self::assertSame( array( 'Blueprint reviewed.', 'Blueprint reviewed.' ), array( $run( 'import' )['portability_native_preview_message'] ?? null, $run( 'target', 'saved-profile' )['portability_native_preview_message'] ?? null ) );
			},
			self::PASSWORD
		);
	}

	public function test_package_only_row_applies_without_touching_another_rows_credential_choice(): void {
		$credential = $this->credential_blueprint();
		$blueprint  = new PackageBlueprint( array( $credential->packages[0], $this->blueprint_package( 'theme' ) ), $credential->credentials );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$_POST   = self::row_apply_post( 'adopt', password: self::PASSWORD, credential_decisions: array( self::decision( 'target', 'saved-profile' ) ), row: '1' );
		$secrets = new PortabilityReadinessSpySecretsFile( true );
		$result  = $this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $blueprint, $secrets ): mixed {
				$controller = $this->preview_controller( $secrets, true, 'theme', provider: $provider );
				$this->sign_row_review( $controller, $blueprint, 1, 'adopt', false );
				return $controller->handle_apply();
			},
			self::PASSWORD
		);
		self::assertSame( array( true, 'skipped', array(), 0, 0 ), array( $result['success'], $result['data']['status'], $secrets->material_reads, $secrets->temporary_credential_uses, $secrets->import_calls ) );
	}

	/** @return array<string, array{Throwable, string, ?string, ?string}> */
	public static function apply_failure_cases(): array {
		try {
			PackageMutationResult::conflict( operation: PackageStorageOperation::INSERT, diagnostic_id: 'ran_booster_storage_adoption_conflict', message: 'Booster found existing package management data. No package changes were made.' )->require_success();
			throw new LogicException( 'Expected PackageStorageFailure.' );
		} catch ( PackageStorageFailure $storage_conflict ) {
			return array(
				'storage conflict'     => array( $storage_conflict, 'Booster found existing package management data. No package changes were made.', null, null ),
				'unsupported database' => array( PackageStorageFailure::unsupported_database(), 'database requirements', null, null ),
				'unexpected exception' => array( new RuntimeException( 'portability-apply-secret-canary', 73 ), 'Booster could not apply this package. Review the Blueprint again and check repository access.', null, 'portability-apply-secret-canary' ),
				'local secret store'   => array( LocalSecretStoreUnavailable::for_portability(), 'Target credential storage is unavailable', 'local_secret_store_unavailable', 'repository access' ),
			);
		}
	}

	#[DataProvider( 'apply_failure_cases' )]
	public function test_apply_failure_maps_safe_messages_and_never_leaks_canaries( Throwable $failure, string $expected_fragment, ?string $expected_category, ?string $forbidden_fragment ): void {
		list( $result, $lines ) = $this->capture_logs( fn (): mixed => $this->invoke_private( $this->make_controller(), 'apply_failure', $failure ) );
		self::assertIsArray( $result );
		self::assertSame( 'failed', $result['status'] );
		self::assertStringContainsString( $expected_fragment, $result['message'] );
		if ( null !== $expected_category ) {
			self::assertSame( $expected_category, $result['category'] ?? null );
		}
		if ( null !== $forbidden_fragment ) {
			self::assert_omits_all( (string) wp_json_encode( $result ) . "\n" . implode( "\n", $lines ), array( $forbidden_fragment ) );
		}
		if ( 73 === $failure->getCode() ) {
			self::assert_contains_all( $lines[0] ?? '', array( '"operation":"portability_apply"', '"exception_code":"73"' ) );
		}
	}

	public function test_export_storage_unavailable_links_storage_setting_with_network_and_capability_guards(): void {
		$plain      = 'Encrypted credential storage is unavailable, so Booster did not export credentials.';
		$creds      = array( 'gh' => array( 'valid-profile' ) );
		$controller = $this->export_controller( new PortabilityReadinessSpySecretsFile( false ) );
		foreach ( array( false, true ) as $multisite ) {
			$GLOBALS['ran_booster_package_view_multisite']        = $multisite;
			$GLOBALS['ran_booster_repository_admin_capabilities'] = self::caps();
			$url = ( $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/' ) . 'admin.php?page=ran-booster-settings#ran-booster-storage';

			$this->set_json_export_post( credentials: $creds, password: self::PASSWORD );
			$json = $controller->handle_export();
			self::assertSame( array( 409, $plain, $url, 'Encrypted credential storage', false ), array( $json['status'], $json['data']['message'], $json['data']['link']['url'] ?? null, $json['data']['link']['label'] ?? null, array_key_exists( 'message_html', $json['data'] ) ) );

			unset( $_POST['response_format'] );
			$die = self::assert_throws( RuntimeException::class, static fn (): mixed => $controller->handle_export() );
			self::assertStringContainsString( '<a href="' . esc_url( $url ) . '">Encrypted credential storage</a>', $die->getMessage() );
			self::assertSame( $plain, trim( html_entity_decode( wp_strip_all_tags( $die->getMessage() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		}

		$template = '%1$sEncrypted credential storage%2$s is unavailable, so Booster did not export credentials.';
		$this->set_json_export_post( credentials: $creds, password: self::PASSWORD );
		$unlinked = $this->invoke_private( $controller, 'export_failure', $plain, 409, null, null, null, null, $template, null );
		self::assertIsArray( $unlinked );
		self::assertSame( array( $plain, false, false ), array( $unlinked['data']['message'], array_key_exists( 'link', $unlinked['data'] ), array_key_exists( 'message_html', $unlinked['data'] ) ) );

		unset( $_POST['response_format'] );
		$die = self::assert_throws( RuntimeException::class, fn (): mixed => $this->invoke_private( $controller, 'export_failure', $plain, 409, null, null, null, null, $template, null ) );
		self::assertSame( $plain, $die->getMessage() );
		self::assertStringNotContainsString( '<a', $die->getMessage() );
	}

	// --- C9: credential_choices(), ProviderTabLinks, multisite URLs, per-review caching, credential_rows(), lookup cards/apply, digest cursor ---

	public function test_saved_credential_choices_consume_provider_projection_with_multisite_and_fallback_links(): void {
		$profiles       = array( $this->profile_record( 'saved_one', 'Saved <one>', 'file', true, 'api-key', 'fixture', array( 'tenant' => 'configuration-canary' ) ), $this->profile_record( 'constant_two', 'Constant profile', 'constant', true, 'api-key', 'fixture' ) );
		$other_profiles = array( $this->profile_record( 'other_saved', 'Other <two>', 'file', true, 'classic', 'second' ) );
		$secrets        = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static fn ( ProviderCode|string $p ): array => match ( (string) $p ) {
				'fixture' => $profiles,
				'second'  => $other_profiles,
				default   => array(),
			}
		);
		$secrets->expects( self::never() )->method( 'credential_material' );
		$second_policy = $this->createConfiguredStub( ProviderCredentialPolicy::class, array( 'get_provider' => ProviderCode::parse( 'second' ) ) );
		$registry      = new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ), $this->make_browsable_provider( 'second', 'Second provider', $second_policy, static fn (): never => throw new RuntimeException( 'Repository access failed.', 404 ) ) ) );
		$settings      = new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore() );

		$package    = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'fixture', 'source-id', 'owner/example', 'main', null );
		$blueprint  = new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'fixture', 'Imported', 'synthetic-secret-canary', array( $package ), 'api-key' ) ) );
		$controller = $this->make_controller( registry: $registry, secrets: $secrets, provider_settings: $settings );
		$html       = $this->preview_blueprint_html( $controller, $blueprint, array( 'credential_decisions' => array( 0 => self::decision( 'target', 'saved_one' ) ) ), self::PASSWORD );
		self::assert_contains_all( $html, array( 'value="saved_one" selected=', 'Saved &lt;one&gt;', 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=fixture&amp;view=credentials"' ) );
		self::assert_omits_all( $html, array( 'constant_two', 'configuration-canary', 'synthetic-secret-canary', 'No saved credentials are available', 'network/admin.php' ) );

		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$ms_html                                       = $this->preview_blueprint_html( $controller, $blueprint, array(), self::PASSWORD );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=fixture&amp;view=credentials"', $ms_html );
		self::assertStringNotContainsString( 'href="https://example.test/wp-admin/admin.php', $ms_html );
		unset( $GLOBALS['ran_booster_package_view_multisite'] );

		$fallback = $this->make_controller( registry: $registry, secrets: $secrets, provider_settings: $settings, links: new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry() ) ) );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview"', $this->preview_blueprint_html( $fallback, $blueprint, array(), self::PASSWORD ) );

		$parts = explode( 'data-portability-row="1"', $this->preview_blueprint_html( $fallback, new PackageBlueprint( array( $package, new BlueprintPackage( 'plugin', 'other/other.php', 'Other', 'second', 'other-id', 'owner/other', 'main', null ) ) ), array( 'target_credentials' => array( 0 => 'saved_one' ) ) ), 2 );
		self::assertCount( 2, $parts );
		self::assert_contains_all( $parts[0], array( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview"', 'value="saved_one"', 'Saved &lt;one&gt;' ) );
		self::assert_omits_all( $parts[0], array( 'constant_two', 'value="other_saved"' ) );
		self::assertStringContainsString( 'value="other_saved"', $parts[1] );
		self::assertStringNotContainsString( 'value="saved_one"', $parts[1] );
	}

	public function test_review_reuses_display_choices_across_rows_and_refreshes_on_the_next_review(): void {
		$profiles        = array( $this->profile_record( 'saved', 'Saved', 'file', true, 'api-key', 'fixture' ), $this->profile_record( 'constant', 'Constant', 'constant', true, 'api-key', 'fixture' ) );
		$prefix          = static function ( string $provider ) use ( &$profiles ): array {
			return array_map( static fn ( array $p ): array => array_replace( $p, array( 'id' => $provider . '-' . $p['id'] ) ), $profiles );
		};
		$reads           = array();
		$display_secrets = $this->createMock( SecretsFile::class );
		$display_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( string $p ) use ( $prefix, &$reads ): array {
				$reads[] = $p;
				return $prefix( $p );
			}
		);
		$display_secrets->expects( self::never() )->method( 'credential_material' );
		$store             = $this->createConfiguredStub( ProviderCredentialStore::class, array( 'credential_material' => array( 'kind' => 'api-key' ) ) );
		$registry          = new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture', $store ), new ExternalFixtureProvider( 'second', $store ) ) );
		$authority_reads   = 0;
		$authority_secrets = $this->createStub( SecretsFile::class );
		$authority_secrets->method( 'credential_material' )->willReturnCallback( static fn ( ProviderCode|string $p, string $id ): array => self::material_record( $id, (string) $p, 'api-key', 'synthetic-preview-material' ) );
		$authority_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( string $p ) use ( $prefix, &$authority_reads ): array {
				++$authority_reads;
				return array_column( $prefix( $p ), null, 'id' );
			}
		);
		$controller = $this->make_controller( registry: $registry, secrets: $authority_secrets, provider_settings: new ProviderSettingsPresenter( $registry, $display_secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore() ) );
		$packages   = array();
		$selected   = array();
		for ( $i = 0; $i < 4; ++$i ) {
			$provider       = 0 === $i % 2 ? 'fixture' : 'second';
			$packages[]     = new BlueprintPackage( 'plugin', sprintf( 'example-%03d/plugin.php', $i ), 'Example', $provider, 'fixture:owner/example', 'owner/example', 'main', null );
			$selected[ $i ] = $provider . '-saved';
		}
		$blueprint = new PackageBlueprint( $packages, array( $this->blueprint_credential( 'second', 'Imported', 'synthetic-secret', array( $packages[3] ), 'api-key' ) ) );
		$html      = $this->preview_blueprint_html( $controller, $blueprint, array( 'target_credentials' => $selected ), self::PASSWORD );
		self::assertSame( array( array( 'fixture', 'second' ), 3, 2, 1 ), array( $reads, $authority_reads, substr_count( $html, '<option value="fixture-saved" selected="selected">Saved</option>' ), substr_count( $html, '<option value="second-saved" selected="selected">Saved</option>' ) ) );
		self::assert_omits_all( $html, array( 'fixture-constant', 'second-constant' ) );
		$profiles = array();
		$html2    = $this->preview_blueprint_html( $controller, $blueprint, array( 'target_credentials' => $selected ), self::PASSWORD );
		self::assertSame( array( array( 'fixture', 'second', 'fixture', 'second' ), 6, 3 ), array( $reads, $authority_reads, substr_count( $html2, 'Previously selected credential is unavailable.' ) ) );
		$reads = array();
		$this->preview_blueprint_html( $controller, new PackageBlueprint( $packages ) );
		self::assertSame( array(), $reads );
	}

	public function test_credential_projection_offers_recovery_for_associated_managed_packages(): void {
		$managed    = new BlueprintPackage( 'plugin', 'managed/managed.php', 'Managed <Plugin>', 'gh', 'managed-source-id-canary', 'owner/managed', 'main', null );
		$protected  = new BlueprintPackage( 'theme', 'protected-theme', 'Protected Theme', 'gh', 'protected-source-id-canary', 'owner/protected', 'main', null );
		$blueprint  = new PackageBlueprint( array( $managed, $protected ), array( $this->blueprint_credential( 'gh', 'Imported credential', 'secret-canary', array( $managed, $protected ), 'classic', array( 'configuration' => 'configuration-canary' ) ) ) );
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$rows       = $this->invoke_private( $controller, 'credential_rows', $blueprint, array(), array( new BlueprintPlanItem( $managed, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED ), new BlueprintPlanItem( $protected, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT ) ) );
		self::assertIsArray( $rows );
		self::assertSame( array( true, 0, 1, false, false ), array( $rows[0]['decision_required'], $rows[0]['proposed_count'], $rows[0]['recovery_count'], array_key_exists( 'secret', $rows[0] ), array_key_exists( 'configuration', $rows[0] ) ) );
		self::assert_omits_all( (string) wp_json_encode( $rows ), array( 'secret-canary', 'configuration-canary', 'managed-source-id-canary', 'protected-source-id-canary' ) );
		$rows2 = $this->invoke_private( $controller, 'credential_rows', $blueprint, array(), array( new BlueprintPlanItem( $managed, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT ), new BlueprintPlanItem( $protected, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT ) ) );
		self::assertIsArray( $rows2 );
		self::assertSame( array( false, 0 ), array( $rows2[0]['decision_required'], $rows2[0]['recovery_count'] ) );
	}

	#[TestWith( array( TargetPackageAction::INSTALL, TargetPackageReason::NONE, 1, true ), 'install' )]
	#[TestWith( array( TargetPackageAction::ADOPT, TargetPackageReason::NONE, 1, true ), 'adopt' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED, 1, true ), 'credential required' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, 1, true ), 'local secret store unavailable' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_ACCESS_FAILED, 1, true ), 'repository access failed' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::PREVIEW_RATE_LIMITED, 1, true ), 'preview rate limited' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED, 1, true ), 'preview budget exhausted' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, 1, true ), 'provider temporarily unavailable' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION, 0, false ), 'unsupported operation' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::PACKAGE_FOLDER_MISMATCH, 0, false ), 'folder mismatch' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::DESTINATION_CONFLICT, 0, false ), 'destination conflict' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::PROVIDER_UNAVAILABLE, 0, false ), 'provider unavailable' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED, 0, false ), 'branch sources paused' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, 0, false ), 'conflicting plugin' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::SELF_UPDATE_BLOCKED, 0, false ), 'self update blocked' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_PACKAGE_LAYOUT, 0, false ), 'unsupported layout' )]
	#[TestWith( array( TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_SOURCE_CONFLICT, 0, false ), 'repository source conflict' )]
	public function test_credential_card_counts_only_actionable_or_credential_resolvable_rows( TargetPackageAction $action, TargetPackageReason $reason, int $expected_proposed, bool $expected_decision_required ): void {
		$package   = $this->blueprint_package();
		$blueprint = new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'gh', 'Team Token', 'secret-canary', array( $package ) ) ) );
		$rows      = $this->invoke_private( $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) ), 'credential_rows', $blueprint, array(), array( new BlueprintPlanItem( $package, $action, $reason ) ) );
		self::assertIsArray( $rows );
		self::assertSame( array( $expected_proposed, $expected_decision_required ), array( $rows[0]['proposed_count'], $rows[0]['decision_required'] ) );
	}

	public function test_lookup_cards_offer_option_a_choices_for_each_target_lookup_state(): void {
		$package   = $this->blueprint_package( 'plugin', null, 'fixture' );
		$blueprint = new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'fixture', 'Dual token', 'dual-secret-canary', array( $package ), 'api-key', public_lookup: true ), $this->blueprint_credential( 'missing', 'Orphan token', 'orphan-secret-canary', array(), 'api-key', public_lookup: true ) ) );
		$profiles  = array(
			'saved_one'                   => $this->profile_record( 'saved_one', 'Saved one', 'file', true, 'api-key', 'fixture' ),
			SecretsFile::CONSTANT_PROFILE => $this->profile_record( SecretsFile::CONSTANT_PROFILE, 'From wp-config', 'constant', true, 'api-key', 'fixture' ),
			'unconfigured'                => $this->profile_record( 'unconfigured', 'Unconfigured', 'file', false, 'api-key', 'fixture' ),
			'wrong_kind'                  => $this->profile_record( 'wrong_kind', 'Retained wrong kind', 'file', true, 'api-key', 'fixture' ),
		);
		$secrets   = new PortabilityReadinessSpySecretsFile( true, profiles_provider: static fn ( string $p ): array => 'fixture' === $p ? $profiles : array(), has_available_callback: static fn ( string $p, ?string $id ): bool => 'fixture' === $p && 'wrong_kind' !== $id );
		$catalog   = new ProviderSecretPolicyCatalog();
		$registry  = new ProviderRegistry( array( $this->make_browsable_provider( 'fixture', 'Fixture', $this->provider_policy( $secrets, 'fixture' ), null, 'api-key', 'API key', 'API key' ) ), $catalog );
		$lookups   = new InMemoryPublicRepositoryLookupProfileStore();
		$ctrl      = $this->make_controller( registry: $registry, secrets: $secrets, providers: $registry, public_lookup_profiles: $lookups );
		$render    = function ( string $current ) use ( $ctrl, $blueprint, $lookups ): string {
			$lookups->profiles = '' === $current ? array() : array( 'fixture' => $current );
			return $this->preview_blueprint_html( $ctrl, $blueprint, array(), self::PASSWORD );
		};
		$unset     = $render( '' );
		self::assert_contains_all( $unset, array( 'name="credential_decisions[0][action]"', 'Leave unset', 'value="saved_one"', 'value="constant"', 'From wp-config', 'Public repository lookup is unavailable for this Git provider on this site.' ) );
		self::assertMatchesRegularExpression( '/name="lookup_decisions\[0\]\[action\]" value="leave" data-portability-lookup-action\s+checked/', $unset );
		self::assertSame( array( 1, 1 ), array( substr_count( $unset, 'value="unconfigured"' ), substr_count( $unset, 'value="wrong_kind"' ) ) );
		self::assertStringNotContainsString( 'lookup_decisions[1]', $unset );
		$set = $render( 'saved_one' );
		self::assert_contains_all( $set, array( 'Keep current: Saved one', 'Replace with this credential', 'Replace with a saved credential', 'value="constant"' ) );
		self::assertSame( 1, substr_count( $set, 'value="saved_one"' ) );
		self::assertStringContainsString( 'Keep current: Unavailable saved credential', $render( 'gone-profile' ) );
		$constant = $render( SecretsFile::CONSTANT_PROFILE );
		self::assertStringContainsString( 'Keep current: From wp-config', $constant );
		self::assertSame( 2, substr_count( $constant, 'value="saved_one"' ) );
		self::assertStringNotContainsString( 'value="constant"', $constant );
		self::assert_omits_all( $unset . $set . $constant, array( 'secret-canary' ) );
	}

	public function test_lookup_apply_runs_without_package_rows_and_refuses_unauthorised_or_changed_decisions(): void {
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package() ), array( $this->blueprint_credential( 'gh', 'Lookup token', 'ghp_' . str_repeat( 'a', 36 ), array(), 'classic', array( 'owner' => '' ), true ) ) );
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = new PortabilityReadinessSpySecretsFile( true, has_available_callback: static fn (): bool => true, catalog: $catalog );
		$lookups    = new InMemoryPublicRepositoryLookupProfileStore();
		$bumps      = 0;
		$registry   = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets ) ) ), $catalog );
		$controller = $this->make_controller( registry: $registry, secrets: $secrets, providers: $registry, public_lookup_profiles: $lookups, branch_check_evidence: $this->evidence_spy( $bumps, true ) );
		$nonces     = array();
		foreach ( array( '', 'other-profile', 'saved-profile' ) as $state ) {
			$lookups->profiles = '' === $state ? array() : array( 'gh' => $state );
			$nonces[ $state ]  = self::extract_attr( $this->preview_blueprint_html( $controller, $blueprint, array(), self::PASSWORD ), '/id="ran-booster-portability-credentials-lookup-0"[^>]*\sdata-portability-lookup-review-nonce="([^"]+)"/' );
		}
		$lookups->profiles      = array();
		list( $summary, $logs ) = $this->capture_logs(
			fn (): array => $this->with_uploaded_blueprint(
				$blueprint,
				static function () use ( $controller, $nonces, $lookups ): array {
					$outcomes = array();
					$message  = null;
					foreach ( array( array( false, true, 'target', 'saved-profile', '' ), array( true, false, 'import', null, '' ), array( true, true, 'import', 'saved-profile', '' ), array( true, false, 'target', 'saved-profile', 'other-profile' ), array( true, false, 'target', 'saved-profile', '' ), array( true, false, 'target', 'other-profile', 'saved-profile' ) ) as list( $auth, $mods, $action, $target, $exp ) ) {
						$lookups->fail_writes                                    = 'other-profile' === $target && 'saved-profile' === $exp;
						$GLOBALS['ran_booster_repository_admin_capabilities']    = array( 'activate_plugins' => $auth );
						$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $mods;
						$_POST      = self::lookup_apply_post( '0', $action, $target, $exp, $nonces[ $exp ] );
						$r          = $controller->handle_apply();
						$outcomes[] = $r['success'] ? $r['data']['status'] : $r['status'];
						$message    = $r['data']['message'] ?? null;
					}
					return array( $outcomes, $message );
				},
				self::PASSWORD
			)
		);
		self::assertSame( array( array( 403, 403, 400, 'changed', 'lookup_set', 'failed' ), 'Public repository lookup was not changed. Review the Blueprint again.', array( 'gh' => 'saved-profile' ), 1 ), array( $summary[0], $summary[1], $lookups->profiles, $bumps ) );
		self::assertSame(
			array(
				'[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"credential_authority_missing"}',
				'[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"file_mods_disallowed"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"changed","provider":"gh"}',
				'[ran-booster] Blueprint lookup check invalidation failed. {"operation":"portability_apply","step":"public_lookup","provider":"gh","exception_class":"RuntimeException","exception_code":"0"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"lookup_set","provider":"gh"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"failed","provider":"gh"}',
			),
			$logs
		);
	}

	public function test_credential_rows_marks_lookup_import_unavailable_and_omits_dead_native_lookups(): void {
		$blueprint  = $this->dual_use_lookup_blueprint();
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = new PortabilityReadinessSpySecretsFile( false, catalog: $catalog );
		$registry   = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets ) ) ), $catalog );
		$lookups    = new InMemoryPublicRepositoryLookupProfileStore();
		$controller = $this->make_controller( registry: $registry, secrets: $secrets, providers: $registry, public_lookup_profiles: $lookups );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$rows = $this->invoke_private( $controller, 'credential_rows', $blueprint, array(), array( new BlueprintPlanItem( $blueprint->packages[0], TargetPackageAction::BLOCKED, TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE ) ) );
		self::assertIsArray( $rows );
		self::assertSame( array( true, 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage' ), array( $rows[0]['import_unavailable'], $rows[0]['storage_settings_url'] ) );

		$preview_post = array( 'password' => self::PASSWORD );
		self::assertSame( array(), $this->with_uploaded_blueprint( $blueprint, fn (): array => $this->native_post( $controller, PortabilityController::PREVIEW_ACTION, $preview_post ), self::PASSWORD )['portability_native_review_lookups'] ?? null );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$fresh = $this->make_controller( registry: $registry, secrets: new SecretsFile( null, array(), $catalog ), providers: $registry, public_lookup_profiles: $lookups, secrets_storage: $this->createConfiguredStub( SecretsStorageProvisioner::class, array( 'status' => SecretsStorageProvisioningResult::setup_available( '/tmp/ran-booster-fresh/secrets.json' ) ) ) );
		self::assertSame( array( 0 => '' ), $this->with_uploaded_blueprint( $blueprint, fn (): array => $this->native_post( $fresh, PortabilityController::PREVIEW_ACTION, $preview_post ), self::PASSWORD )['portability_native_review_lookups'] ?? null );
	}

	public function test_native_review_credentials_digest_repeats_window_on_change_and_advances_when_unchanged(): void {
		$now        = 0.0;
		$clock      = static function () use ( &$now ): float {
			return $now;
		};
		$provider   = new StubRepositoryProvider(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ),
			resolve_repository: static function ( RepositoryLookupRequest $r ) use ( &$now ): RepositoryDescriptor {
				$now += 9.0;
				$slug = substr( $r->locator, 6 );
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $r->locator, $slug, 'repo-' . $slug, false, 'main', null );
			}
		);
		$controller = $this->make_controller( registry: new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() ), secrets: new PortabilityReadinessSpySecretsFile( true ), verifier_clock: $clock );
		$blueprint  = new PackageBlueprint( array_map( static fn ( string $n ): BlueprintPackage => new BlueprintPackage( 'plugin', $n . '/' . $n . '.php', ucfirst( $n ), 'gh', 'repo-' . $n, 'owner/' . $n, 'main', null ), array( 'alpha', 'bravo', 'charlie' ) ) );
		$this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $controller ): void {
				$review_two = $this->native_post( $controller, PortabilityController::PREVIEW_ACTION, array( 'review_start' => '1' ) );
				$digest_two = self::extract_attr( (string) ( $review_two['portability_native_review_html'] ?? '' ), '/name="review_credentials_digest" value="([^"]+)"/' );
				self::assertSame( 'install', $review_two['portability_native_review_rows'][1]['action'] ?? null );

				$base = array(
					'review_start'              => '2',
					'review_current_start'      => '1',
					'review_credentials_digest' => str_repeat( '0', 64 ),
				);
				$rep  = $this->native_post( $controller, PortabilityController::PREVIEW_ACTION, $base );
				self::assertSame( array( 'install', 'blocked' ), array( $rep['portability_native_review_rows'][1]['action'] ?? null, $rep['portability_native_review_rows'][2]['action'] ?? null ) );
				self::assertSame( 'install', $this->native_post( $controller, PortabilityController::PREVIEW_ACTION, array( 'review_credentials_digest' => $digest_two ) + $base )['portability_native_review_rows'][2]['action'] ?? null );
			}
		);
	}

	public function test_htmx_preview_preserves_empty_selection_lookup_decisions_and_paginated_cursor(): void {
		$clock      = (object) array( 'now' => 0.0 );
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = $this->saved_profile_secrets( $catalog );
		$lookups    = new InMemoryPublicRepositoryLookupProfileStore();
		$provider   = $this->make_browsable_provider(
			'gh',
			'GitHub',
			$this->provider_policy( $secrets ),
			static function ( RepositoryLookupRequest $r ) use ( $clock ): RepositoryDescriptor {
				$clock->now += 9.0;
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $r->locator, substr( $r->locator, 6 ), 'repository-id', false, 'main', $r->credential_id );
			}
		);
		$registry   = new ProviderRegistry( array( $provider ), $catalog );
		$controller = $this->make_controller(
			registry: $registry,
			secrets: $secrets,
			providers: $registry,
			public_lookup_profiles: $lookups,
			verifier_clock: static fn (): float => $clock->now
		);
		$packages   = array_map( static fn ( string $n ): BlueprintPackage => new BlueprintPackage( 'plugin', $n . '/' . $n . '.php', ucfirst( $n ), 'gh', 'repository-id', 'owner/' . $n, 'main', null ), array( 'alpha', 'bravo', 'charlie' ) );
		$blueprint  = new PackageBlueprint( $packages, array( $this->blueprint_credential( 'gh', 'Dual-Use PAT', 'ghp_' . str_repeat( 'k', 36 ), array( $packages[2] ), 'classic', array( 'owner' => '' ), true ) ) );

		$htmx_preview = function ( array $post ) use ( $controller ): array {
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_POST                      = $post + array( 'password' => self::PASSWORD );
			$html                       = '';
			$capture                    = HtmxResponseCapture::observe(
				static function () use ( $controller, &$html ): void {
					ob_start();
					try {
						self::assert_throws( RuntimeException::class, static fn () => $controller->handle_preview(), 'Expected wp_die().', 'ran_booster_test_wp_die' );
					} finally {
						$html = (string) ob_get_clean();
						unset( $_SERVER['HTTP_HX_REQUEST'] );
					}
				}
			);
			return array( $html, $capture );
		};

		$this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $htmx_preview, $lookups, $clock ): void {
				// Batch 2 (review_start=1): bravo checked by default; hidden state, offered rows, lookup IDs, and hx-vals emitted.
				list( $batch_two ) = $htmx_preview( array( 'review_start' => '1' ) );
				$digest_two        = self::extract_attr( $batch_two, '/name="review_credentials_digest" value="([^"]+)"/' );
				self::assert_contains_all( $batch_two, array( 'name="selected_rows_submitted" value="1"', 'name="selected_rows_offered" value="1"', 'name="review_current_start" value="1"', 'hx-vals="{&quot;review_start&quot;:&quot;1&quot;}"', 'id="ran-booster-portability-credential-lookup-0-action-import"' ) );
				self::assertMatchesRegularExpression( '/name="selected_rows\[\]"[^>]*value="1"[^>]*checked/', $batch_two );

				// Credential refresh on batch 2 with 0 rows checked + lookup=import keeps cursor=1, 0 checked, lookup=import.
				$common            = array(
					'review_start'              => '1',
					'review_current_start'      => '1',
					'review_credentials_digest' => $digest_two,
					'selected_rows_submitted'   => '1',
					'selected_rows_offered'     => '1',
					'credential_decisions'      => array( 0 => self::decision( 'target', 'saved-profile' ) ),
					'lookup_decisions'          => array( 0 => self::lookup_decision( 'import', '', '' ) ),
				);
				list( $refreshed ) = $htmx_preview( $common );
				self::assert_contains_all( $refreshed, array( 'name="review_current_start" value="1"', '0 selected' ) );
				self::assertDoesNotMatchRegularExpression( '/name="selected_rows\[\]"[^>]*checked/', $refreshed );
				self::assertMatchesRegularExpression( '/name="lookup_decisions\[0\]\[action\]" value="import"[^>]*checked/', $refreshed );

				// S4 wrap-around: advancing batch 2 -> 3 keeps offered row 1 unchecked while newly offered row 2 defaults to checked, and resets lookup on live change.
				$lookups->profiles                   = array( 'gh' => 'saved-profile' );
				$clock->now                          = -10.0;
				$common['review_start']              = '2';
				$common['review_credentials_digest'] = self::extract_attr( $refreshed, '/name="review_credentials_digest" value="([^"]+)"/' );
				list( $post_apply )                  = $htmx_preview( $common );
				self::assertStringContainsString( 'name="review_current_start" value="2"', $post_apply );
				self::assertMatchesRegularExpression( '/name="selected_rows\[\]"[^>]*value="2"[^>]*checked/', $post_apply );
				self::assertDoesNotMatchRegularExpression( '/name="selected_rows\[\]"[^>]*value="1"[^>]*checked/', $post_apply );
				self::assertMatchesRegularExpression( '/name="lookup_decisions\[0\]\[action\]" value="leave"[^>]*checked/', $post_apply );

				// S3: rejected HTMX refresh emits HX-Reselect: unset alongside HX-Retarget/HX-Reswap.
				list( , $rejected ) = $htmx_preview( array( 'selected_rows_offered' => 'bad' ) );
				self::assertSame( array( 400, '#ran-booster-portability-import-preview-message', 'outerHTML', 'unset' ), array( $rejected->status, $rejected->header( 'HX-Retarget' ), $rejected->header( 'HX-Reswap' ), $rejected->header( 'HX-Reselect' ) ) );

				// Explicit opt-outs survive both empty and mixed (row 0 checked, row 2 unchecked) selections across leave -> target.
				foreach ( array( array(), array( 'selected_rows' => array( '0' ) ) ) as $kept ) {
					$clock->now                      = 0.0;
					$base                            = array( 'review_start' => '2' ) + $kept;
					$base['selected_rows_submitted'] = '1';
					$base['selected_rows_offered']   = '0,2';
					$base['credential_decisions']    = array( 0 => self::decision( 'leave' ) );
					list( $leaving )                 = $htmx_preview( $base );
					$base['selected_rows_offered']   = self::extract_attr( $leaving, '/name="selected_rows_offered" value="([^"]+)"/' );
					self::assertContains( '2', explode( ',', $base['selected_rows_offered'] ) );
					$base['credential_decisions'] = array( 0 => self::decision( 'target', 'saved-profile' ) );
					list( $restored )             = $htmx_preview( $base );
					self::assertDoesNotMatchRegularExpression( '/name="selected_rows\[\]"[^>]*value="2"[^>]*checked/', $restored );
				}
			},
			self::PASSWORD
		);
	}

	// --- C10: handle_apply() plugin/theme × install/adopt capability gating + adopt row projection ---

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'package_type_provider' )]
	public function test_package_type_capability_is_required_before_mutation( string $type, string $identifier, bool $installed, string $action, array $capabilities, bool $allowed ): void {
		$blueprint = new PackageBlueprint( array( $this->blueprint_package( $type, $identifier ) ) );
		$_POST     = self::row_apply_post( $action, adopt: 'adopt' === $action ? true : null );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = $capabilities;
		$provider = null;
		$result   = $this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $action, $blueprint, $installed, $type, &$provider ): mixed {
				$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), $installed, $type, $provider );
				$this->sign_row_review( $controller, $blueprint, 0, $action, 'adopt' === $action );
				return $controller->handle_apply();
			}
		);
		self::assertTrue( $result['success'] );
		self::assertNotNull( $provider );
		if ( $allowed ) {
			self::assertCount( 1, $provider->credential_ids );
			self::assertStringNotContainsString( 'permission to apply this package type', $result['data']['message'] );
			return;
		}
		self::assertSame( array( 'failed', array() ), array( $result['data']['status'], $provider->credential_ids ) );
		self::assertStringContainsString( 'permission to apply this package type', $result['data']['message'] );
	}

	/** @return iterable<string, array{string, string, bool, string, array<string, bool>, bool}> */
	public static function package_type_provider(): iterable {
		yield 'plugin install without install cap' => array( 'plugin', 'example/example.php', false, 'install', self::caps( array( 'install_plugins' => false ) ), false );
		yield 'plugin install with install cap only' => array( 'plugin', 'example/example.php', false, 'install', self::caps( array( 'update_plugins' => false ) ), true );
		yield 'plugin adopt without update cap' => array( 'plugin', 'example/example.php', true, 'adopt', self::caps( array( 'update_plugins' => false ) ), false );
		yield 'plugin adopt without install cap' => array( 'plugin', 'example/example.php', true, 'adopt', self::caps( array( 'install_plugins' => false ) ), false );
		yield 'plugin adopt with both caps' => array( 'plugin', 'example/example.php', true, 'adopt', self::caps(), true );
		yield 'theme install without install cap' => array( 'theme', 'example-theme', false, 'install', self::caps( array( 'install_themes' => false ) ), false );
		yield 'theme install with install cap only' => array( 'theme', 'example-theme', false, 'install', self::caps( array( 'update_themes' => false ) ), true );
		yield 'theme adopt without update cap' => array( 'theme', 'example-theme', true, 'adopt', self::caps( array( 'update_themes' => false ) ), false );
		yield 'theme adopt without install cap' => array( 'theme', 'example-theme', true, 'adopt', self::caps( array( 'install_themes' => false ) ), false );
		yield 'theme adopt with both caps' => array( 'theme', 'example-theme', true, 'adopt', self::caps(), true );
	}

	public function test_row_and_credential_rows_gate_adopt_availability_on_install_and_update_capabilities(): void {
		$controller   = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$adopt_plugin = $this->blueprint_package( 'plugin', 'adopt/plugin.php' );
		$adopt_theme  = $this->blueprint_package( 'theme', 'adopt-theme' );
		$blueprint    = new PackageBlueprint( array( $adopt_plugin ), array( $this->blueprint_credential( 'gh', 'Adopt Token', 'secret-canary', array( $adopt_plugin ) ) ) );
		$p_item       = new BlueprintPlanItem( $adopt_plugin, TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/repository' );
		$t_item       = new BlueprintPlanItem( $adopt_theme, TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/repository' );

		$GLOBALS['ran_booster_repository_admin_capabilities'] = self::caps( array( 'update_plugins' => false ) );
		$p_row = $this->invoke_private( $controller, 'row', $p_item );
		$t_row = $this->invoke_private( $controller, 'row', $t_item );
		$creds = $this->invoke_private( $controller, 'credential_rows', $blueprint, array(), array( $p_item ) );
		self::assertSame( array( 'Connecting an existing plugin requires permission to install and update plugins on this site.', 0, false, false ), array( $p_row['adopt_unavailable_reason'] ?? null, $creds[0]['proposed_count'] ?? null, $creds[0]['decision_required'] ?? null, array_key_exists( 'adopt_unavailable_reason', is_array( $t_row ) ? $t_row : array() ) ) );
		self::assertStringContainsString( 'remain unchanged', (string) ( $p_row['reason'] ?? '' ) );

		$GLOBALS['ran_booster_repository_admin_capabilities'] = self::caps( array( 'update_themes' => false ) );
		$t_blk = $this->invoke_private( $controller, 'row', $t_item );
		$c_ok  = $this->invoke_private( $controller, 'credential_rows', $blueprint, array(), array( $p_item ) );
		self::assertSame( array( 'Connecting an existing theme requires permission to install and update themes on this site.', 1, true ), array( $t_blk['adopt_unavailable_reason'] ?? null, $c_ok[0]['proposed_count'] ?? null, $c_ok[0]['decision_required'] ?? null ) );
	}

	// --- Shared Test Harness ---

	/**
	 * @param array<string, bool> $overrides
	 * @return array<string, bool>
	 */
	private static function caps( array $overrides = array() ): array {
		return array_replace( array_fill_keys( self::CAP_NAMES, true ), $overrides );
	}

	/** @return array<string, string> */
	private static function decision( string $action, ?string $target_id = null ): array {
		return array( 'action' => $action ) + ( null !== $target_id ? array( 'target_id' => $target_id ) : array() );
	}

	/** @return array<string, mixed> */
	private static function lookup_apply_post( string $lookup, string $action, ?string $target, string $expected, string $nonce ): array {
		return array(
			'password'            => self::PASSWORD,
			'lookup'              => $lookup,
			'lookup_action'       => $action,
			'lookup_expected'     => $expected,
			'lookup_review_nonce' => $nonce,
		) + ( null !== $target ? array( 'lookup_target_id' => $target ) : array() );
	}

	/** @return array<string, string> */
	private static function lookup_decision( string $action, string $target_id = '', string $expected = '', ?string $review_nonce = null ): array {
		return array(
			'action'    => $action,
			'target_id' => $target_id,
			'expected'  => $expected,
		) + ( null !== $review_nonce ? array( 'review_nonce' => $review_nonce ) : array() );
	}

	/**
	 * @param array<int, array<string, string>>|null $credential_decisions
	 * @param array<string, mixed>                   $extra
	 * @return array<string, mixed>
	 */
	private static function row_apply_post( string $action = 'install', ?string $review_nonce = null, ?bool $adopt = null, #[\SensitiveParameter] ?string $password = null, ?array $credential_decisions = null, array $extra = array(), string $row = '0' ): array {
		return array_replace(
			array_filter(
				array(
					'row'                  => $row,
					'review_action'        => $action,
					'selected_rows'        => array( $row ),
					'adopt'                => null === $adopt ? null : ( $adopt ? '1' : '0' ),
					'review_nonce'         => $review_nonce,
					'password'             => $password,
					'credential_decisions' => $credential_decisions,
				),
				static fn ( mixed $value ): bool => null !== $value
			),
			$extra
		);
	}

	/** @return array<string, mixed> */
	private static function material_record( string $id, string $provider = 'gh', string $kind = 'classic', #[\SensitiveParameter] string $secret = 'sentinel-portability-token', ?string $label = null, ?string $source = null ): array {
		return array(
			'id'            => $id,
			'provider'      => $provider,
			'kind'          => $kind,
			'configuration' => array(),
			'secret'        => $secret,
		) + ( null !== $label ? array( 'label' => $label ) : array() ) + ( null !== $source ? array( 'source' => $source ) : array() );
	}

	private static function activity_row( string $operation, string $subject_type, string $subject_identity, string $status, string $reason, string $correlation, string $provider = '', string $actor = '0', string $facts = ActivityConnection::WRITTEN ): object {
		return (object) array(
			'correlation'      => $correlation,
			'operation'        => $operation,
			'provider'         => $provider,
			'subject_type'     => $subject_type,
			'subject_identity' => $subject_identity,
			'status'           => $status,
			'stage'            => '',
			'reason'           => $reason,
			'actor'            => $actor,
			'started_at'       => '2026-12-03 10:00:00',
			'completed_at'     => ActivityConnection::WRITTEN,
			'facts'            => $facts,
			'provenance'       => 'core',
		);
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return array{0: T, 1: list<string>}
	 */
	private function capture_logs( callable $callback ): array {
		$this->start_log_capture();
		try {
			return array( $callback(), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}
	}

	/** @param list<mixed> $cases */
	private function assert_preview_invalid_decisions( PortabilityController $controller, string $field, array $cases ): void {
		self::assert_no_php_warnings(
			static function () use ( $controller, $field, $cases ): void {
				foreach ( $cases as $case ) {
					$_POST[ $field ] = $case;
					$r               = $controller->handle_preview();
					self::assertSame( array( 400, self::INVALID_DECISIONS_MSG ), array( $r['status'] ?? null, $r['data']['message'] ?? null ) );
				}
			}
		);
	}

	/**
	 * @param list<int|null>                            $ticks
	 * @param callable(): array<string, mixed>          $run
	 * @param callable(array<string, mixed>, int): void $verify
	 */
	private function assert_nonce_ticks( array $ticks, callable $run, callable $verify ): void {
		foreach ( $ticks as $index => $tick ) {
			if ( null === $tick ) {
				unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			} else {
				$GLOBALS['ran_booster_repository_admin_nonce_result'] = $tick;
			}
			$result = $run();
			unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			$verify( $result, $index );
		}
	}

	/**
	 * @param array<string, mixed>             $extra
	 * @param array<string, list<string>>|null $credentials
	 */
	private function set_json_export_post( array $extra = array(), ?array $credentials = null, #[\SensitiveParameter] ?string $password = null, #[\SensitiveParameter] ?string $confirm = null ): void {
		$post = array(
			'packages'        => array( 'plugin' => array( 'example/example.php' ) ),
			'response_format' => 'json',
		);
		if ( null !== $credentials ) {
			$post['credentials'] = $credentials;
		}
		if ( null !== $password ) {
			$post['password']              = $password;
			$post['password_confirmation'] = $confirm ?? $password;
		}
		$_POST = array_replace( $post, $extra );
	}

	private function assert_staged_zip( PortabilityController $controller, PackageBlueprint $blueprint ): void {
		$step  = 'temp_dir';
		$bytes = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'staged_export_bytes' )->invokeArgs( $controller, array( $blueprint, null, &$step ) );
		self::assertIsString( $bytes );
		self::assertStringStartsWith( 'PK', $bytes );
	}

	private function stage_into_dir( string $temp_dir, PackageBlueprint $blueprint ): string {
		$staged_dir                                        = '';
		$GLOBALS['ran_booster_repository_admin_temp_dir']  = $temp_dir;
		$GLOBALS['ran_booster_repository_admin_file_read'] = function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir = dirname( $path );
			return $this->read_temp_file( $path );
		};
		$this->assert_staged_zip( $this->export_controller(), $blueprint );
		return $staged_dir;
	}

	private function evidence_spy( int &$bumps, bool $throw_on_bump = false ): RepositoryBranchCheckEvidenceStore {
		return new class( $bumps, $throw_on_bump ) extends RepositoryBranchCheckEvidenceStore {
			private int $bumps_ref;
			public function __construct( int &$bumps, private readonly bool $throw_on_bump ) {
				$this->bumps_ref = &$bumps;
			}
			public function bump_provider_generation( string $provider ): void {
				unset( $provider );
				++$this->bumps_ref;
				if ( $this->throw_on_bump ) {
					throw new RuntimeException( 'Fixture evidence store unavailable.' );
				}
			}
		};
	}

	private function reset_apply_spies( PortabilityReadinessSpySecretsFile $secrets, ?TemporaryCredentialProvider $provider ): void {
		self::assertNotNull( $provider );
		$provider->credential_ids           = array();
		$secrets->readiness_checks          = 0;
		$secrets->import_calls              = 0;
		$secrets->temporary_credential_uses = 0;
		$secrets->material_reads            = array();
	}

	private function assert_review_again( mixed $result, PortabilityReadinessSpySecretsFile $secrets, ?TemporaryCredentialProvider $provider, string $label ): void {
		self::assertIsArray( $result, $label );
		self::assertSame( array( true, 'skipped', 'The reviewed selection changed or expired. Review the Blueprint again.', 'none' ), array( $result['success'], $result['data']['status'], $result['data']['message'], $result['data']['credential_state'] ), $label );
		self::assertSame( array( array(), 0, 0, 0, array() ), array( $provider->credential_ids ?? array(), $secrets->readiness_checks, $secrets->import_calls, $secrets->temporary_credential_uses, $secrets->material_reads ), $label );
	}

	/** @return array{0: string, 1: PortabilityController, 2: PortabilityReadinessSpySecretsFile, 3: InMemoryPublicRepositoryLookupProfileStore, 4: BlueprintPackage, 5: BlueprintPackage} */
	private function mixed_native_fixture(): array {
		$pub     = new BlueprintPackage( 'plugin', 'alpha/alpha.php', 'Public Plugin', 'gh', 'repo-public', 'owner/public', 'main', null );
		$mgmt    = new BlueprintPackage( 'plugin', 'zeta/zeta.php', 'Managed Plugin', 'gh', 'repo-managed', 'owner/managed', 'main', null );
		$cred    = $this->blueprint_credential( 'gh', 'Mixed PAT', 'ghp_' . str_repeat( 'b', 36 ), array( $mgmt ), 'classic', array( 'owner' => '' ), true );
		$secrets = $this->saved_profile_secrets( secret: 'ghp_' . str_repeat( 'c', 36 ), imported_profile_id: 'imported-profile-id' );
		$lookups = new InMemoryPublicRepositoryLookupProfileStore();
		$managed = Plugin::from_wp_array(
			'zeta/zeta.php',
			array(
				'Name'    => 'Managed Plugin',
				'Version' => '1.0.0',
			)
		);
		$managed->set_repository( new ManagedRepository( 'gh', 'owner/managed', 'repo-managed', 'main', true ) );
		$managed->set_deployment_policy( DeploymentPolicy::DISABLED );
		$managed->set_source( PackageSource::BRANCH, 1 );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => in_array( $id, array( 'alpha/alpha.php', 'zeta/zeta.php' ), true ) );
		$plugins->method( 'has_management_record' )->willReturnCallback( static fn ( string $id ): bool => 'zeta/zeta.php' === $id );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( static fn ( string $id ): ?Plugin => 'zeta/zeta.php' === $id ? $managed : null );
		$themes      = $this->createMock( ThemeRepository::class );
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		foreach ( array( 'adopt', 'adopt_release', 'edit_plugin' ) as $m ) {
			$plugins->expects( self::never() )->method( $m );
		}
		$themes->expects( self::never() )->method( 'adopt' );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$registry = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets ), static fn ( RepositoryLookupRequest $r ): RepositoryDescriptor => new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $r->locator, 'example', 'owner/public' === $r->locator ? 'repo-public' : 'repo-managed', 'owner/managed' === $r->locator, 'main', $r->credential_id ), 'classic', 'Classic personal access token' ) ), new ProviderSecretPolicyCatalog() );
		return array( $this->blueprint_archive( new PackageBlueprint( array( $pub, $mgmt ), array( $cred ) ), self::PASSWORD ), $this->make_controller( plugins: $plugins, themes: $themes, registry: $registry, secrets: $secrets, operations: $this->package_operations( $plugins, $themes, $coordinator ), providers: $registry, public_lookup_profiles: $lookups ), $secrets, $lookups, $pub, $mgmt );
	}

	/** @return array<string, mixed> */
	private function assert_one_site_row( ActivityConnection $database ): array {
		self::assertCount( 1, $database->inserted );
		$row = $database->inserted[0];
		self::assertSame( array( '', 'blueprint.export', 'site', 'site', '', 'core', null ), array( $row['provider'], $row['operation'], $row['subject_type'], $row['subject_identity'], $row['context'], $row['provenance'], $row['purpose'] ) );
		$completions = array_values( array_filter( $database->prepared, static fn ( array $q ): bool => str_contains( $q['sql'], 'SET status =' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( array( 'succeeded', 'blueprint.exported', '', '' ), array_slice( $completions[0]['args'], 0, 4 ) );
		$facts = json_decode( (string) $completions[0]['args'][4], true );
		self::assertIsArray( $facts );
		return $facts;
	}

	/** @return list<string> */
	private function record_export( PackageBlueprint $blueprint, ActivityConnection $database ): array {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			return $this->capture_logs( fn (): mixed => $this->invoke_private( $this->make_controller( activity: new ActivityStore( $database, 'test_activity' ) ), 'record_export', $blueprint ) )[1];
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	private static function extract_attr( string $html, string $pattern ): string {
		self::assertSame( 1, preg_match( $pattern, $html, $match ), $pattern );
		$value = html_entity_decode( $match[1] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		self::assertNotSame( '', $value, $pattern );
		return $value;
	}

	private function make_temp_file( string $prefix, ?string $contents = null ): string {
		$path = tempnam( sys_get_temp_dir(), $prefix );
		self::assertIsString( $path );
		$this->track_temp_path( $path );
		if ( null !== $contents ) {
			self::assertNotFalse( file_put_contents( $path, $contents ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary archive fixture outside WordPress media handling.
		}
		return $path;
	}

	private function chmod_path( string $path, int $mode ): void {
		self::assertTrue( chmod( $path, $mode ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Models restricted or widened permissions on temporary fixture paths.
	}

	private function read_temp_file( string $path ): string|false {
		return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only temporary ZIP fixtures created by this test suite.
	}

	/** @return Closure(string, string, string, string, string, string, array<string, mixed>): array<string, mixed> */
	private static function release_inspect_callback( string $slug, string $main_file, string $tag = 'v1.2.3', string $version = '1.2.3', ?string $theme_slug = null, ?string $theme_main_file = null ): Closure {
		return static function ( string $p, string $type, string $l, string $id, string $tg, string $ch, array $context ) use ( $slug, $main_file, $tag, $version, $theme_slug, $theme_main_file ): array {
			unset( $p, $l, $id, $tg, $ch );
			return array(
				'ok'             => true,
				'code'           => 'release_inspected',
				'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, new RepositoryReleaseInspection( '366', $tag, $version, str_repeat( 'c', 40 ), 'plugin' === $type ? $slug : ( $theme_slug ?? $slug ), 'plugin' === $type ? $main_file : ( $theme_main_file ?? $main_file ), 'v2:' . str_repeat( 'a', 64 ) ) ),
				'retry_after'    => null,
				'cleanup_status' => 'complete',
				'rejections'     => null,
				'fault'          => null,
			);
		};
	}

	/** @param object|class-string $target */
	private function invoke_private( object|string $target, string $method, mixed ...$args ): mixed {
		return ( new ReflectionClass( is_string( $target ) ? $target : $target::class ) )->getMethod( $method )->invoke( is_object( $target ) ? $target : null, ...$args );
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	private function native_post( PortabilityController $controller, string $action, array $post = array() ): array {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array( 'action' => $action ) + $post;
		return $controller->handle_native_request();
	}

	/**
	 * @template T of PluginRepository|ThemeRepository
	 * @param class-string<T> $class_name
	 * @return T
	 */
	private function package_repo_stub( string $class_name, bool $installed = false ): PluginRepository|ThemeRepository {
		$repo = $this->createStub( $class_name );
		$repo->method( 'is_installed' )->willReturn( $installed );
		$repo->method( 'has_management_record' )->willReturn( false );
		return $repo;
	}

	private function package_operations( ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?DeploymentCoordinator $coordinator = null, ?ActivityStore $activity = null ): PackageOperationService {
		$plugins ??= $this->package_repo_stub( PluginRepository::class );
		$themes  ??= $this->package_repo_stub( ThemeRepository::class );
		$lock      = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'test-lock' );
		$lock->method( 'release' )->willReturn( true );
		if ( null === $coordinator ) {
			$coordinator = $this->createStub( DeploymentCoordinator::class );
			$coordinator->method( 'execute_manual' )->willReturn(
				array(
					'status'         => 'failed',
					'correlation_id' => '',
					'outcome_code'   => '',
				)
			);
		}
		return new PackageOperationService( $plugins, $themes, $coordinator, new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ), $lock, new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ), $activity );
	}

	private function make_controller( ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?ProviderRegistry $registry = null, ?SecretsFile $secrets = null, ?PackageOperationService $operations = null, ?ProviderSettingsPresenter $provider_settings = null, ?NativeProspectiveReleaseFacade $prospective = null, ?ProviderRegistry $providers = null, ?PublicRepositoryLookupProfileStore $public_lookup_profiles = null, ?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null, ?ProviderTabLinks $links = null, ?ActivityStore $activity = null, ?SecretsStorageProvisioner $secrets_storage = null, ?callable $verifier_clock = null ): PortabilityController {
		$catalog                  = new ProviderSecretPolicyCatalog();
		$plugins                ??= $this->package_repo_stub( PluginRepository::class );
		$themes                 ??= $this->package_repo_stub( ThemeRepository::class );
		$registry               ??= new ProviderRegistry( array(), $catalog );
		$secrets                ??= new SecretsFile( null, array(), $catalog );
		$public_lookup_profiles ??= new InMemoryPublicRepositoryLookupProfileStore();
		$application              = new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), new BlueprintRepositoryVerifier( $registry, $secrets, $verifier_clock ), $operations ?? $this->package_operations( $plugins, $themes, activity: $activity ), $secrets, prospective_releases: $prospective, providers: $providers, public_lookup_profiles: $public_lookup_profiles, branch_check_evidence: $branch_check_evidence ?? new RepositoryBranchCheckEvidenceStore(), activity: $activity, secrets_storage: $secrets_storage );
		$settings                 = $provider_settings ?? new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), $public_lookup_profiles, new InMemoryCredentialExpiryObservationStore() );
		return new PortabilityController( new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets, public_lookup_profiles: $public_lookup_profiles ), new BlueprintArchive(), $application, $settings, $links, $activity );
	}

	private function provider_policy( SecretsFile $secrets, string $provider = 'gh' ): ProviderCredentialPolicy {
		return ( new TemporaryCredentialProvider( $secrets->credentials_for( $provider ), 0, 'repository-id', provider_code: $provider ) )->get_credential_policy();
	}

	private function make_browsable_provider( string $code, string $label, ProviderCredentialPolicy $policy, ?Closure $resolver = null, string $kind_code = 'classic', string $kind_label = 'Classic token', string $kind_short = 'Classic' ): RepositoryProvider&ProviderCredentialPolicySupplier&RepositoryBrowser {
		$metadata = new ProviderMetadata( ProviderCode::parse( $code ), $label, 'https://example.test/', 'Owner', new ProviderAdminMetadata( array( new CredentialKindMetadata( $kind_code, $kind_label, $kind_short, '', array() ) ), array() ) );
		$resolve  = $resolver ?? static fn ( RepositoryLookupRequest $r ): RepositoryDescriptor => new RepositoryDescriptor( ProviderCode::parse( $code ), $r->locator, 'example', 'repository-id', false, 'main', $r->credential_id );
		return new class( $metadata, $resolve, $policy ) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier, RepositoryBrowser {
			public function __construct( ProviderMetadata $metadata, Closure $resolver, private readonly ProviderCredentialPolicy $policy ) {
				parent::__construct( $metadata, null, $resolver );
			}
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}
			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				return new RepositoryBrowseResult( array() );
			}
		};
	}

	private function make_release_prospective_facade( string $locator, string $slug, string $tag, string $version, ?callable $inspect_override = null, ?callable $acquire_override = null ): NativeProspectiveReleaseFacade {
		$details_url      = 'https://github.com/' . $locator . '/releases/tag/' . $tag;
		$release_provider = $this->createMockForIntersectionOfInterfaces( array( RepositoryProvider::class, RepositoryReleaseSupport::class ) );
		$release_provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$release_provider->method( 'resolve_repository' )->willReturnCallback( static fn ( RepositoryLookupRequest $r ): RepositoryDescriptor => new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $locator, $slug, 'repository-id', false, 'main', $r->credential_id ) );
		$release_provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/' . $locator );
		$release_provider->method( 'release_details_url' )->willReturn( $details_url );
		$release_provider->method( 'list_releases' )->willReturn(
			array(
				'candidates' => array(
					array(
						'release_identity'      => '366',
						'tag'                   => $tag,
						'version'               => $version,
						'prerelease'            => false,
						'publication_immutable' => true,
						'published_at'          => '2026-08-17T12:00:00Z',
						'details_url'           => $details_url,
						'expected_asset_names'  => array( $slug . '.zip' ),
					),
				),
			)
		);
		self::assertInstanceOf( RepositoryProvider::class, $release_provider );
		$bridge   = ( new FakeProtocol13ReleaseBridge( inspect_override: $inspect_override ?? self::release_inspect_callback( $slug, 'plugin.php', $tag, $version ), acquire_override: $acquire_override ) )->bridge();
		$registry = new ProviderRegistry( array( $release_provider ), new ProviderSecretPolicyCatalog() );
		return new NativeProspectiveReleaseFacade( new PackageRepositoryRequestResolver( $registry ), $this->createStub( WordPressCorePackageExecutor::class ), $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), $this->createStub( WordPressUpdaterLock::class ), $registry, can_manage: static fn ( string $type ): bool => \current_user_can( 'manage_options' ) && \current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' ), current_user_id: static fn (): int => 7, source_guard: new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ), unresolved_attempt: static fn (): bool => false, destination_exists: static fn (): bool => false, release_bridge: $bridge );
	}

	/**
	 * @template T
	 * @param callable(string): T $callback
	 * @return T
	 */
	private function with_uploaded_blueprint( PackageBlueprint $blueprint, callable $callback, #[\SensitiveParameter] ?string $password = null ): mixed {
		$file = $this->blueprint_archive( $blueprint, $password );
		$this->set_uploaded_blueprint( $file );
		return $callback( $file );
	}

	/** @param array<string, mixed> $post */
	private function preview_blueprint_html( PortabilityController $controller, PackageBlueprint $blueprint, array $post = array(), #[\SensitiveParameter] ?string $password = null ): string {
		$_POST = $post + ( null !== $password ? array( 'password' => $password ) : array() );
		try {
			$result = $this->with_uploaded_blueprint( $blueprint, static fn (): mixed => $controller->handle_preview(), $password );
			self::assertTrue( is_array( $result ) && ( $result['success'] ?? false ), is_string( $result['data']['message'] ?? null ) ? $result['data']['message'] : 'Expected preview success.' );
			self::assertIsString( $result['data']['html'] ?? null );
			return $result['data']['html'];
		} finally {
			$_POST = array();
		}
	}

	/**
	 * @param list<string> $args
	 * @param list<string> $ini_options
	 * @return array{stdout:string,stderr:string}
	 */
	private function run_php_probe( string $probe, array $args = array(), array $ini_options = array() ): array {
		$repo_root = (string) realpath( dirname( __DIR__, 2 ) );
		$command   = array( PHP_BINARY );
		foreach ( $ini_options as $ini ) {
			array_push( $command, '-d', $ini );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated child PHP process is required for open_basedir, disable_functions, and unremovable output buffers.
		$process = proc_open(
			array_merge( $command, array( '-r', $probe, '--', $repo_root ), $args ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$repo_root
		);
		self::assertIsResource( $process );
		$out = array(
			'stdout' => (string) stream_get_contents( $pipes[1] ),
			'stderr' => (string) stream_get_contents( $pipes[2] ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		array_map( 'fclose', $pipes );
		self::assertSame( 0, proc_close( $process ), $out['stderr'] );
		return $out;
	}

	/**
	 * @param list<string> $args
	 * @param list<string> $ini_options
	 * @return array<int|string, mixed>
	 */
	private function run_staged_export_probe( string $admin_ns_body, string $main_body, array $args = array(), array $ini_options = array() ): array {
		$result = $this->run_php_probe( "namespace RAN\\Admin {\n" . $admin_ns_body . "\n}\nnamespace {\n\trequire \$argv[1] . '/vendor/autoload.php';\n\t\$package = new \\RAN\\Portability\\BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'R_example', 'owner/example', 'main', null );\n\t\$blueprint = new \\RAN\\Portability\\PackageBlueprint( array( \$package ) );\n" . $this->probe_controller_php( bind_staged_export: true ) . "\n" . $main_body . "\n}", $args, $ini_options );
		self::assertSame( '', $result['stderr'] );
		$decoded = json_decode( $result['stdout'], true, 4, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/**
	 * @param array<string, mixed> $configuration
	 * @return array<string, mixed>
	 */
	private function profile_record( string $id, string $label = 'Saved profile', string $source = 'file', bool $configured = true, string $kind = 'classic', string $provider = 'gh', array $configuration = array() ): array {
		return array(
			'id'            => $id,
			'provider'      => $provider,
			'label'         => $label,
			'kind'          => $kind,
			'configuration' => $configuration,
			'source'        => $source,
			'immutable'     => 'constant' === $source,
			'configured'    => $configured,
			'self_destruct' => false,
			'destroy_on'    => null,
		);
	}

	private function saved_profile_secrets( ?ProviderSecretPolicyCatalog $catalog = null, #[\SensitiveParameter] string $secret = 'sentinel-portability-token', ?string $imported_profile_id = null ): PortabilityReadinessSpySecretsFile {
		$profile = $this->profile_record( 'saved-profile' );
		return new PortabilityReadinessSpySecretsFile( true, static fn ( string $p ): array => 'gh' === $p ? array( 'saved-profile' => $profile ) : array(), static fn ( string $p, ?string $id ): bool => 'gh' === $p && 'saved-profile' === $id, static fn ( string $p, ?string $id ): ?array => 'gh' === $p && 'saved-profile' === $id ? self::material_record( 'saved-profile', 'gh', 'classic', $secret ) : null, $imported_profile_id, $catalog );
	}

	private function package_stub( string $identifier = 'example/example.php', string $display_name = 'Example', string $provider = 'gh', string $repository = 'owner/repository', string $provider_repository_id = 'repository-id', string $credential_id = 'valid-profile', bool $is_private = false ): Package {
		return $this->createConfiguredStub(
			Package::class,
			array(
				'get_identifier'             => $identifier,
				'get_display_name'           => $display_name,
				'get_slug'                   => (string) strtok( $identifier, '/' ),
				'get_provider_code'          => $provider,
				'get_provider_repository_id' => $provider_repository_id,
				'get_repository'             => new ManagedRepository( $provider, $repository, $provider_repository_id, 'main', $is_private, $credential_id ),
				'get_branch'                 => 'main',
				'is_private'                 => $is_private,
				'get_subdirectory'           => null,
				'get_credential_id'          => $credential_id,
				'get_source'                 => PackageSource::BRANCH,
				'get_source_revision'        => 1,
			)
		);
	}

	private function dual_use_lookup_blueprint( string $label = 'Dual-use token' ): PackageBlueprint {
		$package = $this->blueprint_package();
		return new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'gh', $label, 'ghp_' . str_repeat( 'a', 36 ), array( $package ), 'classic', array( 'owner' => '' ), true ) ) );
	}

	private function probe_controller_php( string $activity_expr = 'null', bool $bind_staged_export = false ): string {
		$staged = $bind_staged_export ? ' $method = ( new \\ReflectionClass( $controller ) )->getMethod( \'staged_export_bytes\' );' : '';
		return '$probe_db = new \\RAN\\Storage\\Database( new \\stdClass() ); $probe_plugins = new \\RAN\\Storage\\PluginRepository( $probe_db ); $probe_themes = new \\RAN\\Storage\\ThemeRepository( $probe_db ); $probe_catalog = new \\RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog(); $probe_registry = new \\RAN\\RepositoryProvider\\ProviderRegistry( array(), $probe_catalog ); $probe_secrets = new \\RAN\\Secrets\\SecretsFile( null, array(), $probe_catalog, location_resolver: new \\RAN\\Secrets\\PrivateLocationCandidateResolver( $argv[1] ) ); $probe_lock = new \\RAN\\WordPress\\WordPressUpdaterLock(); $probe_attempts = new \\RAN\\Deployment\\DeploymentAttemptRepository( new \\stdClass(), \'wp_ran_attempts\', null, null, $probe_db ); $probe_ops = new \\RAN\\PackageOperationService( $probe_plugins, $probe_themes, new \\RAN\\Deployment\\DeploymentCoordinator( $probe_attempts, $probe_plugins, $probe_themes, $probe_registry, new \\RAN\\Deployment\\WordPressWorkerWakeup( $probe_attempts ), \'/tmp/maintenance\', $probe_lock ), new \\RAN\\PackageRemoval\\PackageRemovalService( $probe_plugins, $probe_themes, new \\RAN\\PackageRemoval\\WordPressPackageRemovalGateway(), null, $probe_lock ), $probe_lock ); $controller = new \\RAN\\Admin\\PortabilityController( new \\RAN\\Portability\\ManagedPackageBlueprintExporter( $probe_plugins, $probe_themes, $probe_secrets ), new \\RAN\\Portability\\BlueprintArchive(), new \\RAN\\Portability\\PortabilityApplicationService( new \\RAN\\Portability\\BlueprintReviewer( $probe_plugins, $probe_themes ), new \\RAN\\Portability\\BlueprintRepositoryVerifier( $probe_registry, $probe_secrets ), $probe_ops, $probe_secrets ), new \\RAN\\Admin\\ProviderSettingsPresenter( $probe_registry, $probe_secrets, new \\RAN\\Storage\\CredentialUsageReader( new \\stdClass(), \'wp_ran_packages\', $probe_db ) ), activity: ' . $activity_expr . ' );' . $staged;
	}

	private function export_controller( ?SecretsFile $secrets = null, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null ): PortabilityController {
		$plugins                               ??= $this->createConfiguredStub( PluginRepository::class, array( 'all_deployment_plugins' => array( 'example/example.php' => $this->package_stub() ) ) );
		$themes                                ??= $this->createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array() ) );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->export_activity                   = new ActivityConnection();
		return $this->make_controller( plugins: $plugins, themes: $themes, secrets: $secrets ?? new SecretsFile( null, array() ), activity: new ActivityStore( $this->export_activity, 'test_activity' ) );
	}

	/** @param-out TemporaryCredentialProvider $provider */
	private function preview_controller( SecretsFile $secrets, bool $installed = false, string $type = 'plugin', ?TemporaryCredentialProvider &$provider = null, ?NativeProspectiveReleaseFacade $prospective = null, ?ProviderCredentialStore $provider_credentials = null, ?ProviderSecretPolicyCatalog $catalog = null ): PortabilityController {
		$catalog ??= new ProviderSecretPolicyCatalog();
		$provider = new TemporaryCredentialProvider( $provider_credentials ?? $secrets->credentials_for( 'gh' ), 0, 'repository-id' );
		return $this->make_controller( plugins: $this->package_repo_stub( PluginRepository::class, $installed && 'plugin' === $type ), themes: $this->package_repo_stub( ThemeRepository::class, $installed && 'theme' === $type ), registry: new ProviderRegistry( array( $provider ), $catalog ), secrets: $secrets, prospective: $prospective );
	}

	private function blueprint_archive( PackageBlueprint $blueprint, #[\SensitiveParameter] ?string $password = null ): string {
		$key = hash( 'sha256', $blueprint->canonical_json() . "\0" . (string) $password );
		if ( ! isset( self::$archive_cache[ $key ] ) || ! is_file( self::$archive_cache[ $key ] ) ) {
			$file = tempnam( sys_get_temp_dir(), 'ran-booster-portability-controller-' );
			self::assertIsString( $file );
			( new BlueprintArchive() )->write_to( $file, $blueprint, $password );
			self::$archive_cache[ $key ] = $file;
		}
		return self::$archive_cache[ $key ];
	}

	private function blueprint_package( string $type = 'plugin', ?string $identifier = null, string $provider = 'gh' ): BlueprintPackage {
		return new BlueprintPackage( $type, $identifier ?? ( 'plugin' === $type ? 'example/example.php' : 'example-theme' ), 'Example', $provider, 'repository-id', 'owner/repository', 'main', null );
	}

	private function release_package( string $slug, string $main_file = 'plugin.php', string $channel = 'stable', string $type = 'plugin', ?string $locator = null, ?string $name = null ): BlueprintPackage {
		return new BlueprintPackage( $type, 'plugin' === $type ? $slug . '/' . $main_file : $slug, $name ?? 'Release', 'gh', 'repository-id', $locator ?? 'owner/' . $slug, '', null, new ManagedReleaseConfiguration( $slug, $main_file, $channel ) );
	}

	/**
	 * @param list<BlueprintPackage> $packages
	 * @param array<string, mixed>   $configuration
	 */
	private function blueprint_credential( string $provider = 'gh', string $label = 'Imported credential', #[\SensitiveParameter] string $secret = 'sentinel-portability-token', array $packages = array(), string $kind = 'classic', array $configuration = array(), bool $public_lookup = false ): BlueprintCredential {
		$refs = array_map(
			static fn ( BlueprintPackage $p ): array => array(
				'type'       => $p->type,
				'identifier' => $p->identifier,
			),
			$packages
		);
		return new BlueprintCredential( $provider, $label, $kind, $configuration, $secret, $refs, $public_lookup );
	}

	private function credential_blueprint(): PackageBlueprint {
		$package = $this->blueprint_package();
		return new PackageBlueprint( array( $package ), array( $this->blueprint_credential( packages: array( $package ) ) ) );
	}

	private function sign_row_review( PortabilityController $controller, PackageBlueprint $blueprint, int $row, string $requested_action, bool $adopt ): void {
		$targets = $this->invoke_private( $controller, 'target_credential_ids' );
		self::assertIsArray( $targets );
		$action = $this->invoke_private( $controller, 'row_review_nonce_action', $blueprint, $row, $requested_action, $adopt, $targets[ $row ] ?? null, $this->invoke_private( $controller, 'credential_decisions', $blueprint ) );
		self::assertIsString( $action );
		$_POST['review_nonce'] = \wp_create_nonce( $action );
	}

	private function set_uploaded_blueprint( string $file, string $filename = 'ran-booster-blueprint.zip' ): void {
		if ( is_file( $file ) ) {
			$upload = tempnam( sys_get_temp_dir(), 'ran-booster-portability-upload-' );
			self::assertIsString( $upload );
			self::assertTrue( copy( $file, $upload ) );
			$this->track_temp_path( $upload );
			$file = $upload;
		}
		$GLOBALS['ran_booster_repository_admin_uploaded_files'] = array( $file );
		$_FILES['blueprint']                                    = array(
			'error'    => UPLOAD_ERR_OK,
			'tmp_name' => $file,
			'name'     => $filename,
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused readiness spy belongs with controller behavior tests.
final class PortabilityReadinessSpySecretsFile extends SecretsFile {
	public int $readiness_checks          = 0;
	public int $import_calls              = 0;
	public int $temporary_credential_uses = 0;
	/** @var list<?string> */
	public array $material_reads = array();

	/**
	 * @param (Closure(string): array<string, array<string, mixed>>)|null  $profiles_provider
	 * @param (Closure(string, ?string): bool)|null                        $has_available_callback
	 * @param (Closure(string, ?string): (array<string, mixed>|null))|null $material_override
	 */
	public function __construct( private readonly bool $ready, private readonly ?Closure $profiles_provider = null, private readonly ?Closure $has_available_callback = null, private readonly ?Closure $material_override = null, private readonly ?string $imported_profile_id = null, ?ProviderSecretPolicyCatalog $catalog = null ) {
		parent::__construct( null, array(), $catalog ?? new ProviderSecretPolicyCatalog() );
	}
	public function assert_managed_storage_ready(): void {
		++$this->readiness_checks;
		if ( ! $this->ready ) {
			throw new RuntimeException( 'Test target storage is unavailable.' );
		}
	}
	/** @return array<string, array<string, mixed>> */
	public function credential_profiles( ProviderCode|string $provider ): array {
		return null !== $this->profiles_provider ? ( $this->profiles_provider )( (string) $provider ) : parent::credential_profiles( $provider );
	}
	public function has_available_credential( ProviderCode|string $provider, ?string $id = null ): bool {
		return null !== $this->has_available_callback ? ( $this->has_available_callback )( (string) $provider, $id ) : parent::has_available_credential( $provider, $id );
	}
	/** @return list<string> */
	public function import_credentials_if_absent( #[\SensitiveParameter] PackageBlueprint $blueprint, #[\SensitiveParameter] BlueprintCredential ...$credentials ): array {
		++$this->import_calls;
		return null !== $this->imported_profile_id ? array_fill( 0, count( $credentials ), $this->imported_profile_id ) : parent::import_credentials_if_absent( $blueprint, ...$credentials );
	}
	public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
		$this->material_reads[] = $id;
		$override               = null !== $this->material_override ? ( $this->material_override )( (string) $provider, $id ) : null;
		return $override ?? parent::credential_material( $provider, $id );
	}
	public function with_temporary_credential( ProviderCode|string $provider, array $metadata, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] callable $operation ): mixed {
		++$this->temporary_credential_uses;
		return parent::with_temporary_credential( $provider, $metadata, $secret, $operation );
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound -- The missing-extension fixture shadows only the archive namespace used by these controller tests.
namespace RAN\Portability;

/** Models a host with only sodium_compat while retaining the real extension for archive fixture creation. */
// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- The controller tests model native Sodium being absent even when the test runner has it loaded.
function extension_loaded( string $extension ): bool {
	return ( 'sodium' !== $extension || empty( $GLOBALS['ran_booster_test_without_blueprint_sodium'] ) ) && \extension_loaded( $extension );
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound -- The controller tests supply a deterministic wp_salt double when WordPress is not loaded.
namespace RAN\Admin;

if ( ! function_exists( __NAMESPACE__ . '\\wp_salt' ) ) {
	/** Deterministic nonce salt double for unit-only controller review-binding tests. */
	// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- Test double preserves the WordPress signature when WordPress is absent.
	function wp_salt( string $scheme = 'auth' ): string {
		return function_exists( '\\wp_salt' ) ? \wp_salt( $scheme ) : ( is_string( $GLOBALS['ran_booster_test_wp_salt'] ?? null ) ? $GLOBALS['ran_booster_test_wp_salt'] : 'fixture-nonce-salt' );
	}
}
