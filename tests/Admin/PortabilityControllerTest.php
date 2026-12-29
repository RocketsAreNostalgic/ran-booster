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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ProviderTabLinks;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\LocalSecretStoreUnavailable;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Portability\TemporaryCredentialProvider;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\AssertsNoPhpWarnings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use ZipArchive;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositorySourceGuardDatabase.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

final class PortabilityControllerTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use AssertsNoPhpWarnings;
	use CapturesBoosterLog;

	/** @var array<string, string> Immutable Blueprint ZIP fixtures keyed by canonical JSON + password. */
	private static array $archive_cache = array();

	/** Activity connection behind the latest export_controller(); refused and failed exports must leave it empty. */
	private ?ActivityConnection $export_activity = null;

	/** Snapshot of $_SERVER['REQUEST_METHOD'] restored in tearDown(). */
	private mixed $original_request_method = null;

	/** @var list<string> Temporary test files unlinked automatically in tearDown(). */
	private array $temp_files = array();

	/** @var list<string> Temporary test directories removed in reverse order in tearDown(). */
	private array $temp_dirs = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		$this->original_request_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$this->reset_test_globals();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		foreach ( $this->temp_files as $path ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes temporary test fixtures created outside WordPress media handling.
				unlink( $path );
			}
		}
		$this->temp_files = array();
		foreach ( array_reverse( $this->temp_dirs ) as $dir ) {
			if ( is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes temporary fixture directories created outside WordPress media handling.
				rmdir( $dir );
			}
		}
		$this->temp_dirs = array();
		$this->reset_test_globals();
		if ( null === $this->original_request_method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->original_request_method;
		}
		( new ReflectionProperty( ActivityStore::class, 'discarding' ) )->setValue( null, false );
		parent::tearDown();
	}

	private function reset_test_globals(): void {
		$_FILES = array();
		$_POST  = array();
		unset(
			$_SERVER['HTTP_HX_REQUEST'],
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_repository_admin_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_nonce_result'],
			$GLOBALS['ran_booster_repository_admin_capabilities'],
			$GLOBALS['ran_booster_repository_admin_uploaded_files'],
			$GLOBALS['ran_booster_repository_admin_file_read'],
			$GLOBALS['ran_booster_repository_admin_temporary_files'],
			$GLOBALS['ran_booster_repository_admin_temp_dir'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_test_without_blueprint_sodium'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_plugin_repository_test_plugins'],
			$GLOBALS['ran_booster_theme_repository_test_themes']
		);
		$this->export_activity = null;
	}

	/* =========================================================================
	 * C1: export_filename()
	 * ========================================================================= */

	#[DataProvider( 'export_filename_sites' )]
	public function test_export_filename_uses_the_site_host_and_utc( string $site_url, string $host ): void {
		$timezone = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC output is independent of the PHP process timezone.
		date_default_timezone_set( 'Pacific/Auckland' );
		try {
			$filename = $this->invoke_private( $this->make_controller(), 'export_filename', $site_url, 1793181600 );
			self::assertIsString( $filename );
			self::assertSame( '20261028-100000_' . $host . '_ran_booster_blueprint.zip', $filename );
			self::assertSame( 1, substr_count( $filename, '.' ) );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $timezone );
		}
	}

	/** @return array<string, array{string, string}> */
	public static function export_filename_sites(): array {
		$has_idna = function_exists( 'idn_to_ascii' ) && defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) && defined( 'INTL_IDNA_VARIANT_UTS46' );

		return array(
			'example'           => array( 'https://example.com/', 'examplecom' ),
			'domain and port'   => array( 'https://WWW.Example.com:8443/path', 'wwwexamplecom' ),
			'subdomain'         => array( 'https://a.b.example.com/', 'abexamplecom' ),
			'ipv4 site'         => array( 'http://192.0.2.1:8080/', '192021' ),
			'local site'        => array( 'http://localhost:10008/', 'localhost' ),
			'ipv6 site'         => array( 'http://[::1]:8080/', 'ipv6---1' ),
			'mapped ipv6'       => array( 'http://[::ffff:192.0.2.1]/', 'ipv6---ffff-192021' ),
			'ipv6 lookalike'    => array( 'https://ipv6---1-address/', 'ipv6---1-address' ),
			'utf8 lookalike'    => array( 'https://utf8-42c39c434845522e6465/', 'utf8-42c39c434845522e6465' ),
			'utf8 dns labels'   => array( 'https://utf8.42c39c434845522e6465/', 'utf842c39c434845522e6465' ),
			'collapsed a.bc'    => array( 'https://a.bc/', 'abc' ),
			'collapsed ab.c'    => array( 'https://ab.c/', 'abc' ),
			'reserved marker'   => array( 'https://utf8__42c39c434845522e6465/', 'site' ),
			'reserved ipv6'     => array( 'https://ipv6__--1/', 'site' ),
			'no host'           => array( '/relative', 'site' ),
			'only dots'         => array( 'https://.../', 'site' ),
			'empty label'       => array( 'https://example..com/', 'site' ),
			'bad label'         => array( 'https://-example.com/', 'site' ),
			'label too long'    => array( 'https://' . str_repeat( 'a', 64 ) . '.com/', 'site' ),
			'unsafe host'       => array( 'https://foo_bar.example/', 'site' ),
			'userinfo'          => array( 'https://user:pass@EXAMPLE.com/', 'site' ),
			'long host'         => array( 'https://' . str_repeat( 'a', 60 ) . '.' . str_repeat( 'b', 60 ) . '/', str_repeat( 'a', 60 ) . str_repeat( 'b', 60 ) ),
			'maximum host'      => array( 'https://' . implode( '.', array_merge( array_fill( 0, 4, str_repeat( 'a', 50 ) ), array( str_repeat( 'b', 13 ) ) ) ) . '/', str_repeat( 'a', 200 ) . str_repeat( 'b', 13 ) ),
			'oversized host'    => array( 'https://' . implode( '.', array_merge( array_fill( 0, 4, str_repeat( 'a', 50 ) ), array( str_repeat( 'b', 14 ) ) ) ) . '/', 'site' ),
			'header control'    => array( "https://example.com\r\nX-Forged.example/", 'site' ),
			'idn uppercase'     => array( 'https://BÜCHER.de/', $has_idna ? 'xn--bcher-kvade' : 'utf8-' . bin2hex( 'BÜCHER.de' ) ),
			'idn sharp s'       => array( 'https://faß.de/', $has_idna ? 'xn--fa-hiade' : 'utf8-' . bin2hex( 'faß.de' ) ),
			'idn encoded slash' => array( 'https://bücher%2f.example/', 'site' ),
			'idn underscore'    => array( 'https://bücher_unsafe.example/', 'site' ),
			'idn invalid utf8'  => array( "https://bad\xc3.example/", 'site' ),
		);
	}

	/* =========================================================================
	 * C2: row() projection, update_uri_mismatch_warning(), reason_html()
	 * ========================================================================= */

	public function test_row_projects_verified_repository_into_adopt_reasons(): void {
		$controller = $this->make_controller();
		$branch_row = $this->invoke_private(
			$controller,
			'row',
			new BlueprintPlanItem( new BlueprintPackage( 'plugin', 'demo/plugin.php', 'Demo', 'gh', 'repo-id', 'owner/alias', 'main', null ), TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/canonical' )
		);
		$rel_row    = $this->invoke_private(
			$controller,
			'row',
			new BlueprintPlanItem( $this->release_package( 'demo', 'plugin.php', 'stable', locator: 'owner/alias' ), TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/canonical' )
		);
		self::assertIsArray( $branch_row );
		self::assertIsArray( $rel_row );
		self::assertSame( 'Repository owner/canonical verified; ready to connect. Existing files and activation will be preserved.', $branch_row['reason'] );
		self::assertSame( 'Repository owner/canonical verified. Release readiness will be checked when applying; files and activation will be preserved.', $rel_row['reason'] );
	}

	/** @return iterable<string, array{string, ?string, bool, ?string}> */
	public static function update_uri_warning_cases(): iterable {
		yield 'matching repository' => array( 'https://provider.example.test/owner/repository', 'https://provider.example.test/owner/repository', false, null );
		yield 'matching with .git suffix' => array( 'https://provider.example.test/owner/repository.git', 'https://provider.example.test/owner/repository', false, null );
		yield 'literal false' => array( 'false', 'https://provider.example.test/owner/repository', false, null );
		yield 'empty string' => array( '', 'https://provider.example.test/owner/repository', false, null );
		yield 'missing expected URL' => array( 'https://provider.example.test/other/repo', null, false, null );
		yield 'mismatched repo' => array( 'https://provider.example.test/other/repo', 'https://provider.example.test/owner/repository', true, 'https://provider.example.test/other/repo' );
		yield 'mismatched host' => array( 'https://wordpress.org/themes/example', 'https://provider.example.test/owner/repository', true, 'https://wordpress.org/themes/example' );
		yield 'long multibyte truncated safely' => array( 'https://updates.example.test/' . str_repeat( 'é', 140 ), 'https://provider.example.test/owner/repository', true, 'https://updates.example.test/' );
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

	public function test_adopt_row_projects_local_installed_name_and_update_uri_warning_for_plugin_and_theme(): void {
		$GLOBALS['ran_booster_plugin_repository_test_plugins'] = array(
			'example/example.php' => array(
				'Name'      => 'Local <script>Plugin</script>',
				'UpdateURI' => 'https://provider.example.test/other/repo',
			),
		);
		$GLOBALS['ran_booster_theme_repository_test_themes']   = array(
			'example-theme' => new class() {
				public function exists(): bool {
					return true;
				}
				public function errors(): false {
					return false;
				}
				public function get( string $header ): string {
					return 'Name' === $header ? 'Local Theme' : ( 'UpdateURI' === $header ? 'https://wordpress.org/themes/example' : '' );
				}
			},
		);
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), true );
		$plugin_row = $this->invoke_private( $controller, 'row', new BlueprintPlanItem( $this->blueprint_package(), TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/repository', verified_web_url: 'https://provider.example.test/owner/repository' ) );
		$theme_row  = $this->invoke_private( $controller, 'row', new BlueprintPlanItem( $this->blueprint_package( 'theme', 'example-theme' ), TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/repository', verified_web_url: 'https://provider.example.test/owner/repository' ) );
		self::assertIsArray( $plugin_row );
		self::assertIsArray( $theme_row );
		self::assertSame( 'Local <script>Plugin</script>', $plugin_row['installed_name'] ?? null );
		self::assertStringContainsString( 'https://provider.example.test/other/repo', (string) ( $plugin_row['update_uri_warning'] ?? '' ) );
		self::assertSame( 'Local Theme', $theme_row['installed_name'] ?? null );
		self::assertStringContainsString( 'https://wordpress.org/themes/example', (string) ( $theme_row['update_uri_warning'] ?? '' ) );
	}

	/** @return iterable<string, array{TargetPackageReason, bool, array<string, bool>, ?string, ?string}> */
	public static function reason_html_cases(): iterable {
		$all = self::caps();
		foreach ( array(
			array( TargetPackageReason::BRANCH_SOURCES_PAUSED, 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources', 'Settings' ),
			array( TargetPackageReason::LOCK_UNAVAILABLE, 'admin.php?page=ran-booster&tab=troubleshooting&panel=activity', 'Activity' ),
			array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, 'plugins.php', 'conflicting deployment plugins' ),
			array( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, 'admin.php?page=ran-booster-settings#ran-booster-storage', 'secure storage' ),
		) as list( $reason, $path, $label ) ) {
			yield 'single-site linked ' . $reason->value => array( $reason, false, $all, 'https://example.test/wp-admin/' . $path, $label );
			yield 'multisite linked ' . $reason->value => array( $reason, true, $all, 'https://example.test/wp-admin/network/' . $path, $label );
		}
		yield 'unlinked reason stays plain' => array( TargetPackageReason::REPOSITORY_ACCESS_FAILED, false, $all, null, null );
		yield 'single-site missing activate_plugins' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, false, self::caps( activate_plugins: false ), null, null );
		yield 'multisite missing manage_network_plugins' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, true, self::caps( manage_network_plugins: false ), null, null );
		yield 'missing manage_options omits settings link' => array( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, false, self::caps( manage_options: false ), null, null );
		yield 'activate_plugins only still links plugins' => array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, false, self::caps( manage_options: false ), 'https://example.test/wp-admin/plugins.php', 'conflicting deployment plugins' );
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

	public function test_render_review_strips_disallowed_tags_from_reason_html_while_preserving_safe_links(): void {
		$html = (string) $this->invoke_private(
			$this->make_controller(),
			'render_review',
			array(
				array(
					'name'        => 'Example',
					'identifier'  => 'example/example.php',
					'type'        => 'Plugin',
					'action'      => 'blocked',
					'reason'      => 'Plain fallback',
					'reason_html' => 'Check <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">secure storage</a><script>alert(1)</script>.',
				),
			)
		);
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">secure storage</a>', $html );
	}

	/* =========================================================================
	 * C3: Stateless HMAC review-nonce binding (Branch, Release, Secret-swap, AJAX Lookup)
	 * ========================================================================= */

	public function test_controller_generated_release_review_nonce_accepts_its_exact_apply_round_trip_and_refuses_changed_intent(): void {
		$blueprint     = new PackageBlueprint(
			array(
				$this->release_package( 'release', 'release.php', 'stable', locator: 'owner/repository' ),
				$this->release_package( 'release-theme', 'style.css', 'stable', 'theme', 'owner/repository', 'Release theme' ),
			)
		);
		$install_calls = 0;
		$facade        = $this->make_release_prospective_facade(
			'owner/repository',
			'release',
			'v1.2.3<script>',
			'1.2.3',
			false,
			inspect_override: self::release_inspect_callback( 'release', 'release.php', 'v1.2.3<script>', '1.2.3', 'release-theme', 'style.css' ),
			acquire_override: static function () use ( &$install_calls ): array {
				++$install_calls;
				return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'invalid_release' ), 'complete' );
			}
		);
		$controller    = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), provider: $provider, prospective: $facade );
		$html          = $this->preview_blueprint_html( $controller, $blueprint );
		self::assertStringContainsString( 'Reviewed release 1.2.3 (v1.2.3&lt;script&gt;). Booster installs the Git provider’s first candidate, which may not be the newest.', $html );
		self::assertStringNotContainsString( '<script>', $html );
		$review_json  = self::extract_attr( $html, '/data-portability-release-review="([^"]+)"/' );
		$review_nonce = self::extract_attr( $html, '/data-portability-release-review-nonce="([^"]+)"/' );
		self::assertIsArray( json_decode( $review_json, true ) );

		$file = $this->blueprint_archive( $blueprint );
		$this->set_uploaded_blueprint( $file );
		$base = array(
			'row'                  => '0',
			'review_action'        => 'install',
			'selected_rows'        => array( '0' ),
			'release_review'       => $review_json,
			'release_review_nonce' => $review_nonce,
		);

		foreach ( array(
			'missing nonce' => null,
			'forged nonce'  => 'forged-release-review-nonce',
		) as $label => $bad_nonce ) {
			$provider->credential_ids = array();
			$_POST                    = $base;
			if ( null === $bad_nonce ) {
				unset( $_POST['release_review_nonce'] );
			} else {
				$_POST['release_review_nonce'] = $bad_nonce;
			}
			$this->start_log_capture();
			$refused = $controller->handle_apply();
			$lines   = $this->captured_log_lines();
			$this->stop_log_capture();
			self::assertTrue( $refused['success'], $label );
			self::assertSame( 'skipped', $refused['data']['status'], $label );
			self::assertStringContainsString( 'reviewed release evidence changed or expired', $refused['data']['message'], $label );
			self::assertSame( array( '[ran-booster] Blueprint package apply finished. {"operation":"portability_apply","outcome_code":"skipped","state":"none","package_slug":"release"}' ), $lines, $label );
			self::assertSame( array(), $provider->credential_ids, $label );
			self::assertSame( 0, $install_calls, $label );
		}

		// Current nonce tick and previous WordPress nonce tick (2) are both accepted.
		foreach ( array( null, 2 ) as $i => $tick ) {
			$_POST = $base;
			if ( null !== $tick ) {
				$GLOBALS['ran_booster_repository_admin_nonce_result'] = $tick;
			}
			$accepted = $controller->handle_apply();
			unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			self::assertTrue( $accepted['success'] );
			self::assertSame( 'failed', $accepted['data']['status'] );
			self::assertSame( $i + 1, $install_calls );
		}

		$changed_artifact = $this->blueprint_archive( new PackageBlueprint( array( $this->release_package( 'release', 'release.php', 'stable', locator: 'owner/repository', name: 'Changed release' ), $blueprint->packages[1] ) ) );
		foreach ( array(
			'changed artifact'          => fn (): string => $changed_artifact,
			'changed row'               => static function (): ?string {
				$_POST['row'] = '1';
				return null;
			},
			'changed credential intent' => static function (): ?string {
				$_POST['target_credentials'] = array( 0 => 'other-profile' );
				return null;
			},
		) as $label => $change ) {
			$_POST  = $base;
			$upload = $change();
			$this->set_uploaded_blueprint( $upload ?? $file );
			$result = $controller->handle_apply();
			self::assertTrue( $result['success'], $label );
			self::assertSame( 'skipped', $result['data']['status'], $label );
			self::assertStringContainsString( 'reviewed release evidence changed or expired', $result['data']['message'], $label );
			self::assertSame( 2, $install_calls, $label );
		}
	}

	#[DataProvider( 'branch_review_actions' )]
	public function test_controller_generated_branch_review_nonce_admits_its_unchanged_apply_and_refuses_changed_intent( bool $installed ): void {
		$action     = $installed ? 'adopt' : 'install';
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package(), $this->blueprint_package( 'plugin', 'second/second.php' ) ) );
		$secrets    = new PortabilityReadinessSpySecretsFile( true );
		$controller = $this->preview_controller( $secrets, $installed, provider: $provider );
		$html       = $this->preview_blueprint_html( $controller, $blueprint );
		self::assertStringContainsString( 'data-portability-action="' . $action . '"', $html );
		self::assertStringNotContainsString( 'data-portability-release-review-nonce', $html );
		$file     = $this->blueprint_archive( $blueprint );
		$variants = array(
			'changed display name' => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Changed', 'gh', 'repository-id', 'owner/repository', 'main', null ), $blueprint->packages[1] ) ) ),
			'changed repository'   => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/other', 'main', null ), $blueprint->packages[1] ) ) ),
			'changed branch'       => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'develop', null ), $blueprint->packages[1] ) ) ),
			'changed subdirectory' => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', 'packages/example' ), $blueprint->packages[1] ) ) ),
		);
		$nonce    = $this->rendered_review_nonce( $html, 0 );
		$reviewed = static fn (): array => array(
			'row'           => '0',
			'review_action' => $action,
			'adopt'         => $installed ? '1' : '0',
			'selected_rows' => array( '0' ),
			'review_nonce'  => $nonce,
		);
		$apply    = function ( array $post, ?string $upload = null ) use ( $controller, $file, $secrets, &$provider ): array {
			$this->reset_apply_spies( $secrets, $provider );
			$this->set_uploaded_blueprint( $upload ?? $file );
			$_POST = $post;
			return $controller->handle_apply();
		};

		foreach ( array( 1, 2, null ) as $tick ) {
			if ( null === $tick ) {
				unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			} else {
				$GLOBALS['ran_booster_repository_admin_nonce_result'] = $tick;
			}
			$accepted = $apply( $reviewed() );
			unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			self::assertTrue( $accepted['success'] );
			self::assertStringNotContainsString( 'reviewed selection changed or expired', $accepted['data']['message'] );
			self::assertNotSame( array(), $provider->credential_ids );
		}

		$changes = array(
			'missing nonce'           => static fn ( array $p ): array => array_diff_key( $p, array( 'review_nonce' => true ) ),
			'forged nonce'            => static fn ( array $p ): array => array( 'review_nonce' => 'forged-review-nonce' ) + $p,
			'release nonce field'     => static fn ( array $p ): array => array( 'release_review_nonce' => $p['review_nonce'] ) + array_diff_key( $p, array( 'review_nonce' => true ) ),
			'changed row'             => static fn ( array $p ): array => array( 'row' => '1' ) + $p,
			'changed action'          => static fn ( array $p ): array => array( 'review_action' => 'install' === $p['review_action'] ? 'adopt' : 'install' ) + $p,
			'changed adoption'        => static fn ( array $p ): array => array( 'adopt' => '1' === $p['adopt'] ? '0' : '1' ) + $p,
			'added target credential' => static fn ( array $p ): array => array( 'target_credentials' => array( 0 => 'other-profile' ) ) + $p,
		);
		foreach ( $changes as $label => $change ) {
			$this->assert_review_again( $apply( $change( $reviewed() ) ), $secrets, $provider, $label );
		}
		foreach ( $variants as $label => $variant ) {
			$this->assert_review_again( $apply( $reviewed(), $variant ), $secrets, $provider, $label );
		}
	}

	#[DataProvider( 'branch_review_actions' )]
	public function test_branch_review_nonce_binds_the_reviewed_credential_decisions( bool $installed ): void {
		$password  = 'correct-horse-battery-staple';
		$blueprint = $this->credential_blueprint();
		$secrets   = new PortabilityReadinessSpySecretsFile( true );
		$store     = $this->createStub( ProviderCredentialStore::class );
		$store->method( 'credential_material' )->willReturn( array( 'secret' => 'sentinel-portability-token' ) );
		$controller = $this->preview_controller( $secrets, $installed, provider: $provider, provider_credentials: $store );
		$html       = $this->preview_blueprint_html( $controller, $blueprint, array( 'credential_decisions' => array( self::decision( 'import' ) ) ), $password );
		$base       = array(
			'row'                  => '0',
			'review_action'        => $installed ? 'adopt' : 'install',
			'adopt'                => $installed ? '1' : '0',
			'selected_rows'        => array( '0' ),
			'password'             => $password,
			'credential_decisions' => array( self::decision( 'import' ) ),
			'review_nonce'         => $this->rendered_review_nonce( $html, 0 ),
		);

		$this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $base, $controller, $secrets, &$provider ): void {
				foreach ( array(
					'existing target' => array( self::decision( 'target', 'saved-profile' ) ),
					'no credential'   => array( self::decision( 'leave' ) ),
					'no decision'     => array(),
				) as $label => $decisions ) {
					$this->reset_apply_spies( $secrets, $provider );
					$_POST = array( 'credential_decisions' => $decisions ) + $base;
					$this->assert_review_again( $controller->handle_apply(), $secrets, $provider, $label );
				}

				$this->reset_apply_spies( $secrets, $provider );
				$_POST    = $base;
				$accepted = $controller->handle_apply();
				self::assertTrue( $accepted['success'] );
				self::assertStringNotContainsString( 'reviewed selection changed or expired', $accepted['data']['message'] );
				self::assertGreaterThan( 0, $secrets->temporary_credential_uses );
			},
			$password
		);
	}

	public function test_review_nonces_reject_secret_only_replacement_in_uploaded_blueprint(): void {
		$password    = 'correct-horse-battery-staple';
		$branch_pkg  = $this->blueprint_package();
		$make_cred   = fn ( BlueprintPackage $pkg, string $secret ): BlueprintCredential => $this->blueprint_credential( 'gh', 'Portable token', $secret, array( $pkg ), 'classic', array( 'owner' => '' ) );
		$branch_base = new PackageBlueprint( array( $branch_pkg ), array( $make_cred( $branch_pkg, 'ghp_' . str_repeat( 'a', 36 ) ) ) );
		$branch_swap = new PackageBlueprint( array( $branch_pkg ), array( $make_cred( $branch_pkg, 'ghp_' . str_repeat( 'z', 36 ) ) ) );
		self::assertSame( $branch_base->artifact_identity(), $branch_swap->artifact_identity() );

		$catalog = new ProviderSecretPolicyCatalog();
		$secrets = new PortabilityReadinessSpySecretsFile( true, catalog: $catalog );
		$store   = $this->createStub( ProviderCredentialStore::class );
		$store->method( 'credential_material' )->willReturn( array( 'secret' => 'sentinel-portability-token' ) );
		$facade     = $this->make_release_prospective_facade( 'owner/repository', 'release', 'v1.2.3', '1.2.3', false, inspect_override: self::release_inspect_callback( 'release', 'release.php' ) );
		$controller = $this->preview_controller( $secrets, false, provider: $provider, prospective: $facade, provider_credentials: $store, catalog: $catalog );
		$import     = array( self::decision( 'import' ) );
		$html       = $this->preview_blueprint_html( $controller, $branch_base, array( 'credential_decisions' => $import ), $password );

		$this->with_uploaded_blueprint(
			$branch_swap,
			function () use ( $controller, $html, $import, $password, $secrets, &$provider ): void {
				$this->reset_apply_spies( $secrets, $provider );
				$_POST = array(
					'row'                  => '0',
					'review_action'        => 'install',
					'adopt'                => '0',
					'selected_rows'        => array( '0' ),
					'password'             => $password,
					'credential_decisions' => $import,
					'review_nonce'         => $this->rendered_review_nonce( $html, 0 ),
				);
				$this->assert_review_again( $controller->handle_apply(), $secrets, $provider, 'branch secret-only replacement' );
			},
			$password
		);

		$release_pkg  = $this->release_package( 'release', 'release.php', 'stable', locator: 'owner/repository' );
		$release_base = new PackageBlueprint( array( $release_pkg ), array( $make_cred( $release_pkg, 'ghp_' . str_repeat( 'a', 36 ) ) ) );
		$release_swap = new PackageBlueprint( array( $release_pkg ), array( $make_cred( $release_pkg, 'ghp_' . str_repeat( 'z', 36 ) ) ) );
		self::assertSame( $release_base->artifact_identity(), $release_swap->artifact_identity() );

		$release_html        = $this->preview_blueprint_html( $controller, $release_base, array( 'credential_decisions' => $import ), $password );
		$release_review_json = self::extract_attr( $release_html, '/data-portability-release-review="([^"]+)"/' );
		$release_nonce       = self::extract_attr( $release_html, '/data-portability-release-review-nonce="([^"]+)"/' );

		$this->with_uploaded_blueprint(
			$release_swap,
			function () use ( $controller, $import, $password, $release_nonce, $release_review_json, $secrets, &$provider ): void {
				$this->reset_apply_spies( $secrets, $provider );
				$_POST  = array(
					'row'                  => '0',
					'review_action'        => 'install',
					'selected_rows'        => array( '0' ),
					'password'             => $password,
					'credential_decisions' => $import,
					'release_review'       => $release_review_json,
					'release_review_nonce' => $release_nonce,
				);
				$result = $controller->handle_apply();
				self::assertIsArray( $result );
				self::assertTrue( $result['success'] );
				self::assertSame( 'skipped', $result['data']['status'] );
				self::assertSame( 'The reviewed release evidence changed or expired. Review the Blueprint again.', $result['data']['message'] );
				self::assertSame( 0, $secrets->import_calls );
				self::assertSame( 0, $secrets->temporary_credential_uses );
			},
			$password
		);
	}

	public function test_ajax_lookup_review_nonce_admits_reviewed_apply_and_refuses_missing_tampered_or_cross_scope_nonces(): void {
		$password     = 'correct-horse-battery-staple';
		$credential_0 = $this->blueprint_credential( 'gh', 'GitHub lookup', 'ghp_' . str_repeat( 'a', 36 ), array(), 'classic', array( 'owner' => '' ), true );
		$credential_1 = $this->blueprint_credential( 'bb', 'Bitbucket lookup', 'bb_' . str_repeat( 'b', 36 ), array(), 'token', array( 'workspace' => 'acme' ), true );
		$blueprint    = new PackageBlueprint( array( $this->blueprint_package() ), array( $credential_0, $credential_1 ) );
		$file         = $this->blueprint_archive( $blueprint, $password );
		$variants     = array(
			'changed package'             => $this->blueprint_archive( new PackageBlueprint( array( $this->blueprint_package( 'plugin', 'other/other.php' ) ), array( $credential_0, $credential_1 ) ), $password ),
			'secret-only credential swap' => $this->blueprint_archive( new PackageBlueprint( array( $this->blueprint_package() ), array( $this->blueprint_credential( 'gh', 'GitHub lookup', 'ghp_' . str_repeat( 'z', 36 ), array(), 'classic', array( 'owner' => '' ), true ), $credential_1 ) ), $password ),
			'changed provider'            => $this->blueprint_archive( new PackageBlueprint( array( $this->blueprint_package() ), array( $this->blueprint_credential( 'bb', 'GitHub lookup', 'ghp_' . str_repeat( 'a', 36 ), array(), 'classic', array( 'owner' => '' ), true ) ) ), $password ),
		);
		$catalog      = new ProviderSecretPolicyCatalog();
		$secrets      = new PortabilityReadinessSpySecretsFile( true, has_available_callback: static fn ( string $provider, ?string $id ): bool => ( 'gh' === $provider && 'saved-profile' === $id ) || ( 'bb' === $provider && 'saved-bb' === $id ), catalog: $catalog );
		$registry     = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets, 'gh' ) ), $this->make_browsable_provider( 'bb', 'Bitbucket', $this->provider_policy( $secrets, 'bb' ) ) ), $catalog );
		$lookups      = new InMemoryPublicRepositoryLookupProfileStore();
		$evidence     = new PortabilityEvidenceSpyStore();
		$controller   = $this->make_controller( registry: $registry, secrets: $secrets, providers: $registry, public_lookup_profiles: $lookups, branch_check_evidence: $evidence );

		$html         = $this->preview_blueprint_html( $controller, $blueprint, array(), $password );
		$card_nonce_0 = self::extract_attr( $html, '/id="ran-booster-portability-credentials-lookup-0"[^>]*\sdata-portability-lookup-review-nonce="([^"]+)"/' );
		$native_nonce = self::extract_attr( $html, '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/' );
		self::assertNotSame( $native_nonce, $card_nonce_0 );

		$reviewed = static fn (): array => array(
			'password'            => $password,
			'lookup'              => '0',
			'lookup_action'       => 'target',
			'lookup_target_id'    => 'saved-profile',
			'lookup_expected'     => '',
			'lookup_review_nonce' => $card_nonce_0,
		);
		$apply    = function ( array $post, ?string $upload = null ) use ( $controller, $file ): array {
			$this->set_uploaded_blueprint( $upload ?? $file );
			$_POST = $post;
			$res   = $controller->handle_apply();
			self::assertIsArray( $res );
			return $res;
		};

		$changes        = array(
			'missing nonce'              => static fn ( array $p ): array => array_diff_key( $p, array( 'lookup_review_nonce' => true ) ),
			'non-string nonce'           => static fn ( array $p ): array => array( 'lookup_review_nonce' => array( $p['lookup_review_nonce'] ) ) + $p,
			'forged nonce'               => static fn ( array $p ): array => array( 'lookup_review_nonce' => 'forged-lookup-review-nonce' ) + $p,
			'native lookup review nonce' => static fn ( array $p ): array => array( 'lookup_review_nonce' => $native_nonce ) + $p,
			'cross-expected setting'     => static fn ( array $p ): array => array( 'lookup_expected' => 'other-profile' ) + $p,
			'missing expected setting'   => static fn ( array $p ): array => array_diff_key( $p, array( 'lookup_expected' => true ) ),
			'cross-ordinal replay'       => static fn ( array $p ): array => array(
				'lookup'           => '1',
				'lookup_target_id' => 'saved-bb',
			) + $p,
		);
		$assert_refused = static function ( array $refused, string $label ) use ( $lookups, $secrets, $evidence ): void {
			self::assertTrue( $refused['success'], $label );
			self::assertSame( 'skipped', $refused['data']['status'] ?? null, $label );
			self::assertSame( 'The reviewed selection changed or expired. Review the Blueprint again.', $refused['data']['message'] ?? null, $label );
			self::assertSame( 'none', $refused['data']['credential_state'] ?? null, $label );
			self::assertSame( array(), $lookups->profiles, $label );
			self::assertSame( 0, $secrets->import_calls, $label );
			self::assertSame( 0, $evidence->bumps, $label );
		};
		foreach ( $changes as $label => $change ) {
			$assert_refused( $apply( $change( $reviewed() ) ), $label );
		}
		foreach ( $variants as $label => $variant_file ) {
			$assert_refused( $apply( $reviewed(), $variant_file ), $label );
		}

		foreach ( array( 1, 2, null ) as $tick ) {
			$lookups->profiles = array();
			$evidence->bumps   = 0;
			if ( null === $tick ) {
				unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			} else {
				$GLOBALS['ran_booster_repository_admin_nonce_result'] = $tick;
			}
			$accepted = $apply( $reviewed() );
			self::assertTrue( $accepted['success'] );
			self::assertSame( 'lookup_set', $accepted['data']['status'] ?? null );
			self::assertSame( array( 'gh' => 'saved-profile' ), $lookups->profiles );
			self::assertSame( 1, $evidence->bumps );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function branch_review_actions(): iterable {
		yield 'branch install' => array( false );
		yield 'branch adopt' => array( true );
	}

	/* =========================================================================
	 * C4: Auth/nonce refusals, notice markup, HTMX preview, strict bounded parsers
	 * ========================================================================= */

	/** @return array<string, array{string, bool, bool, bool, int, string}> */
	public static function preview_and_apply_refusal_cases(): array {
		return array(
			'preview unauthorized'   => array( 'handle_preview', false, true, false, 403, 'You do not have permission to manage Blueprints.' ),
			'preview missing upload' => array( 'handle_preview', true, true, false, 400, 'Choose a valid Blueprint ZIP.' ),
			'preview invalid nonce'  => array( 'handle_preview', true, false, true, 403, 'Your session expired. Reload the page and try again.' ),
			'apply unauthorized'     => array( 'handle_apply', false, true, false, 403, 'You do not have permission to manage Blueprints.' ),
			'apply invalid nonce'    => array( 'handle_apply', true, false, false, 403, 'Your session expired. Reload the page and try again.' ),
			'apply missing upload'   => array( 'handle_apply', true, true, false, 400, 'Choose the same Blueprint and package row to apply.' ),
		);
	}

	#[DataProvider( 'preview_and_apply_refusal_cases' )]
	public function test_preview_and_apply_refuse_unauthorised_invalid_nonce_and_missing_upload_requests( string $handler, bool $allowed, bool $nonce_valid, bool $with_unreadable_upload, int $expected_status, string $expected_message ): void {
		$GLOBALS['ran_booster_repository_admin_allowed']     = $allowed;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = $nonce_valid;
		if ( $with_unreadable_upload ) {
			$this->set_uploaded_blueprint( '/not-readable' );
		}
		$result = 'handle_preview' === $handler ? $this->make_controller()->handle_preview() : $this->make_controller()->handle_apply();
		self::assertFalse( $result['success'] );
		self::assertSame( $expected_status, $result['status'] );
		self::assertSame( $expected_message, $result['data']['message'] );
	}

	public function test_preview_success_writes_html_for_htmx_requests(): void {
		$_SERVER['HTTP_HX_REQUEST'] = ' TRUE ';
		$output                     = '';
		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $this->blueprint_package() ) ),
			function () use ( &$output ): void {
				ob_start();
				try {
					self::assert_throws( RuntimeException::class, fn (): mixed => $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_preview(), 'HTMX response must exit via wp_die.', 'ran_booster_test_wp_die' );
				} finally {
					$output = (string) ob_get_clean();
				}
			}
		);
		self::assertStringContainsString( 'data-portability-row="0"', $output );
		self::assertStringNotContainsString( '"success"', $output );
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function apply_notice_markup_cases(): array {
		return array(
			'installed_success' => array( 'installed', 'Plugin <script>x</script>', 'Installed.', 'is-success' ),
			'skipped_warning'   => array( 'skipped', 'Row 1', 'Selection <b>changed</b>.', 'is-warning' ),
			'failed_error'      => array( 'failed', 'Row 2', 'Refused <img src=x>.', 'is-error' ),
		);
	}

	#[DataProvider( 'apply_notice_markup_cases' )]
	public function test_apply_result_notice_markup_maps_intents_and_escapes_html( string $status, string $label, string $message, string $expected_class ): void {
		$html = PortabilityController::apply_result_notice_markup( $status, $label, $message, 'transferred_available', false );
		self::assert_contains_all( $html, array( $expected_class, 'data-portability-apply-status="' . $status . '"' ) );
		self::assert_omits_all( $html, array( '<script>', '<img', '<b>' ) );
	}

	public function test_selected_row_input_is_bounded_and_strictly_typed(): void {
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $this->blueprint_package() ) ),
			static function () use ( $controller ): void {
				$row_post = array(
					'row'           => '0',
					'review_action' => 'install',
				);
				foreach ( array( null, array( '0', '127' ) ) as $valid ) {
					$_POST = $row_post + ( null !== $valid ? array( 'selected_rows' => $valid ) : array() );
					self::assertSame( 'skipped', $controller->handle_apply()['data']['status'] ?? null );
				}
				$_SERVER['REQUEST_METHOD'] = 'POST';
				$_POST                     = array(
					'action'        => PortabilityController::APPLY_ACTION,
					'selected_rows' => array( '0', '127' ),
				);
				$native_results            = $controller->handle_native_request()['portability_native_apply_results'] ?? array();
				self::assertSame( array( 'Example (example/example.php)', 'Row 128' ), array_column( is_array( $native_results ) ? $native_results : array(), 'label' ) );

				foreach ( array( array(), array( '128' ), array( '-1' ), array( '01' ), array( 0 ), array( '0' => array() ), '0' ) as $invalid ) {
					$_POST = $row_post + array( 'selected_rows' => $invalid );
					self::assertSame( 'failed', $controller->handle_apply()['data']['status'] ?? null );
				}
			}
		);
	}

	public function test_target_credential_ids_accept_only_explicit_canonical_choices(): void {
		$controller = $this->preview_controller( $this->saved_profile_secrets() );
		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $this->blueprint_package() ) ),
			static function () use ( $controller ): void {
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

				// Malformed target_credentials fail with HTTP 400 on both handle_apply() and handle_preview().
				$_POST = array(
					'row'                => '0',
					'review_action'      => 'install',
					'target_credentials' => array( 0 => '<invalid>' ),
				);
				$apply = $controller->handle_apply();
				self::assertSame( 400, $apply['status'] ?? null );
				self::assertSame( 'The repository credential decisions are invalid. Review the Blueprint again.', $apply['data']['message'] ?? null );

				self::assert_no_php_warnings(
					static function () use ( $controller ): void {
						foreach ( array( 'not-an-array', array( '00' => 'profile' ), array( '01' => 'profile' ), array( ' 0 ' => 'profile' ), array( '+0' => 'profile' ), array( '-0' => 'profile' ), array( -1 => 'profile' ), array_fill_keys( array( '9223372036854775808' ), 'profile' ), array_fill_keys( array( '9999999999999999999' ), 'profile' ), array( 128 => 'profile' ), array( 0 => array( 'profile' ) ), array( 0 => '<profile>' ), array( 0 => SecretsFile::CONSTANT_PROFILE ), array( 0 => str_repeat( 'x', 65 ) ) ) as $invalid ) {
							$_POST['target_credentials'] = $invalid;
							$rejected                    = $controller->handle_preview();
							self::assertSame( 400, $rejected['status'] ?? null );
							self::assertSame( 'The repository credential decisions are invalid. Review the Blueprint again.', $rejected['data']['message'] ?? null );
						}
					}
				);
			}
		);
	}

	public function test_credential_decision_parser_accepts_closed_shape_and_rejects_malformed_input(): void {
		$password   = 'correct-horse-battery-staple';
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = $this->saved_profile_secrets( $catalog );
		$registry   = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets ) ) ), $catalog );
		$controller = $this->make_controller( registry: $registry, secrets: $secrets );
		$blueprint  = $this->credential_blueprint();

		$html = $this->preview_blueprint_html( $controller, $blueprint, array( 'credential_decisions' => array( '0' => self::decision( 'target', 'saved-profile' ) ) ), $password );
		self::assert_contains_all( $html, array( 'value="target" data-portability-credential-action', 'value="saved-profile" selected' ) );

		$invalid_inputs = array(
			'import',
			array( 1 => self::decision( 'import' ) ),
			array( '00' => self::decision( 'import' ) ),
			array( '01' => self::decision( 'import' ) ),
			array( ' 0 ' => self::decision( 'import' ) ),
			array( '+0' => self::decision( 'import' ) ),
			array( '-0' => self::decision( 'import' ) ),
			array( -1 => self::decision( 'import' ) ),
			array_fill_keys( array( '9223372036854775808' ), self::decision( 'import' ) ),
			array_fill_keys( array( '9999999999999999999' ), self::decision( 'import' ) ),
			array( 0 => self::decision( 'automatic' ) ),
			array( 0 => self::decision( 'import' ) + array( 'fallback' => 'target' ) ),
			array( 0 => self::decision( 'target' ) ),
			array( 0 => self::decision( 'import', 'saved-profile' ) ),
			array( 0 => self::decision( 'target', SecretsFile::CONSTANT_PROFILE ) ),
		);
		$this->with_uploaded_blueprint(
			$blueprint,
			static function () use ( $controller, $invalid_inputs, $password ): void {
				self::assert_no_php_warnings(
					static function () use ( $controller, $invalid_inputs, $password ): void {
						foreach ( $invalid_inputs as $input ) {
							$_POST  = array(
								'password'             => $password,
								'credential_decisions' => $input,
							);
							$result = $controller->handle_preview();
							self::assertSame( 400, $result['status'] ?? null );
							self::assertSame( 'The repository credential decisions are invalid. Review the Blueprint again.', $result['data']['message'] ?? null );
						}
					}
				);
			},
			$password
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
								$_POST  = array( $field => $value );
								$result = $controller->handle_apply();
								self::assertSame( 400, $result['status'] ?? null );
								self::assertSame( 'Choose the same Blueprint and package row to apply.', $result['data']['message'] ?? null );
							}
						}
						$_POST = array( 'lookup' => (string) PackageBlueprint::MAX_CREDENTIALS );
						self::assertSame( 400, $controller->handle_apply()['status'] ?? null );

						$_POST = array( 'row' => (string) ( PackageBlueprint::MAX_PACKAGES - 1 ) );
						self::assertTrue( $controller->handle_apply()['success'] ?? false, 'MAX_PACKAGES - 1 must pass request index bounds.' );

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
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'one/one.php'     => $this->package_stub( 'one/one.php', 'one/one.php', 'gh', 'owner/classic-profile', 'repo-classic-profile', 'classic-profile', true ),
				'two/two.php'     => $this->package_stub( 'two/two.php', 'two/two.php', 'gh', 'owner/fine_grained-profile', 'repo-fine_grained-profile', 'fine_grained-profile', true ),
				'three/three.php' => $this->package_stub( 'three/three.php', 'three/three.php', 'bb', 'owner/bitbucket-profile', 'repo-bitbucket-profile', 'bitbucket-profile', true ),
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $this->package_stub( 'example-theme', 'Example Theme', 'gh', 'owner/theme', 'theme-repo-id', '' ) ) );
		$secrets    = new PortabilityReadinessSpySecretsFile(
			true,
			material_override: static fn ( string $provider, ?string $id ): ?array => is_string( $id )
				? array(
					'id'            => $id,
					'provider'      => $provider,
					'label'         => 'Label ' . $id,
					'kind'          => 'classic',
					'configuration' => array(),
					'secret'        => 'secret-for-' . $id,
					'source'        => 'file',
				)
				: null
		);
		$controller = $this->export_controller( $secrets, $plugins, $themes );
		$password   = 'correct-horse-battery-staple';
		$captured   = null;
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$captured, &$password ): false {
			$captured = ( new BlueprintArchive() )->read_from( $path, $password );
			return false;
		};

		$_POST = array(
			'packages'              => array(
				'plugin' => array( 'one/one.php', 'two/two.php', 'three/three.php' ),
				'theme'  => array( 'example-theme' ),
			),
			'credentials'           => array(
				'gh' => array( 'classic-profile', 'fine_grained-profile' ),
				'bb' => array( 'bitbucket-profile' ),
			),
			'password'              => $password,
			'password_confirmation' => $password,
			'response_format'       => 'json',
		);
		$controller->handle_export();
		self::assertInstanceOf( PackageBlueprint::class, $captured );
		self::assertSame( array( 'Label bitbucket-profile', 'Label classic-profile', 'Label fine_grained-profile' ), array_map( static fn ( BlueprintCredential $c ): string => $c->label, $captured->credentials ) );
		self::assertSame( array( 'one/one.php', 'three/three.php', 'two/two.php', 'example-theme' ), array_map( static fn ( BlueprintPackage $p ): string => $p->identifier, $captured->packages ) );

		$password = null;
		$captured = null;
		$_POST    = array(
			'packages'        => array( 'plugin' => array( 'one/one.php' ) ),
			'response_format' => 'json',
		);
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
		$_POST           = array(
			'packages'        => array( 'plugin' => array( 'example/example.php' ) ),
			'response_format' => 'json',
		);
		$_POST[ $field ] = $value;
		$result          = $this->export_controller()->handle_export();
		self::assertSame( 400, $result['status'] ?? null );
		self::assertSame( 'The selected packages or repository credentials changed or are invalid. Reload this page and try again.', $result['data']['message'] ?? null );
	}

	/* =========================================================================
	 * C5 (slice) & Conservative Native No-JS Keep
	 * ========================================================================= */

	public function test_native_no_js_preview_returns_html_review_locals_for_valid_upload_and_error_for_missing_upload(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['action']           = PortabilityController::PREVIEW_ACTION;
		self::assertSame( array( 'portability_native_preview_error' => 'Choose a valid Blueprint ZIP.' ), $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_native_request() );

		$reviewed = $this->with_uploaded_blueprint(
			new PackageBlueprint( array( $this->blueprint_package() ) ),
			fn (): array => $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_native_request()
		);
		self::assertSame( 'Blueprint reviewed.', $reviewed['portability_native_preview_message'] ?? null );
		self::assert_contains_all( (string) ( $reviewed['portability_native_review_html'] ?? '' ), array( 'data-portability-row="0"', 'name="selected_rows[]" data-portability-select value="0" checked' ) );
		self::assertSame( 'install', $reviewed['portability_native_review_rows'][0]['action'] ?? null );
		self::assertIsString( $reviewed['portability_native_review_rows'][0]['review_nonce'] ?? null );

		$_FILES          = array();
		$_POST['action'] = PortabilityController::APPLY_ACTION;
		self::assertSame( array( 'portability_native_apply_error' => 'Choose the same Blueprint ZIP to apply the selected changes.' ), $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_native_request() );
	}

	public function test_native_no_js_update_review_apply_and_atomic_preflight_refusal(): void {
		$fixture    = $this->mixed_native_fixture( strict_no_writes: true );
		$controller = $fixture['controller'];
		$secrets    = $fixture['secrets'];
		$lookups    = $fixture['lookups'];
		$password   = $fixture['password'];

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_uploaded_blueprint( $fixture['file'] );
		$import = array( 0 => self::decision( 'import', '' ) );
		$lookup = static fn ( string $action = 'target', string $target_id = 'saved-profile', ?string $nonce = null ): array => array(
			0 => self::lookup_decision( $action, $target_id, '', $nonce ),
		);
		$post   = static function ( array $payload ) use ( $controller ): array {
			$_POST = $payload;
			return $controller->handle_native_request();
		};

		// 1. Initial preview + Update review (empty target_id, empty selected_rows_submitted=1, and row 1 + lookup target).
		$preview_base = array(
			'action'   => PortabilityController::PREVIEW_ACTION,
			'password' => $password,
		);
		$initial      = $post( $preview_base + array( 'nonce' => 'preview-nonce' ) );
		self::assertSame( array( 0 => '' ), $initial['portability_native_review_lookups'] ?? null );

		$update_base   = $preview_base + array(
			'preview_nonce'           => 'preview-nonce',
			'selected_rows_submitted' => '1',
			'credential_decisions'    => $import,
			'lookup_decisions'        => $lookup(),
		);
		$all_unchecked = $post( $update_base );
		self::assertStringContainsString( '<span data-portability-selected-count>0 selected</span>', (string) ( $all_unchecked['portability_native_review_html'] ?? '' ) );

		$updated      = $post( $update_base + array( 'selected_rows' => array( '1' ) ) );
		$updated_rows = is_array( $updated['portability_native_review_rows'] ?? null ) ? $updated['portability_native_review_rows'] : array();
		$row_0_nonce  = (string) ( $updated_rows[0]['review_nonce'] ?? '' );
		$row_1_nonce  = (string) ( $updated_rows[1]['review_nonce'] ?? '' );
		$lookup_nonce = self::extract_attr( (string) ( $updated['portability_native_review_html'] ?? '' ), '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/' );
		self::assertNotSame( $initial['portability_native_review_rows'][0]['review_nonce'] ?? '', $row_0_nonce );
		self::assertTrue( (bool) ( $updated_rows[1]['credential_recovery'] ?? false ) );

		// 2. Atomic pre-flight refusal: any unreviewed/tampered row or lookup nonce aborts before ANY writes.
		$base_apply = array(
			'action'               => PortabilityController::APPLY_ACTION,
			'nonce'                => 'apply-nonce',
			'password'             => $password,
			'selected_rows'        => array( '1' ),
			'row_actions'          => array(
				0 => 'adopt',
				1 => 'managed',
			),
			'row_review_nonces'    => array(
				0 => $row_0_nonce,
				1 => $row_1_nonce,
			),
			'credential_decisions' => $import,
			'lookup_decisions'     => $lookup( nonce: $lookup_nonce ),
		);
		$cases      = array(
			'changed lookup choice' => array( 'Public repository lookup “Mixed PAT”', array( 'lookup_decisions' => $lookup( 'import', '', $lookup_nonce ) ) ),
			'missing lookup nonce'  => array( 'Public repository lookup “Mixed PAT”', array( 'lookup_decisions' => $lookup() ) ),
			'invalid lookup nonce'  => array(
				'Public repository lookup “Mixed PAT”',
				array(
					'selected_rows'    => array( '0', '1' ),
					'lookup_decisions' => $lookup( nonce: 'invalid-lookup-nonce' ),
				),
			),
			'invalid row nonce'     => array(
				'Managed Plugin (zeta/zeta.php)',
				array(
					'row_review_nonces' => array(
						0 => $row_0_nonce,
						1 => 'invalid-row-nonce',
					),
				),
			),
			'missing row nonce'     => array(
				'Public Plugin (alpha/alpha.php)',
				array(
					'selected_rows'     => array( '0', '1' ),
					'row_review_nonces' => array( 1 => $row_1_nonce ),
				),
			),
		);
		foreach ( $cases as $case => list( $expected_label, $overrides ) ) {
			$results = $post( array_replace( $base_apply, $overrides ) )['portability_native_apply_results'] ?? array();
			self::assertIsArray( $results );
			self::assertCount( 1, $results, $case );
			self::assertSame( array( $expected_label, 'skipped' ), array( $results[0]['label'] ?? null, $results[0]['status'] ?? null ), $case );
			self::assertStringContainsString( 'No changes were applied. Update the review before applying.', (string) ( $results[0]['message'] ?? '' ), $case );
			self::assertSame( 0, $secrets->import_calls, $case );
			self::assertNull( $lookups->get( 'gh' ), $case );
		}

		// 3. Switched ZIP refuses both rows and lookup with zero writes; exact reviewed apply succeeds.
		$replacement = $this->blueprint_credential( 'gh', 'Replacement PAT', 'ghp_' . str_repeat( 'z', 36 ), array( $fixture['managed_package'] ), 'classic', array( 'owner' => '' ), true );
		$this->with_uploaded_blueprint(
			new PackageBlueprint( array( $fixture['public_package'], $fixture['managed_package'] ), array( $replacement ) ),
			static function () use ( $base_apply, $lookups, $post, $secrets ): void {
				$switched = $post( $base_apply )['portability_native_apply_results'] ?? array();
				self::assertSame( array( 'skipped', 'skipped' ), array_column( is_array( $switched ) ? $switched : array(), 'status' ) );
				self::assertSame( 0, $secrets->import_calls );
				self::assertNull( $lookups->get( 'gh' ) );
			},
			$password
		);

		$this->set_uploaded_blueprint( $fixture['file'] );
		$applied = $post( $base_apply )['portability_native_apply_results'] ?? array();
		self::assertIsArray( $applied );
		self::assertSame( array( 'credential_available', 'lookup_set' ), array_column( $applied, 'status' ) );
		self::assertSame( array( 'Managed Plugin (zeta/zeta.php)', 'Public repository lookup “Mixed PAT”' ), array_column( $applied, 'label' ) );
		self::assertSame( 'saved-profile', $lookups->get( 'gh' ) );
		self::assertSame( 1, $secrets->import_calls );
	}

	/* =========================================================================
	 * C6: staged_export_bytes() & archive_bytes() custody probes
	 * ========================================================================= */

	public function test_export_reads_the_complete_bounded_archive_before_sending_download_headers(): void {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-controller-archive-' );
		self::assertIsString( $path );
		$this->temp_files[] = $path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary archive fixture outside WordPress media handling.
		self::assertNotFalse( file_put_contents( $path, 'complete-archive-bytes' ) );

		self::assertSame( 'complete-archive-bytes', $this->invoke_private( $this->make_controller(), 'archive_bytes', $path ) );
		$GLOBALS['ran_booster_repository_admin_file_read'] = static fn (): string => 'short';
		self::assert_throws( InvalidArgumentException::class, fn (): mixed => $this->invoke_private( $this->make_controller(), 'archive_bytes', $path ) );
		$GLOBALS['ran_booster_repository_admin_file_read'] = false;
		self::assert_throws( InvalidArgumentException::class, fn (): mixed => $this->invoke_private( $this->make_controller(), 'archive_bytes', $path ) );
	}

	public function test_failed_archive_read_returns_acontroller_error_and_removes_the_temporary_zip(): void {
		$_POST['packages']                                 = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']                          = 'json';
		$staged_path                                       = '';
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$staged_path ): false {
			$staged_path = $path;
			return false;
		};

		$this->start_log_capture();
		$result = $this->export_controller()->handle_export();
		self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"archive_read","http_status":"500","exception_class":"InvalidArgumentException","exception_code":"0"}' ), $this->captured_log_lines() );
		self::assertSame( array( false, 500, 'Booster could not read the Blueprint ZIP. Try again.' ), array( $result['success'], $result['status'], $result['data']['message'] ) );
		self::assertSame( array(), $this->export_activity?->inserted );
		self::assertNotSame( '', $staged_path );
		self::assertFileDoesNotExist( $staged_path );
		self::assertDirectoryDoesNotExist( dirname( $staged_path ) );
	}

	public function test_package_only_export_uses_a_fresh_private_directory_and_cleans_up_before_delivery_without_sodium(): void {
		$directories = array();
		$blueprint   = new PackageBlueprint( array( $this->blueprint_package() ) );
		$controller  = $this->export_controller();
		$step        = 'temp_dir';
		$GLOBALS['ran_booster_repository_admin_file_read']    = function ( string $path ) use ( &$directories, $blueprint ): string|false {
			$directory     = dirname( $path );
			$directories[] = $directory;
			self::assertSame( realpath( sys_get_temp_dir() ), dirname( $directory ) );
			self::assertSame( 0700, fileperms( $directory ) & 0777 );
			self::assertSame( $blueprint->canonical_json(), ( new BlueprintArchive() )->read_from( $path, null )->canonical_json() );
			return $this->read_temp_file( $path );
		};
		$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		for ( $export = 0; $export < 2; ++$export ) {
			$bytes = $this->invoke_private_args( $controller, 'staged_export_bytes', array( $blueprint, null, &$step ) );
			self::assertIsString( $bytes );
			self::assertStringStartsWith( 'PK', $bytes );
			self::assertDirectoryDoesNotExist( $directories[ $export ] );
		}
		self::assertNotSame( $directories[0], $directories[1] );
	}

	public function test_export_refuses_an_unavailable_temporary_root_without_staging_elsewhere(): void {
		$_POST['packages']                                 = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']                          = 'json';
		$GLOBALS['ran_booster_repository_admin_file_read'] = false;
		$roots      = array( sys_get_temp_dir() . '/ran-booster-missing-' . bin2hex( random_bytes( 4 ) ) . '/' );
		$restricted = array(
			$this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-restricted-' . bin2hex( random_bytes( 4 ) ), 0500 ),
			$this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-restricted-' . bin2hex( random_bytes( 4 ) ), 0600 ),
		);
		if ( ! is_writable( $restricted[0] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Native fixture probe.
			$roots[] = $restricted[0] . '/';
		}
		if ( ! is_readable( $restricted[1] . '/.' ) ) {
			$roots[] = $restricted[1] . '/';
		}
		$link = sys_get_temp_dir() . '/blueprint-broken-root-link-' . bin2hex( random_bytes( 4 ) );
		self::assertTrue( symlink( sys_get_temp_dir() . '/blueprint-missing-target-' . bin2hex( random_bytes( 4 ) ), $link ) );
		$this->temp_files[] = $link;
		$roots[]            = $link . '/';
		$shared             = $this->make_temp_dir( sys_get_temp_dir() . '/blueprint-unsafe-root-' . bin2hex( random_bytes( 4 ) ) );
		$this->chmod_path( $shared, 0777 );
		$roots[] = $shared;
		$this->start_log_capture();
		self::assert_no_php_warnings(
			function () use ( $roots ): void {
				foreach ( $roots as $root ) {
					$GLOBALS['ran_booster_repository_admin_temp_dir'] = $root;
					$result = $this->export_controller()->handle_export();
					self::assertSame( array( 500, 'Booster could not create the Blueprint ZIP. Try again.' ), array( $result['status'], $result['data']['message'] ) );
				}
			}
		);
		self::assertSame( array_fill( 0, count( $roots ), '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"temp_dir","http_status":"500"}' ), $this->captured_log_lines() );
	}

	public function test_export_stages_under_canonical_target_for_symlinked_temp_root(): void {
		$target = $this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-canonical-root-' . bin2hex( random_bytes( 4 ) ) );
		$alias  = sys_get_temp_dir() . '/ran-booster-alias-root-' . bin2hex( random_bytes( 4 ) );
		self::assertTrue( symlink( $target, $alias ) );
		$this->temp_files[] = $alias;
		$canonical          = realpath( $target );
		self::assertIsString( $canonical );
		$staged_dir = '';
		$step       = 'temp_dir';
		$GLOBALS['ran_booster_repository_admin_temp_dir']  = $alias . '/';
		$GLOBALS['ran_booster_repository_admin_file_read'] = function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir = dirname( $path );
			return $this->read_temp_file( $path );
		};

		$bytes = $this->invoke_private_args( $this->export_controller(), 'staged_export_bytes', array( new PackageBlueprint( array( $this->blueprint_package() ) ), null, &$step ) );
		self::assertIsString( $bytes );
		self::assertStringStartsWith( 'PK', $bytes );
		self::assertSame( $canonical, dirname( $staged_dir ) );
		self::assertDirectoryDoesNotExist( $staged_dir );
	}

	public function test_export_succeeds_under_site_scoped_open_basedir(): void {
		$outer = $this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-open-basedir-' . bin2hex( random_bytes( 4 ) ) );
		$root  = $this->make_temp_dir( $outer . '/site-tmp' );
		$space = $this->make_temp_dir( $outer . '/site-tmp ' );
		$bad   = $this->make_temp_dir( $root . '/unsafe-777' );
		$this->chmod_path( $bad, 0777 );
		$canonical_root  = (string) realpath( $root );
		$canonical_space = (string) realpath( $space );
		$repo_root       = (string) realpath( dirname( __DIR__, 2 ) );
		$actual          = $this->run_staged_export_probe(
			'function get_temp_dir(): string { return $GLOBALS[\'probe_temp_dir\']; }',
			<<<'PHP'
	$warnings = array();
	set_error_handler( static function ( int $level, string $message ) use ( &$warnings ): bool { $warnings[] = $level . ':' . $message; return true; }, E_WARNING | E_NOTICE );
	$stage = static function ( string $dir ) use ( $method, $controller, $blueprint ): bool {
		$GLOBALS['probe_temp_dir'] = $dir . '/';
		$step = 'temp_dir';
		$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
		return is_string( $bytes ) && str_starts_with( $bytes, 'PK' ) && array() === glob( $dir . '/ran-booster-blueprint-*' );
	};
	$ok = $stage( $argv[2] );
	$space_ok = $stage( $argv[4] );
	$GLOBALS['probe_temp_dir'] = $argv[3] . '/';
	$bad_step = 'temp_dir'; $bad_refused = false;
	try { $method->invokeArgs( $controller, array( $blueprint, null, &$bad_step ) ); } catch ( \InvalidArgumentException ) { $bad_refused = 'temp_dir' === $bad_step; }
	echo json_encode( array( $ok, $space_ok, $bad_refused, $warnings ) );
PHP,
			array( $canonical_root, $bad, $canonical_space ),
			array( 'open_basedir=' . $canonical_root . PATH_SEPARATOR . $canonical_space . PATH_SEPARATOR . $repo_root )
		);
		self::assertSame( array( true, true, true, array() ), $actual );
	}

	public function test_export_evaluates_configured_posix_root_instead_of_discarding_slash(): void {
		$actual = $this->run_staged_export_probe(
			<<<'PHP'
	function get_temp_dir(): string { return '/'; }
	/** @return array<int|string, int>|false */
	function lstat( string $path ): array|false { $GLOBALS['probe_lstats'][] = $path; return \lstat( $path ); }
	function mkdir( string $directory, int $permissions = 0777, bool $recursive = false ): bool { unset( $permissions, $recursive ); $GLOBALS['probe_mkdirs'][] = $directory; return false; }
PHP,
			<<<'PHP'
	$GLOBALS['probe_lstats'] = array(); $GLOBALS['probe_mkdirs'] = array(); $step = 'temp_dir'; $failed = false;
	try { $method->invokeArgs( $controller, array( $blueprint, null, &$step ) ); } catch ( \InvalidArgumentException ) { $failed = 'temp_dir' === $step; }
	echo json_encode( array( $failed, $GLOBALS['probe_lstats'], 1 === count( $GLOBALS['probe_mkdirs'] ) && 1 === preg_match( '/^\/ran-booster-blueprint-[0-9a-f]{32}$/D', $GLOBALS['probe_mkdirs'][0] ) ) );
PHP
		);
		self::assertSame( array( true, array( '/' ), true ), $actual );
	}

	public function test_export_preserves_literal_posix_backslash_in_root_and_open_basedir(): void {
		if ( 'Windows' === PHP_OS_FAMILY || '\\' === DIRECTORY_SEPARATOR ) {
			self::markTestSkipped( 'Backslash is a path separator on Windows.' );
		}
		$outer               = $this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-backslash-' . bin2hex( random_bytes( 4 ) ) );
		$canonical_sibling   = (string) realpath( $this->make_temp_dir( $outer . '/ending' ) );
		$canonical_backslash = (string) realpath( $this->make_temp_dir( $outer . '/ending\\' ) );
		$repo_root           = (string) realpath( dirname( __DIR__, 2 ) );
		$staged_dir          = '';
		$step                = 'temp_dir';
		$GLOBALS['ran_booster_repository_admin_temp_dir']  = $canonical_backslash . '/';
		$GLOBALS['ran_booster_repository_admin_file_read'] = function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir = dirname( $path );
			return $this->read_temp_file( $path );
		};
		$bytes = $this->invoke_private_args( $this->export_controller(), 'staged_export_bytes', array( new PackageBlueprint( array( $this->blueprint_package() ) ), null, &$step ) );
		self::assertIsString( $bytes );
		self::assertStringStartsWith( 'PK', $bytes );
		self::assertSame( $canonical_backslash, dirname( $staged_dir ) );
		self::assertDirectoryDoesNotExist( $staged_dir );

		$observe_ns    = 'function file_get_contents( string $f ): string|false { $GLOBALS[\'o\'] = array( is_file( $f ), $f, dirname( $f ), dirname( dirname( $f ) ) ); return \file_get_contents( $f ); }';
		$observe_body  = <<<'PHP'
	$step = 'temp_dir'; $bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) ); $o = $GLOBALS['o'] ?? array( false, '', '', '' );
	echo json_encode( array( is_string( $bytes ) && str_starts_with( $bytes, 'PK' ), $o[0], $o[3], '' !== $o[1] && ! file_exists( $o[1] ) && ! is_dir( $o[2] ), array() === array_values( array_diff( (array) scandir( $argv[2] ), array( '.', '..' ) ) ) && array() === array_values( array_diff( (array) scandir( $argv[3] ), array( '.', '..' ) ) ) ) );
PHP;
		$precedence_ns = <<<'PHP'
	function get_temp_dir(): string {
		if ( function_exists( 'sys_get_temp_dir' ) ) { $t = sys_get_temp_dir(); if ( is_dir( $t ) && is_writable( $t ) ) { return rtrim( $t, '/\\' ) . '/'; } }
		$t = ini_get( 'upload_tmp_dir' );
		return ( is_string( $t ) && is_dir( $t ) && is_writable( $t ) ) ? rtrim( $t, '/\\' ) . '/' : '/tmp/';
	}
PHP . "\n" . $observe_ns;

		// 1. WP_TEMP_DIR with literal trailing backslash under open_basedir.
		self::assertSame(
			array( true, true, $canonical_backslash, true, true ),
			$this->run_staged_export_probe(
				"function get_temp_dir(): string { return rtrim( (string) constant( 'WP_TEMP_DIR' ), '/\\\\' ) . '/'; }\n" . $observe_ns,
				"define( 'WP_TEMP_DIR', \$argv[2] );\n" . $observe_body,
				array( $canonical_backslash, $canonical_sibling ),
				array( 'open_basedir=' . $canonical_backslash . PATH_SEPARATOR . $canonical_sibling . PATH_SEPARATOR . $repo_root )
			)
		);
		// 2. sys_temp_dir wins over upload_tmp_dir; disabled sys_get_temp_dir falls through to upload_tmp_dir (ending\).
		foreach ( array(
			array( array( 'sys_temp_dir=' . $canonical_sibling, 'upload_tmp_dir=' . $canonical_backslash ), $canonical_sibling ),
			array( array( 'disable_functions=sys_get_temp_dir', 'upload_tmp_dir=' . $canonical_backslash ), $canonical_backslash ),
		) as list( $ini, $expected_parent ) ) {
			self::assertSame( array( true, true, $expected_parent, true, true ), $this->run_staged_export_probe( $precedence_ns, $observe_body, array( $canonical_backslash, $canonical_sibling ), $ini ) );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function export_staging_cleanup_failure_cases(): iterable {
		yield 'cleanup fails after archive read' => array( true );
		yield 'read and cleanup both fail' => array( false );
	}

	#[DataProvider( 'export_staging_cleanup_failure_cases' )]
	public function test_export_reports_archive_cleanup_and_refuses_delivery_when_staging_cleanup_fails( bool $read_succeeds ): void {
		$_POST['packages']                                 = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']                          = 'json';
		$staged_dir                                        = '';
		$GLOBALS['ran_booster_repository_admin_file_read'] = function ( string $path ) use ( &$staged_dir, $read_succeeds ): string|false {
			$staged_dir        = dirname( $path );
			$this->temp_dirs[] = $staged_dir;
			$this->make_temp_dir( $staged_dir . '/blocker' );
			return $read_succeeds ? $this->read_temp_file( $path ) : false;
		};
		$this->start_log_capture();
		$result = self::assert_no_php_warnings( fn (): mixed => $this->export_controller()->handle_export() );
		self::assertSame( array( 500, 'Booster could not create the Blueprint ZIP. Try again.' ), array( $result['status'], $result['data']['message'] ) );
		self::assertDirectoryExists( $staged_dir );
		self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"archive_cleanup","http_status":"500","exception_class":"InvalidArgumentException","exception_code":"0"}' ), $this->captured_log_lines() );
	}

	public function test_export_refuses_delivery_when_staging_directory_loses_private_mode_or_vanishes(): void {
		$probe    = $this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-identity-probe-' . bin2hex( random_bytes( 4 ) ) );
		$expected = lstat( $probe );
		self::assertIsArray( $expected );
		self::assert_no_php_warnings(
			function () use ( $probe, $expected ): void {
				self::assertSame( 'private', $this->invoke_private( PortabilityController::class, 'directory_identity_state', $probe, $expected ) );
				$this->chmod_path( $probe, 0750 );
				self::assertSame( 'widened', $this->invoke_private( PortabilityController::class, 'directory_identity_state', $probe, $expected ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Models a vanished staging directory.
				self::assertTrue( rmdir( $probe ) );
				self::assertSame( 'mismatch', $this->invoke_private( PortabilityController::class, 'directory_identity_state', $probe, $expected ) );
			}
		);

		$_POST['packages']                                 = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']                          = 'json';
		$staged_dir                                        = '';
		$GLOBALS['ran_booster_repository_admin_file_read'] = function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir        = dirname( $path );
			$this->temp_dirs[] = $staged_dir;
			$this->chmod_path( $staged_dir, 0750 );
			return $this->read_temp_file( $path );
		};
		self::assertSame( 500, $this->export_controller()->handle_export()['status'] );
		self::assertNotSame( '', $staged_dir );
		self::assertDirectoryDoesNotExist( $staged_dir );
	}

	public function test_export_enforces_root_ownership_when_posix_geteuid_is_disabled(): void {
		$canonical_root = (string) realpath( $this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-no-posix-' . bin2hex( random_bytes( 4 ) ) ) );
		$actual         = $this->run_staged_export_probe(
			<<<'PHP'
	function get_temp_dir(): string { return $GLOBALS['probe_temp_dir']; }
	/** @return array<int|string, int>|false */
	function lstat( string $path ): array|false { $s = \lstat( $path ); if ( is_array( $s ) && ( $GLOBALS['foreign'] ?? '' ) === $path ) { ++$s['uid']; } return $s; }
PHP,
			<<<'PHP'
	$GLOBALS['probe_temp_dir'] = $argv[2] . '/'; $step = 'temp_dir';
	$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
	$owned_ok = is_string( $bytes ) && str_starts_with( $bytes, 'PK' ) && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	$GLOBALS['foreign'] = $argv[2]; $fstep = 'temp_dir'; $refused = false;
	try { $method->invokeArgs( $controller, array( $blueprint, null, &$fstep ) ); } catch ( \InvalidArgumentException ) { $refused = 'temp_dir' === $fstep && array() === glob( $argv[2] . '/ran-booster-blueprint-*' ); }
	echo json_encode( array( ! function_exists( 'posix_geteuid' ), $owned_ok, $refused ) );
PHP,
			array( $canonical_root ),
			array( 'disable_functions=posix_geteuid' )
		);
		self::assertSame( array( true, true, true ), $actual );
	}

	public function test_export_preserves_package_only_exports_on_windows_without_relaxing_credential_custody(): void {
		$canonical_root = (string) realpath( $this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-win-model-' . bin2hex( random_bytes( 4 ) ) ) );
		$actual         = $this->run_staged_export_probe(
			<<<'PHP'
	function get_temp_dir(): string { return $GLOBALS['probe_temp_dir']; }
	/** @return array<int|string, int>|false */
	function lstat( string $path ): array|false {
		if ( ( $GLOBALS['unstatable'] ?? '' ) === $path ) { return false; }
		$s = \lstat( $path );
		if ( is_array( $s ) && 0040000 === ( $s['mode'] & 0170000 ) ) {
			$s['mode'] = 0040777; $s['uid'] = 0;
			if ( ! empty( $GLOBALS['zero'] ) && str_contains( basename( $path ), 'ran-booster-blueprint-' ) ) { $s['dev'] = 0; $s['ino'] = 0; }
		}
		return $s;
	}
PHP,
			<<<'PHP'
	$with_creds = new \RAN\Portability\PackageBlueprint( array( $package ), array( new \RAN\Portability\BlueprintCredential( 'gh', 'Token', 'token', array(), 'secret-value-for-test', array( array( 'type' => 'plugin', 'identifier' => 'example/example.php' ) ) ) ) );
	$GLOBALS['probe_temp_dir'] = $argv[2] . '/';
	$refused = static function ( \RAN\Portability\PackageBlueprint $bp, ?string $pw, bool $win ) use ( $method, $controller, $argv ): bool {
		$step = 'temp_dir';
		try { $method->invokeArgs( $controller, array( $bp, $pw, &$step, $win ) ); return false; } catch ( \InvalidArgumentException ) { return 'temp_dir' === $step && array() === glob( $argv[2] . '/ran-booster-blueprint-*' ); }
	};
	$GLOBALS['unstatable'] = dirname( $argv[2] ); $step = 'temp_dir';
	$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step, true ) );
	$win_pkg_ok = is_string( $bytes ) && str_starts_with( $bytes, 'PK' ) && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	unset( $GLOBALS['unstatable'] );
	$GLOBALS['zero'] = true; $win_zero_refused = $refused( $blueprint, null, true );
	$win_zero_state = 'mismatch' === ( new \ReflectionClass( \RAN\Admin\PortabilityController::class ) )->getMethod( 'directory_identity_state' )->invoke( null, $argv[2], array( 'dev' => 0, 'ino' => 0, 'uid' => 0, 'mode' => 0040777 ), false );
	unset( $GLOBALS['zero'] );
	echo json_encode( array( $win_pkg_ok, $win_zero_refused, $win_zero_state, $refused( $with_creds, 'correct-horse-battery-staple', true ), $refused( $blueprint, null, false ) ) );
PHP,
			array( $canonical_root )
		);
		self::assertSame( array( true, true, true, true, true ), $actual );
	}

	/* =========================================================================
	 * C7 (slice): record_export(), export_names(), ActivityStore::discard_output() isolation
	 * ========================================================================= */

	public function test_record_export_stores_site_row_with_counts_redacted_labels_and_prefix_budgets(): void {
		$pkg = static fn ( string $t, string $id, string $name, string $p = 'gh' ): BlueprintPackage => new BlueprintPackage( $t, $id, $name, $p, 'repository-id', 'owner/repository', 'main', null );

		// 1. Package-only export records counts and \x1F-delimited names.
		$db1   = new ActivityConnection();
		$lines = $this->record_export( new PackageBlueprint( array( $pkg( 'plugin', 'one/one.php', 'Alpha' ), $pkg( 'plugin', 'two/two.php', 'Beta' ), $pkg( 'theme', 'three', 'Gamma' ) ) ), $db1 );
		self::assertSame( array( '[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":2,"theme_count":1,"credential_count":0}' ), $lines );
		$facts1 = $this->assert_one_site_row( $db1 );
		self::assertSame( array( 0, "Alpha\x1FBeta", 'Gamma', 2, 1 ), array( $facts1['credential_count'], $facts1['exported_plugins'], $facts1['exported_themes'], $facts1['plugin_count'], $facts1['theme_count'] ) );
		$details1 = DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( $facts1 ) );
		self::assertSame( array( '2 (Alpha and Beta)', '1 (Gamma)', '0' ), array( $details1['Plugins'], $details1['Themes'], $details1['Credentials'] ) );

		// 2. Credential export records safe labels only and omits secrets, token-shaped labels, and identifiers.
		$db2    = new ActivityConnection();
		$p1     = $pkg( 'plugin', 'one/one.php', 'Alpha', 'gh' );
		$p3     = $pkg( 'plugin', 'three/three.php', 'Gamma', 'bb' );
		$lines2 = $this->record_export(
			new PackageBlueprint(
				array( $p1, $pkg( 'theme', 'two', 'Beta', 'gh' ), $p3 ),
				array(
					$this->blueprint_credential( 'gh', 'Work account', 'secret-alpha-canary', array( $p1 ), 'api-key' ),
					$this->blueprint_credential( 'bb', 'token: hidden-label-canary', 'secret-beta-canary', array( $p3 ), 'api-key' ),
				)
			),
			$db2
		);
		$facts2 = $this->assert_one_site_row( $db2 );
		self::assertSame( array( 2, 'Work account', "Alpha\x1FGamma", 'Beta' ), array( $facts2['credential_count'], $facts2['exported_credentials'], $facts2['exported_plugins'], $facts2['exported_themes'] ) );
		self::assertSame( '2 (Work account and 1 more)', DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( $facts2 ) )['Credentials'] );
		self::assert_omits_all( (string) wp_json_encode( array( $lines2, $db2->inserted, $db2->prepared ) ), array( 'secret-', 'hidden-label-canary', 'one/one.php', 'three/three.php', 'owner/repository', 'repository-id' ) );
		self::assert_omits_all( implode( "\n", $lines2 ), array( 'Alpha', 'Beta', 'Gamma', 'Work account' ) );

		// 3. Long non-ASCII names stay within the 1300B per-key / 4096B total budget.
		$db3         = new ActivityConnection();
		$packages    = array();
		$credentials = array();
		for ( $i = 0; $i < 40; ++$i ) {
			$name          = 'Ünïcödé 插件 ' . $i . ' ' . str_repeat( '名', 40 );
			$p             = $pkg( 'plugin', 'plugin-' . $i . '/plugin.php', $name );
			$packages[]    = $p;
			$packages[]    = $pkg( 'theme', 'theme-' . $i, $name );
			$credentials[] = $this->blueprint_credential( 'gh', mb_substr( $name, 0, 40 ), 'secret-' . $i, array( $p ), 'api-key' );
		}
		$this->record_export( new PackageBlueprint( $packages, $credentials ), $db3 );
		$facts3  = $this->assert_one_site_row( $db3 );
		$encoded = (string) wp_json_encode( $facts3 );
		self::assertLessThanOrEqual( 4096, strlen( $encoded ) );
		foreach ( array( 'exported_plugins', 'exported_themes', 'exported_credentials' ) as $key ) {
			self::assertIsString( $facts3[ $key ] );
			self::assertLessThanOrEqual( 1300, strlen( (string) wp_json_encode( $facts3[ $key ] ) ) );
			self::assertLessThan( 40, count( explode( "\x1F", $facts3[ $key ] ) ) );
		}
		foreach ( DeploymentOutcomeMessage::activity_facts( $encoded ) as $value ) {
			self::assertMatchesRegularExpression( '/\A40 \(Ünïcödé .* and \d+ more\)\z/u', $value );
		}
	}

	public function test_export_names_preserve_prefix_order_and_skip_token_shapes(): void {
		$pkg      = static fn ( string $t, string $id, string $name ): BlueprintPackage => new BlueprintPackage( $t, $id, $name, 'gh', 'repository-id', 'owner/repository', 'main', null );
		$db1      = new ActivityConnection();
		$long     = static fn ( string $w ): string => trim( str_repeat( $w . ' ', 31 ) );
		$packages = array( $pkg( 'plugin', 'one/one.php', 'Alpha' ) );
		foreach ( array( 'bravo', 'charl', 'delta', 'echoo', 'foxtr', 'golfy', 'hotel' ) as $word ) {
			$packages[] = $pkg( 'plugin', $word . '/' . $word . '.php', $long( $word ) );
		}
		$packages[]  = $pkg( 'plugin', 'eight/eight.php', 'Zed' );
		$packages[]  = $pkg( 'theme', 'zero', '0' );
		$credentials = array();
		foreach ( array( 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'Docs https://example.com', 'team@example.com', 'Work account' ) as $i => $label ) {
			$credentials[] = $this->blueprint_credential( 'gh', $label, 'secret-' . $i, array( $packages[ $i ] ), 'api-key' );
		}
		$this->record_export( new PackageBlueprint( $packages, $credentials ), $db1 );
		$facts1 = $this->assert_one_site_row( $db1 );
		self::assertSame( array( 'Alpha', $long( 'bravo' ), $long( 'charl' ), $long( 'delta' ), $long( 'echoo' ), $long( 'foxtr' ), $long( 'golfy' ) ), explode( "\x1F", $facts1['exported_plugins'] ) );
		self::assertSame( '0', $facts1['exported_themes'] );
		self::assertSame( "Docs https://example.com\x1Fteam@example.com\x1FWork account", $facts1['exported_credentials'] );

		$db2      = new ActivityConnection();
		$ordinary = array( 'Health Check & Troubleshooting', 'Basic Theme', 'WooCommerce MailChimp', 'A/B Testing', 'Import/Export', 'Staging & Production', 'Plugin | Pro', '[Staging] GitHub', 'Café Menu' );
		$tokens   = array( 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'github_pat_11ABCDEFG0123456789abcdef', 'sk_live_abcdefghijklmnop1234', str_repeat( '0123456789', 4 ) );
		$pkgs2    = array();
		foreach ( array_merge( $ordinary, $tokens ) as $i => $name ) {
			$pkgs2[] = $pkg( 'plugin', 'plugin-' . $i . '/plugin.php', $name );
		}
		$this->record_export( new PackageBlueprint( $pkgs2 ), $db2 );
		$facts2 = $this->assert_one_site_row( $db2 );
		self::assertSame( $ordinary, explode( "\x1F", $facts2['exported_plugins'] ) );
		self::assertSame( 13, $facts2['plugin_count'] );
	}

	public function test_export_activity_write_failure_and_listener_output_never_corrupt_zip_stream(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		$failing_db = new class() extends \wpdb {
			/** @param mixed ...$arguments */
			public function prepare( $query, ...$arguments ): string {
				unset( $arguments );
				return (string) $query;
			}
			/** @return list<object> */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return array();
			}
			public function query( $query ): int {
				unset( $query );
				return 1;
			}
			/**
			 * @param array<string, mixed>      $data
			 * @param array<string>|string|null $format
			 */
			public function insert( $table, $data, $format = null ): never {
				unset( $table, $data, $format );
				echo '<div id="error">DB error</div>';
				throw new RuntimeException( 'Database unavailable.', 2006 );
			}
		};
		$this->start_log_capture();
		$level = ob_get_level();
		ob_start();
		echo 'ZIP-BYTES';
		try {
			$this->invoke_private( $this->make_controller( activity: new ActivityStore( $failing_db, 'test_activity' ) ), 'record_export', new PackageBlueprint( array( $this->blueprint_package() ) ) );
			$lines = $this->captured_log_lines();
		} finally {
			$open    = ob_get_level();
			$printed = (string) ob_get_clean();
			$this->stop_log_capture();
		}
		self::assertSame( array( $level + 1, 'ZIP-BYTES' ), array( $open, $printed ) );
		self::assertSame(
			array(
				'[ran-booster] Blueprint export Activity not recorded. {"operation":"portability_export","step":"activity","exception_class":"RuntimeException","exception_code":"2006"}',
				'[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":1,"theme_count":0,"credential_count":0}',
			),
			$lines
		);

		$make_recording = function (): PortabilityController {
			$db               = new ActivityConnection();
			$db->read_results = array(
				array(
					(object) array(
						'correlation'      => str_repeat( 'e', 32 ),
						'operation'        => 'blueprint.export',
						'provider'         => '',
						'subject_type'     => 'site',
						'subject_identity' => 'site',
						'status'           => 'succeeded',
						'stage'            => '',
						'reason'           => 'blueprint.exported',
						'actor'            => '0',
						'started_at'       => '2026-12-03 10:00:00',
						'completed_at'     => ActivityConnection::WRITTEN,
						'facts'            => ActivityConnection::WRITTEN,
						'provenance'       => 'core',
					),
				),
			);
			return $this->make_controller( activity: new ActivityStore( $db, 'test_activity' ) );
		};

		$heard = new ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record['operation'] . ' ' . $record['reason'] );
			echo 'trailing';
			ob_flush();
			throw new DomainException( 'Listener failure.' );
		};
		$zip = 'ZIP-BYTES' . "PK\x05\x06" . str_repeat( "\0", 18 );
		$this->start_log_capture();
		$level = ob_get_level();
		ob_start();
		echo $zip; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Stands in for emitted ZIP bytes.
		try {
			self::assert_throws( DomainException::class, fn (): mixed => $this->invoke_private( $make_recording(), 'record_export', new PackageBlueprint( array( $this->blueprint_package() ) ) ) );
		} finally {
			$open    = ob_get_level();
			$printed = (string) ob_get_clean();
			$lines2  = $this->captured_log_lines();
			$this->stop_log_capture();
		}
		self::assertSame( array( $level + 1, $zip, array( 'blueprint.export blueprint.exported' ) ), array( $open, $printed, $heard->getArrayCopy() ) );
		self::assertSame( array( '[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":1,"theme_count":0,"credential_count":0}' ), $lines2 );

		$heard_held = new ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard_held ): void {
			$heard_held->append( $record['operation'] . ' ' . $record['reason'] );
		};
		ob_start();
		try {
			ActivityStore::announce_after(
				function () use ( $make_recording, $heard_held ): void {
					$this->invoke_private( $make_recording(), 'record_export', new PackageBlueprint( array( $this->blueprint_package() ) ) );
					self::assertSame( array( 'blueprint.export blueprint.exported' ), $heard_held->getArrayCopy() );
				}
			);
		} finally {
			ob_end_clean();
		}
		self::assertCount( 1, $heard_held );
	}

	/** @return iterable<string, array{string, array{int, string|null}}> */
	public static function export_request_ends(): iterable {
		yield 'a listener leaves an unremovable buffer' => array( 'unremovable', array( 2, null ) );
		yield 'a listener leaves a buffer with its own handler' => array( 'own handler', array( 1, 'Handler failure.' ) );
		yield 'an earlier held listener throws, then a save announces' => array( 'held, then saved', array( 0, null ) );
		yield 'an earlier held listener throws, then shutdown announces' => array( 'held', array( 0, null ) );
	}

	/** @param array{int, string|null} $shutdown */
	#[DataProvider( 'export_request_ends' )]
	public function test_nothing_follows_the_export_zip_and_the_listener_exception_escapes_intact( string $buffer, array $shutdown ): void {
		$controller_bootstrap = $this->probe_controller_php( 'new \\RAN\\Activity\\ActivityStore( $database, \'test_activity\' )' );
		$probe                = <<<'PHP'
namespace RAN\Admin {
	function get_current_user_id(): int { return 0; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
}
namespace {
	function add_action( string $hook, callable $callback, int $priority = 10 ): bool { $GLOBALS['ran_booster_shutdown'][] = array( $priority, $callback ); return true; }
	require $argv[1] . '/vendor/autoload.php';
	require $argv[1] . '/tests/Activity/ActivityWordPressFunctions.php';
	require $argv[1] . '/tests/Activity/ActivityConnection.php';
	set_error_handler( static function ( int $level, string $message ): never { throw new \ErrorException( $message, 0, $level ); } );
	$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
	$database = new \RAN\Tests\Activity\ActivityConnection();
	$database->read_results = array( array( (object) array( 'correlation' => str_repeat( 'e', 32 ), 'operation' => 'blueprint.export', 'provider' => '', 'subject_type' => 'site', 'subject_identity' => 'site', 'status' => 'succeeded', 'stage' => '', 'reason' => 'blueprint.exported', 'actor' => '0', 'started_at' => '2026-12-03 10:00:00', 'completed_at' => \RAN\Tests\Activity\ActivityConnection::WRITTEN, 'facts' => \RAN\Tests\Activity\ActivityConnection::WRITTEN, 'provenance' => 'core' ) ) );
PHP . "\n" . $controller_bootstrap . "\n" . <<<'PHP'
	$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $argv ): void {
		$GLOBALS['ran_booster_heard'][] = $record['operation'];
		if ( str_starts_with( $argv[2], 'held' ) ) { echo 'printed'; return; }
		if ( 'unremovable' === $argv[2] ) { ob_start( null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE ); }
		else { ob_start( static function (): never { throw new \RuntimeException( 'Handler failure.' ); } ); }
		echo 'trailing';
		throw new \DomainException( 'Listener failure.' );
	};
	add_action( 'shutdown', array( \RAN\Activity\ActivityStore::class, 'announce_at_shutdown' ), PHP_INT_MAX );
	if ( str_starts_with( $argv[2], 'held' ) ) {
		( new \ReflectionProperty( \RAN\Activity\ActivityStore::class, 'held' ) )->setValue( null, array( static function (): never { throw new \DomainException( 'Listener failure.' ); } ) );
	}
	echo 'ZIP-BYTES';
	$caught = null;
	try {
		\RAN\Activity\ActivityStore::announce_after( static fn () => ( new \ReflectionClass( $controller ) )->getMethod( 'record_export' )->invoke( $controller, new \RAN\Portability\PackageBlueprint( array( new \RAN\Portability\BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'R_example', 'owner/example', 'main', null ) ) ) ) );
	} catch ( \Throwable $exception ) { $caught = $exception; }
	$open = ob_get_level();
	if ( 'held, then saved' === $argv[2] ) { \RAN\Activity\ActivityStore::update_checks_saved( 'update_themes' ); }
	$failure = null;
	set_error_handler( static fn (): bool => true );
	try {
		for ( $levels = ob_get_level(), $i = 0; $i < $levels; $i++ ) { ob_end_flush(); }
		usort( $GLOBALS['ran_booster_shutdown'], static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		foreach ( $GLOBALS['ran_booster_shutdown'] as $action ) { ( $action[1] )(); }
	} catch ( \Throwable $exception ) { $failure = $exception->getMessage(); }
	fwrite( STDERR, json_encode( array( get_debug_type( $caught ), $caught?->getMessage(), null === $caught?->getPrevious(), $open, array( ob_get_level(), $failure ), $GLOBALS['ran_booster_heard'] ?? array() ) ) );
}
PHP;
		$result               = $this->run_php_probe( $probe, array( $buffer ), array( 'max_execution_time=20' ) );
		self::assertSame( 'ZIP-BYTES', $result['stdout'] );
		$open = str_starts_with( $buffer, 'held' ) ? 0 : 2;
		self::assertSame( array( 'DomainException', 'Listener failure.', true, $open, $shutdown, array( 'blueprint.export' ) ), json_decode( $result['stderr'], true, 4, JSON_THROW_ON_ERROR ) );
	}

	public function test_apply_announcement_propagates_listener_exceptions_verbatim_and_delivers_json_on_readback_failure(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$make_apply_fixture                      = function ( ActivityConnection $database, string $correlation_id ): array {
			$plugins  = $this->default_plugins_stub();
			$themes   = $this->default_themes_stub();
			$provider = $this->createStub( RepositoryProvider::class );
			$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://provider.example.test/', 'Owner' ) );
			$provider->method( 'resolve_repository' )->willReturn( new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'example', 'repository-id', false, 'main', null ) );
			$activity    = new ActivityStore( $database, 'test_activity' );
			$coordinator = $this->createMock( DeploymentCoordinator::class );
			$coordinator->expects( self::once() )->method( 'execute_manual' )->willReturnCallback(
				static fn (): array => ActivityStore::announce_after(
					static function () use ( $activity, $correlation_id ): array {
						self::assertTrue( $activity->complete( 1, 'failed', 'provider_unavailable' ) );
						return array(
							'status'         => 'failed',
							'outcome_code'   => 'provider_unavailable',
							'correlation_id' => $correlation_id,
						);
					}
				)
			);
			$catalog    = new ProviderSecretPolicyCatalog();
			$registry   = new ProviderRegistry( array( $provider ), $catalog );
			$controller = $this->make_controller(
				plugins: $plugins,
				themes: $themes,
				registry: $registry,
				secrets: new SecretsFile( null, array(), $catalog ),
				operations: $this->package_operations( $plugins, $themes, $coordinator, activity: $activity ),
				activity: $activity
			);
			$blueprint  = new PackageBlueprint( array( $this->blueprint_package() ) );
			$nonce      = $this->rendered_review_nonce( $this->preview_blueprint_html( $controller, $blueprint ), 0 );
			return array( $controller, $blueprint, $nonce );
		};
		$run_apply                               = function ( array $fixture ): mixed {
			return $this->with_uploaded_blueprint(
				$fixture[1],
				static function () use ( $fixture ): mixed {
					$_POST = array(
						'row'           => '0',
						'review_action' => 'install',
						'selected_rows' => array( '0' ),
						'review_nonce'  => $fixture[2],
					);
					return $fixture[0]->handle_apply();
				}
			);
		};
		$failed_row                              = static fn ( string $correlation_id ): object => (object) array(
			'correlation'      => $correlation_id,
			'operation'        => 'install',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'status'           => 'failed',
			'stage'            => '',
			'reason'           => 'provider_unavailable',
			'actor'            => '1',
			'started_at'       => '2026-12-03 10:00:00',
			'completed_at'     => ActivityConnection::WRITTEN,
			'facts'            => '[]',
			'provenance'       => 'core',
		);

		// 1. A throwing listener runs after the apply result is logged and propagates its preconstructed exception verbatim.
		$db1               = new ActivityConnection();
		$db1->read_results = array( array( $failed_row( str_repeat( 'b', 32 ) ) ) );
		$fixture1          = $make_apply_fixture( $db1, str_repeat( 'b', 32 ) );
		$heard             = new ArrayObject();
		$preconstructed    = new DomainException( 'Preconstructed listener failure.' );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard, $preconstructed ): void {
			$heard->append( $record['operation'] . ' ' . $record['status'] . ' ' . $record['reason'] );
			throw $preconstructed;
		};
		$this->start_log_capture();
		$caught = self::assert_throws( DomainException::class, static fn (): mixed => $run_apply( $fixture1 ) );
		$lines1 = $this->captured_log_lines();
		$this->stop_log_capture();
		self::assertSame( $preconstructed, $caught );
		self::assertSame( array( 'package.install failed provider_unavailable' ), $heard->getArrayCopy() );
		self::assertSame( array( '[ran-booster] Blueprint package apply finished. {"operation":"portability_apply","outcome_code":"failed","state":"none","package_slug":"example"}' ), $lines1 );

		// 2. A throwing Activity readback during apply announcement still delivers the JSON response and logs the readback fault.
		$db2               = new ActivityConnection();
		$db2->read_failure = new RuntimeException( 'Activity readback unavailable.' );
		$fixture2          = $make_apply_fixture( $db2, str_repeat( 'c', 32 ) );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function (): void {
			// Listener presence triggers ActivityStore::fire() readback.
		};
		$this->start_log_capture();
		$response = $run_apply( $fixture2 );
		$lines2   = $this->captured_log_lines();
		$this->stop_log_capture();
		self::assertIsArray( $response );
		self::assertSame( array( true, 'failed' ), array( $response['success'] ?? null, $response['data']['status'] ?? null ) );
		self::assertStringNotContainsString( 'Activity readback unavailable.', (string) ( $response['data']['message'] ?? '' ) );
		self::assertCount( 2, $lines2 );
		self::assertStringContainsString( 'Blueprint package apply finished.', $lines2[0] );
		self::assertStringContainsString( 'An Activity action was not fired.', $lines2[1] );
	}

	/* =========================================================================
	 * C8 (slice): CredentialAuthority + file_mods_disabled, archive refusals, apply_failure(), linked export 409/wp_die
	 * ========================================================================= */

	public function test_export_authority_password_logging_and_sodium_gates(): void {
		$_POST = array(
			'packages'              => array( 'plugin' => array( 'example/example.php' ) ),
			'response_format'       => 'json',
			'credentials'           => array( 'gh' => array( 'valid-profile' ) ),
			'password'              => 'marker-password-one',
			'password_confirmation' => 'marker-password-two',
		);
		$this->start_log_capture();
		$pwd_refusal = $this->export_controller()->handle_export();
		$pwd_lines   = $this->captured_log_lines();
		$this->stop_log_capture();
		self::assertSame( 400, $pwd_refusal['status'] );
		self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"password","http_status":"400"}' ), $pwd_lines );
		self::assertSame( array(), $this->export_activity?->inserted );

		$_POST['password']                                    = 'too-short-password';
		$_POST['password_confirmation']                       = 'too-short-password';
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$no_auth = $this->export_controller()->handle_export();
		self::assertSame( array( 403, 'You do not have permission to export repository credentials.' ), array( $no_auth['status'], $no_auth['data']['message'] ) );
		self::assertSame( array(), $this->export_activity->inserted );

		unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		self::assertSame( 400, $this->export_controller()->handle_export()['status'] );

		unset( $_POST['credentials'], $_POST['password'], $_POST['password_confirmation'] );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$GLOBALS['ran_booster_repository_admin_file_read']    = false;
		self::assertSame( 500, $this->export_controller()->handle_export()['status'] );

		unset( $GLOBALS['ran_booster_repository_admin_capabilities'], $GLOBALS['ran_booster_repository_admin_file_read'] );
		$_POST['credentials']           = array( 'gh' => array( 'valid-profile' ) );
		$_POST['password']              = 'correct-horse-battery-staple';
		$_POST['password_confirmation'] = 'correct-horse-battery-staple';
		$secrets                        = new PortabilityReadinessSpySecretsFile( false );
		$controller                     = $this->export_controller( $secrets );
		$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		$this->start_log_capture();
		try {
			$no_sodium = $controller->handle_export();
			self::assertSame( array( 503, 'Enable the PHP Sodium extension to use Blueprints that include credentials.' ), array( $no_sodium['status'], $no_sodium['data']['message'] ) );
			self::assertSame( array( '[ran-booster] Blueprint archive refused. {"operation":"portability_archive","outcome_code":"sealing_unavailable"}' ), $this->captured_log_lines() );
			self::assertSame( array( 0, array() ), array( $secrets->readiness_checks, $secrets->material_reads ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_without_blueprint_sodium'] );
			$this->stop_log_capture();
		}
		self::assertSame( 409, $controller->handle_export()['status'] );
		self::assertSame( 1, $secrets->readiness_checks );
	}

	/** @return array<string, array{string, string, string}> */
	public static function archive_refusal_cases(): array {
		return array(
			'missing sodium'             => array( 'missing_sodium', 'Enable the PHP Sodium extension to use Blueprints that include credentials.', 'Enable the PHP Sodium extension to use Blueprints that include credentials.' ),
			'legacy zip encryption'      => array( 'legacy_zip', 'This Blueprint uses an older format and must be exported again.', 'This Blueprint uses an older format and must be exported again.' ),
			'malformed sealed no sodium' => array( 'malformed_sealed', 'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.', 'Booster could not apply this package. Review the Blueprint again and check repository access.' ),
			'wrong password'             => array( 'wrong_password', 'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.', 'Booster could not apply this package. Review the Blueprint again and check repository access.' ),
		);
	}

	#[DataProvider( 'archive_refusal_cases' )]
	public function test_preview_and_apply_explain_actionable_and_malformed_archive_refusals( string $mode, string $preview_message, string $apply_message ): void {
		if ( 'legacy_zip' === $mode ) {
			if ( ! ZipArchive::isEncryptionMethodSupported( ZipArchive::EM_AES_256, true ) ) {
				self::markTestSkipped( 'This libzip cannot write an AES-256 fixture.' );
			}
			$file = tempnam( sys_get_temp_dir(), 'ran-booster-legacy-archive-' );
			self::assertIsString( $file );
			$this->temp_files[] = $file;
			$zip                = new ZipArchive();
			self::assertTrue( $zip->open( $file, ZipArchive::OVERWRITE ) && $zip->addFromString( BlueprintArchive::ENTRY, '{}' ) && $zip->setEncryptionName( BlueprintArchive::ENTRY, ZipArchive::EM_AES_256, 'archive-test-password' ) && $zip->close() );
		} elseif ( 'malformed_sealed' === $mode ) {
			$file               = sys_get_temp_dir() . '/ran-booster-malformed-sealed-' . bin2hex( random_bytes( 4 ) ) . '.zip';
			$this->temp_files[] = $file;
			$zip                = new ZipArchive();
			self::assertTrue( $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) && $zip->addFromString( BlueprintArchive::SEALED_ENTRY, '{}' ) && $zip->close() );
			$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		} elseif ( 'wrong_password' === $mode ) {
			$file              = $this->blueprint_archive( $this->credential_blueprint(), 'correct-horse-battery-staple' );
			$_POST['password'] = 'wrong-password-value';
		} else {
			$file = $this->blueprint_archive( $this->credential_blueprint(), 'correct-horse-battery-staple' );
			$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		}
		$this->set_uploaded_blueprint( $file );
		$_POST['row'] = '0';
		$secrets      = new PortabilityReadinessSpySecretsFile( false );
		$controller   = $this->export_controller( $secrets );
		$this->start_log_capture();
		$preview = $controller->handle_preview();
		$apply   = $controller->handle_apply();
		$lines   = $this->captured_log_lines();
		$this->stop_log_capture();

		self::assertSame( array( false, 400, $preview_message ), array( $preview['success'], $preview['status'], $preview['data']['message'] ) );
		self::assertSame( array( true, 'failed', $apply_message ), array( $apply['success'], $apply['data']['status'], $apply['data']['message'] ) );
		if ( 'wrong_password' === $mode ) {
			self::assertSame( array( 0, 0 ), array( $secrets->readiness_checks, $secrets->import_calls ) );
			self::assert_omits_all( (string) wp_json_encode( array( $preview, $apply, $lines ) ), array( 'sentinel-portability-token', 'wrong-password-value' ) );
		}
	}

	public function test_credential_authority_and_file_mods_gates_across_apply_preview_and_native_lookup(): void {
		$password    = 'correct-horse-battery-staple';
		$controller  = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$apply_cases = array(
			array( false, true, self::decision( 'import' ), 'credential_authority_missing' ),
			array( true, false, self::decision( 'import' ), 'file_mods_disallowed' ),
			array( false, true, self::decision( 'target', 'saved-profile' ), 'credential_authority_missing' ),
		);
		$this->start_log_capture();
		try {
			$this->with_uploaded_blueprint(
				$this->credential_blueprint(),
				static function () use ( $apply_cases, $controller, $password ): void {
					$_POST = array(
						'row'           => '0',
						'review_action' => 'install',
						'password'      => $password,
					);
					foreach ( $apply_cases as list( $authority, $file_mods, $decision ) ) {
						$GLOBALS['ran_booster_repository_admin_capabilities']    = array( 'activate_plugins' => $authority );
						$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods;
						$_POST['credential_decisions']                           = array( $decision );
						$r = $controller->handle_apply();
						self::assertSame( array( 403, 'You cannot use or import repository credentials on this site. Choose another credential decision.' ), array( $r['status'], $r['data']['message'] ) );
					}
				},
				$password
			);
			$apply_lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		foreach ( $apply_cases as $i => $case ) {
			self::assertSame( '[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"' . $case[3] . '"}', $apply_lines[ $i ] ?? null );
		}

		// Preview writes nothing: file_mods=false stays allowed, only CredentialAuthority gates import/target.
		$GLOBALS['ran_booster_repository_admin_capabilities']    = array( 'activate_plugins' => false );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$preview_statuses                                        = array();
		$this->start_log_capture();
		try {
			$this->with_uploaded_blueprint(
				$this->credential_blueprint(),
				static function () use ( $controller, $password, &$preview_statuses ): void {
					$_POST['password'] = $password;
					foreach ( array( array(), array( self::decision( 'leave' ) ), array( self::decision( 'import' ) ), array( self::decision( 'target', 'saved-profile' ) ) ) as $decisions ) {
						$_POST['credential_decisions'] = $decisions;
						$r                             = $controller->handle_preview();
						$preview_statuses[]            = $r['success'] ? 200 : $r['status'];
					}
				},
				$password
			);
			$preview_lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		self::assertSame( array( 200, 200, 403, 403 ), $preview_statuses );
		self::assertSame( array_fill( 0, 2, '[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"credential_authority_missing"}' ), $preview_lines );

		// Native preview lookup decisions require CredentialAuthority even when package decision is LEAVE.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->with_uploaded_blueprint(
			$this->dual_use_lookup_blueprint( 'Dual-use lookup credential' ),
			static function () use ( $controller, $password ): void {
				$run = static function ( string $action, string $target = '' ) use ( $controller, $password ): array {
					$_POST = array(
						'action'               => PortabilityController::PREVIEW_ACTION,
						'preview_nonce'        => 'preview-nonce',
						'password'             => $password,
						'credential_decisions' => array( 0 => self::decision( 'leave', '' ) ),
						'lookup_decisions'     => array( 0 => self::lookup_decision( $action, $target ) ),
					);
					return $controller->handle_native_request();
				};
				$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
				self::assertSame( 'Blueprint reviewed.', $run( 'leave' )['portability_native_preview_message'] ?? null );
				self::assertSame( 'You cannot use or import repository credentials on this site. Choose another credential decision.', $run( 'import' )['portability_native_preview_error'] ?? null );
				self::assertSame( 'You cannot use or import repository credentials on this site. Choose another credential decision.', $run( 'target', 'saved-profile' )['portability_native_preview_error'] ?? null );

				$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => true );
				self::assertSame( 'Blueprint reviewed.', $run( 'import' )['portability_native_preview_message'] ?? null );
				self::assertSame( 'Blueprint reviewed.', $run( 'target', 'saved-profile' )['portability_native_preview_message'] ?? null );
			},
			$password
		);
	}

	public function test_package_only_row_applies_without_touching_another_rows_credential_choice(): void {
		$password   = 'correct-horse-battery-staple';
		$credential = $this->credential_blueprint();
		$blueprint  = new PackageBlueprint( array( $credential->packages[0], $this->blueprint_package( 'theme' ) ), $credential->credentials );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$_POST   = array(
			'row'                  => '1',
			'review_action'        => 'adopt',
			'password'             => $password,
			'credential_decisions' => array( self::decision( 'target', 'saved-profile' ) ),
		);
		$secrets = new PortabilityReadinessSpySecretsFile( true );
		$result  = $this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $blueprint, $secrets ): mixed {
				$controller = $this->preview_controller( $secrets, true, 'theme', provider: $provider );
				$this->sign_row_review( $controller, $blueprint );
				return $controller->handle_apply();
			},
			$password
		);
		self::assertTrue( $result['success'] );
		self::assertSame( 'skipped', $result['data']['status'] );
		self::assertSame( array( array(), 0, 0 ), array( $secrets->material_reads, $secrets->temporary_credential_uses, $secrets->import_calls ) );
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
				'unexpected exception' => array( new RuntimeException( 'Sensitive provider failure detail.' ), 'Booster could not apply this package. Review the Blueprint again and check repository access.', null, 'Sensitive provider failure detail.' ),
				'local secret store'   => array( LocalSecretStoreUnavailable::for_portability(), 'Target credential storage is unavailable', 'local_secret_store_unavailable', 'repository access' ),
			);
		}
	}

	#[DataProvider( 'apply_failure_cases' )]
	public function test_apply_failure_maps_safe_messages_and_categories_without_exposing_raw_errors( Throwable $failure, string $expected_fragment, ?string $expected_category, ?string $forbidden_fragment ): void {
		$result = $this->apply_failure( $failure );
		self::assertSame( 'failed', $result['status'] );
		self::assertStringContainsString( $expected_fragment, $result['message'] );
		if ( null !== $expected_category ) {
			self::assertSame( $expected_category, $result['category'] ?? null );
		}
		if ( null !== $forbidden_fragment ) {
			self::assertStringNotContainsString( $forbidden_fragment, $result['message'] );
		}
	}

	public function test_portability_apply_canary_never_enters_the_json_result_or_debug_capture(): void {
		$directory          = $this->make_temp_dir( sys_get_temp_dir() . '/ran-booster-portability-log-' . bin2hex( random_bytes( 8 ) ) );
		$this->temp_files[] = $directory . '/ran-booster-debug.php';
		$this->temp_files[] = $directory . '/ran-booster-debug.php.lock';
		$capture            = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => strtotime( '2026-08-08T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$result = $this->apply_failure( new RuntimeException( 'portability-apply-secret-canary', 73 ) );
			$line   = $capture->snapshot()['entries'][0]['line'];
			self::assertStringNotContainsString( 'portability-apply-secret-canary', (string) wp_json_encode( $result ) );
			self::assertStringNotContainsString( 'portability-apply-secret-canary', $line );
			self::assert_contains_all( $line, array( '"operation":"portability_apply"', '"exception_code":"73"' ) );
		} finally {
			BoosterLogger::configure_capture( null );
		}
	}

	public function test_export_storage_unavailable_links_storage_setting_with_network_and_capability_guards(): void {
		$_POST = array(
			'packages'              => array( 'plugin' => array( 'example/example.php' ) ),
			'credentials'           => array( 'gh' => array( 'valid-profile' ) ),
			'password'              => 'correct-horse-battery-staple',
			'password_confirmation' => 'correct-horse-battery-staple',
		);
		$plain = 'Encrypted credential storage is unavailable, so Booster did not export credentials.';

		foreach ( array( false, true ) as $multisite ) {
			$GLOBALS['ran_booster_package_view_multisite']        = $multisite;
			$GLOBALS['ran_booster_repository_admin_capabilities'] = self::caps();
			$expected_url = ( $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/' ) . 'admin.php?page=ran-booster-settings#ran-booster-storage';

			$_POST['response_format'] = 'json';
			$json_result              = $this->export_controller( new PortabilityReadinessSpySecretsFile( false ) )->handle_export();
			self::assertSame( array( 409, $plain, $expected_url, 'Encrypted credential storage' ), array( $json_result['status'], $json_result['data']['message'], $json_result['data']['link']['url'] ?? null, $json_result['data']['link']['label'] ?? null ) );
			self::assertArrayNotHasKey( 'message_html', $json_result['data'] );

			unset( $_POST['response_format'] );
			$die = self::assert_throws( RuntimeException::class, fn (): mixed => $this->export_controller( new PortabilityReadinessSpySecretsFile( false ) )->handle_export() );
			self::assertStringContainsString( '<a href="' . esc_url( $expected_url ) . '">Encrypted credential storage</a>', $die->getMessage() );
			self::assertSame( $plain, trim( html_entity_decode( wp_strip_all_tags( $die->getMessage() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		}

		$controller               = $this->export_controller( new PortabilityReadinessSpySecretsFile( false ) );
		$template                 = '%1$sEncrypted credential storage%2$s is unavailable, so Booster did not export credentials.';
		$_POST['response_format'] = 'json';
		$unlinked_json            = $this->invoke_private( $controller, 'export_failure', $plain, 409, null, null, null, null, $template, null );
		self::assertIsArray( $unlinked_json );
		self::assertSame( $plain, $unlinked_json['data']['message'] );
		self::assertArrayNotHasKey( 'link', $unlinked_json['data'] );
		self::assertArrayNotHasKey( 'message_html', $unlinked_json['data'] );

		unset( $_POST['response_format'] );
		$die = self::assert_throws( RuntimeException::class, fn (): mixed => $this->invoke_private( $controller, 'export_failure', $plain, 409, null, null, null, null, $template, null ) );
		self::assertSame( $plain, $die->getMessage() );
		self::assertStringNotContainsString( '<a', $die->getMessage() );
	}

	/* =========================================================================
	 * C9 (slice): credential_choices(), ProviderTabLinks, multisite URLs, per-review caching,
	 *             credential_rows() + 17-reason DP, lookup cards/apply, storage & digest cursor
	 * ========================================================================= */

	public function test_saved_credential_choices_consume_the_real_provider_projection(): void {
		$profiles       = array(
			$this->profile_record( 'saved_one', 'Saved <one>', 'file', true, 'api-key', 'fixture', array( 'tenant' => 'configuration-canary' ) ),
			$this->profile_record( 'constant_two', 'Constant profile', 'constant', true, 'api-key', 'fixture' ),
		);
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
		$second_policy = $this->createStub( ProviderCredentialPolicy::class );
		$second_policy->method( 'get_provider' )->willReturn( ProviderCode::parse( 'second' ) );
		$second_provider = $this->make_browsable_provider( 'second', 'Second provider', $second_policy, static fn (): never => throw new RuntimeException( 'Repository access failed.', 404 ) );
		$registry        = new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ), $second_provider ) );
		$settings        = $this->provider_settings( $registry, $secrets );

		$package    = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'fixture', 'source-id', 'owner/example', 'main', null );
		$blueprint  = new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'fixture', 'Imported', 'synthetic-secret-canary', array( $package ), 'api-key' ) ) );
		$password   = 'correct-horse-battery-staple';
		$controller = $this->make_controller( registry: $registry, secrets: $secrets, provider_settings: $settings );
		$html       = $this->preview_blueprint_html( $controller, $blueprint, array( 'credential_decisions' => array( 0 => self::decision( 'target', 'saved_one' ) ) ), $password );
		self::assert_contains_all( $html, array( 'value="saved_one" selected=', 'Saved &lt;one&gt;', 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=fixture&amp;view=credentials"' ) );
		self::assert_omits_all( $html, array( 'constant_two', 'configuration-canary', 'synthetic-secret-canary', 'No saved credentials are available' ) );

		$unregistered = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry() ) );
		$fallback     = $this->make_controller( registry: $registry, secrets: $secrets, provider_settings: $settings, links: $unregistered );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview"', $this->preview_blueprint_html( $fallback, $blueprint, array(), $password ) );

		$picker_html = $this->preview_blueprint_html( $fallback, new PackageBlueprint( array( $package, new BlueprintPackage( 'plugin', 'other/other.php', 'Other', 'second', 'other-id', 'owner/other', 'main', null ) ) ), array( 'target_credentials' => array( 0 => 'saved_one' ) ) );
		$parts       = explode( 'data-portability-row="1"', $picker_html, 2 );
		self::assertCount( 2, $parts );
		self::assert_contains_all( $parts[0], array( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview"', '<option value="saved_one" selected="selected">Saved &lt;one&gt;</option>' ) );
		self::assert_omits_all( $parts[0], array( 'constant_two', 'value="other_saved"' ) );
		self::assertStringContainsString( 'value="other_saved"', $parts[1] );
		self::assertStringNotContainsString( 'value="saved_one"', $parts[1] );
	}

	public function test_preview_credential_settings_urls_use_network_admin_url_on_multisite_and_admin_url_on_single_site(): void {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array( 'saved_one' => $this->profile_record( 'saved_one', 'Saved credential', 'file', true, 'pat' ) ) );
		$secrets->method( 'credential_material' )->willReturn( self::material_record( 'saved_one', 'gh', 'pat' ) );
		$provider_store = $this->createStub( ProviderCredentialStore::class );
		$provider_store->method( 'credential_material' )->willReturn( self::material_record( 'saved_one', 'gh', 'pat' ) );
		$registry   = new ProviderRegistry( array( new TemporaryCredentialProvider( $provider_store, 404, 'repository-id', true ) ), new ProviderSecretPolicyCatalog() );
		$controller = $this->make_controller( registry: $registry, secrets: $secrets );
		$imported   = $this->blueprint_package( 'plugin', 'imported/imported.php', 'gh' );
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package( 'plugin', 'selected/selected.php', 'gh' ), $imported ), array( $this->blueprint_credential( 'gh', 'Imported', 'sentinel-portability-token', array( $imported ), 'pat' ) ) );
		$password   = 'correct-horse-battery-staple';

		foreach ( array(
			false => array( 'https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials', 'https://example.test/wp-admin/network/admin.php' ),
			true  => array( 'https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials', 'https://example.test/wp-admin/admin.php' ),
		) as $is_multisite => list( $expected, $unexpected ) ) {
			$GLOBALS['ran_booster_package_view_multisite'] = (bool) $is_multisite;
			$html = $this->preview_blueprint_html( $controller, $blueprint, array( 'target_credentials' => array( '0' => 'saved_one' ) ), $password );
			self::assertSame( 2, substr_count( $html, 'href="' . $expected . '"' ) );
			self::assertStringNotContainsString( 'href="' . $unexpected, $html );
		}
	}

	public function test_review_reuses_display_choices_across_rows_and_refreshes_on_the_next_review(): void {
		$profiles        = array( $this->profile_record( 'saved', 'Saved', 'file', true, 'api-key', 'fixture' ), $this->profile_record( 'constant', 'Constant', 'constant', true, 'api-key', 'fixture' ) );
		$reads           = array();
		$display_secrets = $this->createMock( SecretsFile::class );
		$display_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( string $provider ) use ( &$profiles, &$reads ): array {
				$reads[] = $provider;
				return array_map( static fn ( array $p ): array => array_replace( $p, array( 'id' => $provider . '-' . $p['id'] ) ), $profiles );
			}
		);
		$display_secrets->expects( self::never() )->method( 'credential_material' );
		$provider_store = $this->createStub( ProviderCredentialStore::class );
		$provider_store->method( 'credential_material' )->willReturn( array( 'kind' => 'api-key' ) );
		$registry          = new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture', $provider_store ), new ExternalFixtureProvider( 'second', $provider_store ) ) );
		$authority_reads   = 0;
		$authority_secrets = $this->createStub( SecretsFile::class );
		$authority_secrets->method( 'credential_material' )->willReturnCallback( static fn ( ProviderCode|string $p, string $id ): array => self::material_record( $id, (string) $p, 'api-key', 'synthetic-preview-material' ) );
		$authority_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( string $provider ) use ( &$profiles, &$authority_reads ): array {
				++$authority_reads;
				return array_column( array_map( static fn ( array $p ): array => array_replace( $p, array( 'id' => $provider . '-' . $p['id'] ) ), $profiles ), null, 'id' );
			}
		);
		$controller = $this->make_controller( registry: $registry, secrets: $authority_secrets, provider_settings: $this->provider_settings( $registry, $display_secrets ) );
		$packages   = array();
		$selected   = array();
		for ( $i = 0; $i < 4; ++$i ) {
			$provider       = 0 === $i % 2 ? 'fixture' : 'second';
			$packages[]     = new BlueprintPackage( 'plugin', sprintf( 'example-%03d/plugin.php', $i ), 'Example', $provider, 'fixture:owner/example', 'owner/example', 'main', null );
			$selected[ $i ] = $provider . '-saved';
		}
		$password  = 'correct-horse-battery-staple';
		$blueprint = new PackageBlueprint( $packages, array( $this->blueprint_credential( 'second', 'Imported', 'synthetic-secret', array( $packages[3] ), 'api-key' ) ) );

		$html = $this->preview_blueprint_html( $controller, $blueprint, array( 'target_credentials' => $selected ), $password );
		self::assertSame( array( 'fixture', 'second' ), $reads );
		self::assertSame( 3, $authority_reads );
		self::assertSame( 2, substr_count( $html, '<option value="fixture-saved" selected="selected">Saved</option>' ) );
		self::assertSame( 1, substr_count( $html, '<option value="second-saved" selected="selected">Saved</option>' ) );
		self::assert_omits_all( $html, array( 'fixture-constant', 'second-constant' ) );

		$profiles = array();
		$html2    = $this->preview_blueprint_html( $controller, $blueprint, array( 'target_credentials' => $selected ), $password );
		self::assertSame( array( 'fixture', 'second', 'fixture', 'second' ), $reads );
		self::assertSame( 6, $authority_reads );
		self::assertSame( 3, substr_count( $html2, 'Previously selected credential is unavailable.' ) );

		$reads = array();
		$this->preview_blueprint_html( $controller, new PackageBlueprint( $packages ) );
		self::assertSame( array(), $reads );
	}

	public function test_credential_projection_offers_recovery_for_associated_managed_packages(): void {
		$managed            = new BlueprintPackage( 'plugin', 'managed/managed.php', 'Managed <Plugin>', 'gh', 'managed-source-id-canary', 'owner/managed', 'main', null );
		$protected          = new BlueprintPackage( 'theme', 'protected-theme', 'Protected Theme', 'gh', 'protected-source-id-canary', 'owner/protected', 'main', null );
		$blueprint          = new PackageBlueprint( array( $managed, $protected ), array( $this->blueprint_credential( 'gh', 'Imported credential', 'secret-canary', array( $managed, $protected ), 'classic', array( 'configuration' => 'configuration-canary' ) ) ) );
		$items              = array( new BlueprintPlanItem( $managed, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED ), new BlueprintPlanItem( $protected, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT ) );
		$preview_controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );

		$rows = $this->invoke_private( $preview_controller, 'credential_rows', $blueprint, array(), $items );
		self::assertIsArray( $rows );
		self::assertSame( array( true, 0, 1 ), array( $rows[0]['decision_required'], $rows[0]['proposed_count'], $rows[0]['recovery_count'] ) );
		self::assertArrayNotHasKey( 'secret', $rows[0] );
		self::assertArrayNotHasKey( 'configuration', $rows[0] );
		self::assert_omits_all( (string) wp_json_encode( $rows ), array( 'secret-canary', 'configuration-canary', 'managed-source-id-canary', 'protected-source-id-canary' ) );

		$items[0] = new BlueprintPlanItem( $managed, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT );
		$rows2    = $this->invoke_private( $preview_controller, 'credential_rows', $blueprint, array(), $items );
		self::assertIsArray( $rows2 );
		self::assertSame( array( false, 0 ), array( $rows2[0]['decision_required'], $rows2[0]['recovery_count'] ) );
	}

	#[DataProvider( 'credential_card_count_cases' )]
	public function test_credential_card_counts_only_actionable_or_credential_resolvable_rows( TargetPackageAction $action, TargetPackageReason $reason, int $expected_proposed, bool $expected_decision_required ): void {
		$package   = $this->blueprint_package();
		$blueprint = new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'gh', 'Team Token', 'secret-canary', array( $package ) ) ) );
		$rows      = $this->invoke_private( $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) ), 'credential_rows', $blueprint, array(), array( new BlueprintPlanItem( $package, $action, $reason ) ) );
		self::assertIsArray( $rows );
		self::assertSame( array( $expected_proposed, $expected_decision_required ), array( $rows[0]['proposed_count'], $rows[0]['decision_required'] ) );
	}

	/** @return iterable<string, array{TargetPackageAction, TargetPackageReason, int, bool}> */
	public static function credential_card_count_cases(): iterable {
		yield 'install counts' => array( TargetPackageAction::INSTALL, TargetPackageReason::NONE, 1, true );
		yield 'adopt counts' => array( TargetPackageAction::ADOPT, TargetPackageReason::NONE, 1, true );
		yield 'credential required counts' => array( TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED, 1, true );
		yield 'local secret store unavailable counts' => array( TargetPackageAction::BLOCKED, TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, 1, true );
		yield 'repository access failed counts' => array( TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_ACCESS_FAILED, 1, true );
		yield 'preview rate limited counts' => array( TargetPackageAction::BLOCKED, TargetPackageReason::PREVIEW_RATE_LIMITED, 1, true );
		yield 'preview budget exhausted counts' => array( TargetPackageAction::BLOCKED, TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED, 1, true );
		yield 'provider temporarily unavailable counts' => array( TargetPackageAction::BLOCKED, TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE, 1, true );
		yield 'unsupported operation excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION, 0, false );
		yield 'folder mismatch excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::PACKAGE_FOLDER_MISMATCH, 0, false );
		yield 'destination conflict excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::DESTINATION_CONFLICT, 0, false );
		yield 'provider unavailable excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::PROVIDER_UNAVAILABLE, 0, false );
		yield 'branch sources paused excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED, 0, false );
		yield 'conflicting plugin excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, 0, false );
		yield 'self update blocked excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::SELF_UPDATE_BLOCKED, 0, false );
		yield 'unsupported layout excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_PACKAGE_LAYOUT, 0, false );
		yield 'repository source conflict excluded' => array( TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_SOURCE_CONFLICT, 0, false );
	}

	public function test_lookup_cards_offer_option_a_choices_for_each_target_lookup_state(): void {
		$password   = 'correct-horse-battery-staple';
		$package    = $this->blueprint_package( 'plugin', null, 'fixture' );
		$blueprint  = new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'fixture', 'Dual token', 'dual-secret-canary', array( $package ), 'api-key', public_lookup: true ), $this->blueprint_credential( 'missing', 'Orphan token', 'orphan-secret-canary', array(), 'api-key', public_lookup: true ) ) );
		$profiles   = array(
			'saved_one'                   => $this->profile_record( 'saved_one', 'Saved one', 'file', true, 'api-key', 'fixture' ),
			SecretsFile::CONSTANT_PROFILE => $this->profile_record( SecretsFile::CONSTANT_PROFILE, 'From wp-config', 'constant', true, 'api-key', 'fixture' ),
			'unconfigured'                => $this->profile_record( 'unconfigured', 'Unconfigured', 'file', false, 'api-key', 'fixture' ),
			'wrong_kind'                  => $this->profile_record( 'wrong_kind', 'Retained wrong kind', 'file', true, 'api-key', 'fixture' ),
		);
		$secrets    = new PortabilityReadinessSpySecretsFile( true, profiles_provider: static fn ( string $p ): array => 'fixture' === $p ? $profiles : array(), has_available_callback: static fn ( string $p, ?string $id ): bool => 'fixture' === $p && 'wrong_kind' !== $id );
		$catalog    = new ProviderSecretPolicyCatalog();
		$registry   = new ProviderRegistry( array( $this->make_browsable_provider( 'fixture', 'Fixture', $this->provider_policy( $secrets, 'fixture' ), null, 'api-key', 'API key', 'API key' ) ), $catalog );
		$lookups    = new InMemoryPublicRepositoryLookupProfileStore();
		$controller = $this->make_controller( registry: $registry, secrets: $secrets, providers: $registry, public_lookup_profiles: $lookups );
		$render     = function ( string $current ) use ( $controller, $blueprint, $lookups, $password ): string {
			$lookups->profiles = '' === $current ? array() : array( 'fixture' => $current );
			return $this->preview_blueprint_html( $controller, $blueprint, array(), $password );
		};

		$unset = $render( '' );
		self::assertSame( 2, substr_count( $unset, 'data-portability-lookup ' ) );
		self::assert_contains_all( $unset, array( 'name="credential_decisions[0][action]"', 'Import this credential', 'Use a saved credential', 'Leave unset', 'value="saved_one"', 'value="constant"', 'From wp-config', 'data-portability-lookup-current="" data-portability-credential-provider="fixture"' ) );
		self::assertMatchesRegularExpression( '/name="lookup_decisions\[0\]\[action\]" value="leave" data-portability-lookup-action\s+checked/', $unset );
		self::assertSame( array( 1, 1, 1, 3 ), array( substr_count( $unset, 'value="unconfigured"' ), substr_count( $unset, 'value="wrong_kind"' ), substr_count( $unset, 'Public repository lookup is unavailable for this Git provider on this site.' ), substr_count( $unset, 'hx-select-oob="#ran-booster-portability-credentials-lookup-0,#ran-booster-portability-credentials-lookup-1"' ) ) );
		self::assertStringNotContainsString( 'lookup_decisions[1]', $unset );

		$set = $render( 'saved_one' );
		self::assert_contains_all( $set, array( 'Keep current: Saved one', 'Replace with this credential', 'Replace with a saved credential', 'data-portability-lookup-current="saved_one"', 'value="constant"' ) );
		self::assertSame( 1, substr_count( $set, 'value="saved_one"' ) );
		self::assertStringContainsString( 'Keep current: Unavailable saved credential', $render( 'gone-profile' ) );

		$constant = $render( SecretsFile::CONSTANT_PROFILE );
		self::assertStringContainsString( 'Keep current: From wp-config', $constant );
		self::assertSame( 2, substr_count( $constant, 'value="saved_one"' ) );
		self::assertStringNotContainsString( 'value="constant"', $constant );
		foreach ( array( $unset, $set, $constant ) as $html ) {
			self::assertStringNotContainsString( 'secret-canary', $html );
		}
	}

	public function test_lookup_apply_runs_without_package_rows_and_refuses_unauthorised_or_changed_decisions(): void {
		$password   = 'correct-horse-battery-staple';
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package() ), array( $this->blueprint_credential( 'gh', 'Lookup token', 'ghp_' . str_repeat( 'a', 36 ), array(), 'classic', array( 'owner' => '' ), true ) ) );
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = new PortabilityReadinessSpySecretsFile( true, has_available_callback: static fn (): bool => true, catalog: $catalog );
		$lookups    = new InMemoryPublicRepositoryLookupProfileStore();
		$evidence   = new PortabilityEvidenceSpyStore( true );
		$registry   = new ProviderRegistry( array( $this->make_browsable_provider( 'gh', 'GitHub', $this->provider_policy( $secrets ) ) ), $catalog );
		$controller = $this->make_controller( registry: $registry, secrets: $secrets, providers: $registry, public_lookup_profiles: $lookups, branch_check_evidence: $evidence );

		$lookup_nonces = array();
		foreach ( array( '', 'other-profile', 'saved-profile' ) as $state ) {
			$lookups->profiles       = '' === $state ? array() : array( 'gh' => $state );
			$lookup_nonces[ $state ] = self::extract_attr( $this->preview_blueprint_html( $controller, $blueprint, array(), $password ), '/id="ran-booster-portability-credentials-lookup-0"[^>]*\sdata-portability-lookup-review-nonce="([^"]+)"/' );
		}
		$lookups->profiles = array();

		$outcomes = array();
		$message  = null;
		$this->start_log_capture();
		$this->with_uploaded_blueprint(
			$blueprint,
			static function () use ( $controller, $lookup_nonces, $lookups, $password, &$outcomes, &$message ): void {
				$_POST['password'] = $password;
				$_POST['lookup']   = '0';
				foreach ( array(
					array( false, true, 'target', 'saved-profile', '' ),
					array( true, false, 'import', null, '' ),
					array( true, true, 'import', 'saved-profile', '' ),
					array( true, false, 'target', 'saved-profile', 'other-profile' ),
					array( true, false, 'target', 'saved-profile', '' ),
					array( true, false, 'target', 'other-profile', 'saved-profile' ),
				) as list( $authority, $file_mods, $action, $target, $expected ) ) {
					$lookups->fail_writes                                    = 'other-profile' === $target && 'saved-profile' === $expected;
					$GLOBALS['ran_booster_repository_admin_capabilities']    = array( 'activate_plugins' => $authority );
					$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods;
					$_POST['lookup_action']                                  = $action;
					$_POST['lookup_expected']                                = $expected;
					$_POST['lookup_review_nonce']                            = $lookup_nonces[ $expected ];
					unset( $_POST['lookup_target_id'] );
					if ( null !== $target ) {
						$_POST['lookup_target_id'] = $target;
					}
					$result     = $controller->handle_apply();
					$outcomes[] = $result['success'] ? $result['data']['status'] : $result['status'];
					$message    = $result['data']['message'] ?? null;
				}
			},
			$password
		);
		self::assertSame( array( 403, 403, 400, 'changed', 'lookup_set', 'failed' ), $outcomes );
		self::assertSame( 'Public repository lookup was not changed. Review the Blueprint again.', $message );
		self::assertSame( array( array( 'gh' => 'saved-profile' ), 1 ), array( $lookups->profiles, $evidence->bumps ) );
		self::assertSame(
			array(
				'[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"credential_authority_missing"}',
				'[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"file_mods_disallowed"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"changed","provider":"gh"}',
				'[ran-booster] Blueprint lookup check invalidation failed. {"operation":"portability_apply","step":"public_lookup","provider":"gh","exception_class":"RuntimeException","exception_code":"0"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"lookup_set","provider":"gh"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"failed","provider":"gh"}',
			),
			$this->captured_log_lines()
		);
	}

	public function test_credential_rows_marks_lookup_import_unavailable_and_omits_dead_native_lookups(): void {
		$password   = 'correct-horse-battery-staple';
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

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['action']           = PortabilityController::PREVIEW_ACTION;
		$_POST['password']         = $password;
		self::assertSame( array(), $this->with_uploaded_blueprint( $blueprint, static fn (): array => $controller->handle_native_request(), $password )['portability_native_review_lookups'] ?? null );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$provisioner = $this->createStub( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( '/tmp/ran-booster-fresh/secrets.json' ) );
		$fresh = $this->make_controller( registry: $registry, secrets: new SecretsFile( null, array(), $catalog ), providers: $registry, public_lookup_profiles: $lookups, secrets_storage: $provisioner );
		self::assertSame( array( 0 => '' ), $this->with_uploaded_blueprint( $blueprint, static fn (): array => $fresh->handle_native_request(), $password )['portability_native_review_lookups'] ?? null );
	}

	public function test_native_review_credentials_digest_repeats_window_on_change_and_advances_when_unchanged(): void {
		$now      = 0.0;
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( RepositoryLookupRequest $request ) use ( &$now ): RepositoryDescriptor {
				$now += 9.0;
				$slug = substr( $request->locator, 6 );
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, $slug, 'repo-' . $slug, false, 'main', null );
			}
		);
		$registry   = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$clock      = static function () use ( &$now ): float {
			return $now;
		};
		$controller = $this->make_controller( registry: $registry, secrets: new PortabilityReadinessSpySecretsFile( true ), verifier_clock: $clock );
		$blueprint  = new PackageBlueprint(
			array(
				new BlueprintPackage( 'plugin', 'alpha/alpha.php', 'Alpha', 'gh', 'repo-alpha', 'owner/alpha', 'main', null ),
				new BlueprintPackage( 'plugin', 'bravo/bravo.php', 'Bravo', 'gh', 'repo-bravo', 'owner/bravo', 'main', null ),
				new BlueprintPackage( 'plugin', 'charlie/charlie.php', 'Charlie', 'gh', 'repo-charlie', 'owner/charlie', 'main', null ),
			)
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->with_uploaded_blueprint(
			$blueprint,
			static function () use ( $controller ): void {
				$_POST      = array(
					'action'       => PortabilityController::PREVIEW_ACTION,
					'review_start' => '1',
				);
				$review_two = $controller->handle_native_request();
				$digest_two = self::extract_attr( (string) ( $review_two['portability_native_review_html'] ?? '' ), '/name="review_credentials_digest" value="([^"]+)"/' );
				self::assertSame( 'install', $review_two['portability_native_review_rows'][1]['action'] ?? null );

				// Changed digest repeats row 1 instead of skipping to row 2; matching digest advances to row 2.
				$_POST  = array(
					'action'                    => PortabilityController::PREVIEW_ACTION,
					'review_start'              => '2',
					'review_current_start'      => '1',
					'review_credentials_digest' => str_repeat( '0', 64 ),
				);
				$repeat = $controller->handle_native_request();
				self::assertSame( array( 'install', 'blocked' ), array( $repeat['portability_native_review_rows'][1]['action'] ?? null, $repeat['portability_native_review_rows'][2]['action'] ?? null ) );

				$_POST['review_credentials_digest'] = $digest_two;
				self::assertSame( 'install', $controller->handle_native_request()['portability_native_review_rows'][2]['action'] ?? null );
			}
		);
	}

	/* =========================================================================
	 * C10: handle_apply() plugin/theme × install/adopt capability gating + adopt row projection
	 * ========================================================================= */

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'package_type_provider' )]
	public function test_package_type_capability_is_required_before_mutation( string $type, string $identifier, bool $installed, string $action, array $capabilities, bool $allowed ): void {
		$blueprint              = new PackageBlueprint( array( $this->blueprint_package( $type, $identifier ) ) );
		$_POST['row']           = '0';
		$_POST['review_action'] = $action;
		if ( 'adopt' === $action ) {
			$_POST['adopt'] = '1';
		}
		$GLOBALS['ran_booster_repository_admin_capabilities'] = $capabilities;
		$provider = null;
		$result   = $this->with_uploaded_blueprint(
			$blueprint,
			function () use ( $blueprint, $installed, $type, &$provider ): mixed {
				$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), $installed, $type, $provider );
				$this->sign_row_review( $controller, $blueprint );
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
		self::assertSame( 'failed', $result['data']['status'] );
		self::assertStringContainsString( 'permission to apply this package type', $result['data']['message'] );
		self::assertSame( array(), $provider->credential_ids );
	}

	/** @return iterable<string, array{string, string, bool, string, array<string, bool>, bool}> */
	public static function package_type_provider(): iterable {
		yield 'plugin install without install cap' => array( 'plugin', 'example/example.php', false, 'install', self::caps( install_plugins: false ), false );
		yield 'plugin install with install cap only' => array( 'plugin', 'example/example.php', false, 'install', self::caps( update_plugins: false ), true );
		yield 'plugin adopt without update cap' => array( 'plugin', 'example/example.php', true, 'adopt', self::caps( update_plugins: false ), false );
		yield 'plugin adopt without install cap' => array( 'plugin', 'example/example.php', true, 'adopt', self::caps( install_plugins: false ), false );
		yield 'plugin adopt with both caps' => array( 'plugin', 'example/example.php', true, 'adopt', self::caps(), true );
		yield 'theme install without install cap' => array( 'theme', 'example-theme', false, 'install', self::caps( install_themes: false ), false );
		yield 'theme install with install cap only' => array( 'theme', 'example-theme', false, 'install', self::caps( update_themes: false ), true );
		yield 'theme adopt without update cap' => array( 'theme', 'example-theme', true, 'adopt', self::caps( update_themes: false ), false );
		yield 'theme adopt without install cap' => array( 'theme', 'example-theme', true, 'adopt', self::caps( install_themes: false ), false );
		yield 'theme adopt with both caps' => array( 'theme', 'example-theme', true, 'adopt', self::caps(), true );
	}

	public function test_row_and_credential_rows_gate_adopt_availability_on_install_and_update_capabilities(): void {
		$controller   = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$adopt_plugin = $this->blueprint_package( 'plugin', 'adopt/plugin.php' );
		$adopt_theme  = $this->blueprint_package( 'theme', 'adopt-theme' );
		$blueprint    = new PackageBlueprint( array( $adopt_plugin ), array( $this->blueprint_credential( 'gh', 'Adopt Token', 'secret-canary', array( $adopt_plugin ) ) ) );
		$plugin_item  = new BlueprintPlanItem( $adopt_plugin, TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/repository' );
		$theme_item   = new BlueprintPlanItem( $adopt_theme, TargetPackageAction::ADOPT, TargetPackageReason::NONE, verified_repository: 'owner/repository' );

		$GLOBALS['ran_booster_repository_admin_capabilities'] = self::caps( update_plugins: false );
		$p_row = $this->invoke_private( $controller, 'row', $plugin_item );
		$t_row = $this->invoke_private( $controller, 'row', $theme_item );
		$creds = $this->invoke_private( $controller, 'credential_rows', $blueprint, array(), array( $plugin_item ) );
		self::assertIsArray( $p_row );
		self::assertIsArray( $t_row );
		self::assertIsArray( $creds );
		self::assertSame( 'Connecting an existing plugin requires permission to install and update plugins on this site.', $p_row['adopt_unavailable_reason'] ?? null );
		self::assertStringContainsString( 'remain unchanged', (string) $p_row['reason'] );
		self::assertArrayNotHasKey( 'adopt_unavailable_reason', $t_row );
		self::assertSame( array( 0, false ), array( $creds[0]['proposed_count'], $creds[0]['decision_required'] ) );

		$GLOBALS['ran_booster_repository_admin_capabilities'] = self::caps( update_themes: false );
		$t_blocked = $this->invoke_private( $controller, 'row', $theme_item );
		$creds_ok  = $this->invoke_private( $controller, 'credential_rows', $blueprint, array(), array( $plugin_item ) );
		self::assertIsArray( $t_blocked );
		self::assertIsArray( $creds_ok );
		self::assertSame( 'Connecting an existing theme requires permission to install and update themes on this site.', $t_blocked['adopt_unavailable_reason'] ?? null );
		self::assertSame( array( 1, true ), array( $creds_ok[0]['proposed_count'], $creds_ok[0]['decision_required'] ) );
	}

	/* =========================================================================
	 * Shared Test Harness
	 * ========================================================================= */

	/** @return array<string, bool> */
	private static function caps(
		bool $manage_options = true,
		bool $install_plugins = true,
		bool $update_plugins = true,
		bool $install_themes = true,
		bool $update_themes = true,
		bool $activate_plugins = true,
		bool $manage_network_plugins = true
	): array {
		return array(
			'manage_options'         => $manage_options,
			'install_plugins'        => $install_plugins,
			'update_plugins'         => $update_plugins,
			'install_themes'         => $install_themes,
			'update_themes'          => $update_themes,
			'activate_plugins'       => $activate_plugins,
			'manage_network_plugins' => $manage_network_plugins,
		);
	}

	/** @return array<string, string> */
	private static function decision( string $action, ?string $target_id = null ): array {
		return array( 'action' => $action ) + ( null !== $target_id ? array( 'target_id' => $target_id ) : array() );
	}

	/** @return array<string, string> */
	private static function lookup_decision( string $action, string $target_id = '', string $expected = '', ?string $review_nonce = null ): array {
		return array(
			'action'    => $action,
			'target_id' => $target_id,
			'expected'  => $expected,
		) + ( null !== $review_nonce ? array( 'review_nonce' => $review_nonce ) : array() );
	}

	/** @return array<string, mixed> */
	private static function material_record( string $id, string $provider = 'gh', string $kind = 'classic', #[\SensitiveParameter] string $secret = 'sentinel-portability-token' ): array {
		return array(
			'id'            => $id,
			'provider'      => $provider,
			'kind'          => $kind,
			'configuration' => array(),
			'secret'        => $secret,
		);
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
		self::assertTrue( $result['success'], $label );
		self::assertSame( array( 'skipped', 'The reviewed selection changed or expired. Review the Blueprint again.', 'none' ), array( $result['data']['status'], $result['data']['message'], $result['data']['credential_state'] ), $label );
		self::assertSame( array( array(), 0, 0, 0, array() ), array( $provider->credential_ids ?? array(), $secrets->readiness_checks, $secrets->import_calls, $secrets->temporary_credential_uses, $secrets->material_reads ), $label );
	}

	/**
	 * @return array{file: string, controller: PortabilityController, secrets: PortabilityReadinessSpySecretsFile, lookups: InMemoryPublicRepositoryLookupProfileStore, public_package: BlueprintPackage, managed_package: BlueprintPackage, password: string}
	 */
	private function mixed_native_fixture( bool $strict_no_writes = false ): array {
		$password        = 'correct-horse-battery-staple';
		$public_package  = new BlueprintPackage( 'plugin', 'alpha/alpha.php', 'Public Plugin', 'gh', 'repo-public', 'owner/public', 'main', null );
		$managed_package = new BlueprintPackage( 'plugin', 'zeta/zeta.php', 'Managed Plugin', 'gh', 'repo-managed', 'owner/managed', 'main', null );
		$credential      = $this->blueprint_credential( 'gh', 'Mixed PAT', 'ghp_' . str_repeat( 'b', 36 ), array( $managed_package ), 'classic', array( 'owner' => '' ), true );
		$file            = $this->blueprint_archive( new PackageBlueprint( array( $public_package, $managed_package ), array( $credential ) ), $password );
		$secrets         = $this->saved_profile_secrets( secret: 'ghp_' . str_repeat( 'c', 36 ), imported_profile_id: 'imported-profile-id' );
		$lookups         = new InMemoryPublicRepositoryLookupProfileStore();
		$managed         = Plugin::from_wp_array(
			'zeta/zeta.php',
			array(
				'Name'    => 'Managed Plugin',
				'Version' => '1.0.0',
			)
		);
		$managed->set_repository( new ManagedRepository( 'gh', 'owner/managed', 'repo-managed', 'main', true ) );
		$managed->set_deployment_policy( DeploymentPolicy::DISABLED );
		$managed->set_source( PackageSource::BRANCH, 1 );

		$plugins = $strict_no_writes ? $this->createMock( PluginRepository::class ) : $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => in_array( $id, array( 'alpha/alpha.php', 'zeta/zeta.php' ), true ) );
		$plugins->method( 'has_management_record' )->willReturnCallback( static fn ( string $id ): bool => 'zeta/zeta.php' === $id );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( static fn ( string $id ): ?Plugin => 'zeta/zeta.php' === $id ? $managed : null );
		$themes      = $strict_no_writes ? $this->createMock( ThemeRepository::class ) : $this->createStub( ThemeRepository::class );
		$coordinator = $strict_no_writes ? $this->createMock( DeploymentCoordinator::class ) : null;
		if ( $strict_no_writes ) {
			$plugins->expects( self::never() )->method( 'adopt' );
			$plugins->expects( self::never() )->method( 'adopt_release' );
			$plugins->expects( self::never() )->method( 'edit_plugin' );
			$themes->expects( self::never() )->method( 'adopt' );
			$coordinator->expects( self::never() )->method( 'execute_manual' );
		}
		$provider = $this->make_browsable_provider(
			'gh',
			'GitHub',
			$this->provider_policy( $secrets ),
			static fn ( RepositoryLookupRequest $r ): RepositoryDescriptor => new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $r->locator, 'example', 'owner/public' === $r->locator ? 'repo-public' : 'repo-managed', 'owner/managed' === $r->locator, 'main', $r->credential_id ),
			'classic',
			'Classic personal access token'
		);
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );

		return array(
			'file'            => $file,
			'controller'      => $this->make_controller( plugins: $plugins, themes: $themes, registry: $registry, secrets: $secrets, operations: $this->package_operations( $plugins, $themes, $coordinator ), providers: $registry, public_lookup_profiles: $lookups ),
			'secrets'         => $secrets,
			'lookups'         => $lookups,
			'public_package'  => $public_package,
			'managed_package' => $managed_package,
			'password'        => $password,
		);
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
		$this->start_log_capture();
		try {
			$this->invoke_private( $this->make_controller( activity: new ActivityStore( $database, 'test_activity' ) ), 'record_export', $blueprint );
			return $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	private static function extract_attr( string $html, string $pattern ): string {
		self::assertSame( 1, preg_match( $pattern, $html, $match ), $pattern );
		$value = html_entity_decode( $match[1] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		self::assertNotSame( '', $value, $pattern );
		return $value;
	}

	private function make_temp_dir( string $path, int $mode = 0700 ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates isolated fixture directory outside WordPress media handling.
		self::assertTrue( mkdir( $path, $mode ) );
		$this->temp_dirs[] = $path;
		return $path;
	}

	private function chmod_path( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Models restricted or widened permissions on temporary fixture paths.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private function read_temp_file( string $path ): string|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only temporary ZIP fixtures created by this test suite.
		return file_get_contents( $path );
	}

	/** @return Closure(string, string, string, string, string, string, array<string, mixed>): array<string, mixed> */
	private static function release_inspect_callback( string $slug, string $main_file, string $tag = 'v1.2.3', string $version = '1.2.3', ?string $theme_slug = null, ?string $theme_main_file = null ): Closure {
		return static function ( string $p, string $type, string $l, string $id, string $tg, string $ch, array $context ) use ( $slug, $main_file, $tag, $version, $theme_slug, $theme_main_file ): array {
			unset( $p, $l, $id, $tg, $ch );
			$root = 'plugin' === $type ? $slug : ( $theme_slug ?? $slug );
			$file = 'plugin' === $type ? $main_file : ( $theme_main_file ?? $main_file );
			return array(
				'ok'             => true,
				'code'           => 'release_inspected',
				'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, new RepositoryReleaseInspection( '366', $tag, $version, str_repeat( 'c', 40 ), $root, $file, 'v2:' . str_repeat( 'a', 64 ) ) ),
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
	 * @param object|class-string $target
	 * @param list<mixed>         $args
	 */
	private function invoke_private_args( object|string $target, string $method, array $args ): mixed {
		return ( new ReflectionClass( is_string( $target ) ? $target : $target::class ) )->getMethod( $method )->invokeArgs( is_object( $target ) ? $target : null, $args );
	}

	/** @return PluginRepository&Stub */
	private function default_plugins_stub( bool $installed = false ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( $installed );
		$plugins->method( 'has_management_record' )->willReturn( false );
		return $plugins;
	}

	/** @return ThemeRepository&Stub */
	private function default_themes_stub( bool $installed = false ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturn( $installed );
		$themes->method( 'has_management_record' )->willReturn( false );
		return $themes;
	}

	private function package_operations( ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?DeploymentCoordinator $coordinator = null, ?ActivityStore $activity = null ): PackageOperationService {
		$plugins ??= $this->default_plugins_stub();
		$themes  ??= $this->default_themes_stub();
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
		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock,
			new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			$activity
		);
	}

	private function provider_settings( ?ProviderRegistry $registry = null, ?SecretsFile $secrets = null, ?PublicRepositoryLookupProfileStore $lookups = null ): ProviderSettingsPresenter {
		$catalog    = new ProviderSecretPolicyCatalog();
		$registry ??= new ProviderRegistry( array(), $catalog );
		$secrets  ??= new SecretsFile( null, array(), $catalog );
		return new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), $lookups ?? new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore() );
	}

	private function make_controller(
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?ProviderRegistry $registry = null,
		?SecretsFile $secrets = null,
		?PackageOperationService $operations = null,
		?ProviderSettingsPresenter $provider_settings = null,
		?NativeProspectiveReleaseFacade $prospective = null,
		?ProviderRegistry $providers = null,
		?PublicRepositoryLookupProfileStore $public_lookup_profiles = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		?ProviderTabLinks $links = null,
		?ActivityStore $activity = null,
		?SecretsStorageProvisioner $secrets_storage = null,
		?callable $verifier_clock = null
	): PortabilityController {
		$catalog                  = new ProviderSecretPolicyCatalog();
		$plugins                ??= $this->default_plugins_stub();
		$themes                 ??= $this->default_themes_stub();
		$registry               ??= new ProviderRegistry( array(), $catalog );
		$secrets                ??= new SecretsFile( null, array(), $catalog );
		$public_lookup_profiles ??= new InMemoryPublicRepositoryLookupProfileStore();
		$application              = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets, $verifier_clock ),
			$operations ?? $this->package_operations( $plugins, $themes, activity: $activity ),
			$secrets,
			prospective_releases: $prospective,
			providers: $providers,
			public_lookup_profiles: $public_lookup_profiles,
			branch_check_evidence: $branch_check_evidence ?? new RepositoryBranchCheckEvidenceStore(),
			activity: $activity,
			secrets_storage: $secrets_storage
		);
		return new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets, public_lookup_profiles: $public_lookup_profiles ),
			new BlueprintArchive(),
			$application,
			$provider_settings ?? $this->provider_settings( $registry, $secrets, $public_lookup_profiles ),
			$links,
			$activity
		);
	}

	private function provider_policy( SecretsFile $secrets, string $provider = 'gh' ): ProviderCredentialPolicy {
		return ( new TemporaryCredentialProvider( $secrets->credentials_for( $provider ), 0, 'repository-id', provider_code: $provider ) )->get_credential_policy();
	}

	private function make_browsable_provider( string $code, string $label, ProviderCredentialPolicy $policy, ?callable $resolver = null, string $kind_code = 'classic', string $kind_label = 'Classic token', string $kind_short = 'Classic' ): RepositoryProvider&ProviderCredentialPolicySupplier&RepositoryBrowser {
		return new class( $code, $label, $policy, $resolver, $kind_code, $kind_label, $kind_short ) implements RepositoryProvider, ProviderCredentialPolicySupplier, RepositoryBrowser {
			use SuppliesProviderDiagnostics;

			public function __construct( private readonly string $code, private readonly string $label, private readonly ProviderCredentialPolicy $policy, private readonly mixed $resolver, private readonly string $kind_code, private readonly string $kind_label, private readonly string $kind_short ) {}
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), $this->label, 'https://example.test/', 'Owner', new ProviderAdminMetadata( array( new CredentialKindMetadata( $this->kind_code, $this->kind_label, $this->kind_short, '', array() ) ), array() ) );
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
			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return is_callable( $this->resolver ) ? ( $this->resolver )( $request ) : new RepositoryDescriptor( ProviderCode::parse( $this->code ), $request->locator, 'example', 'repository-id', false, 'main', $request->credential_id );
			}
			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new RuntimeException( 'Archive preparation is not used by this test.' );
			}
		};
	}

	private function make_release_prospective_facade( string $locator, string $slug, string $tag, string $version, bool $prerelease, ?callable $inspect_override = null, ?callable $acquire_override = null ): NativeProspectiveReleaseFacade {
		$release_provider = $this->createMockForIntersectionOfInterfaces( array( RepositoryProvider::class, RepositoryReleaseSupport::class ) );
		$details_url      = 'https://github.com/' . $locator . '/releases/tag/' . $tag;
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
						'prerelease'            => $prerelease,
						'publication_immutable' => true,
						'published_at'          => '2026-08-17T12:00:00Z',
						'details_url'           => $details_url,
						'expected_asset_names'  => array( $slug . '.zip' ),
					),
				),
			)
		);
		$release_provider->method( 'resolve_release' )->willReturn(
			array(
				'repository_identity' => 'repository-id',
				'release_identity'    => '366',
				'tag'                 => $tag,
				'draft'               => false,
				'prerelease'          => $prerelease,
				'details_url'         => $details_url,
				'commit_identity'     => str_repeat( 'c', 40 ),
				'artifact_filename'   => $slug . '.zip',
				'artifact_identity'   => '366',
				'artifact_size'       => 24,
				'artifact_sha256'     => str_repeat( 'a', 64 ),
				'assurance_facts'     => array(
					'provenance_verified'   => true,
					'publication_immutable' => true,
				),
				'download'            => array(
					'url'             => 'https://github.com/' . $locator . '/releases/download/' . $tag . '/' . $slug . '.zip',
					'allowed_origins' => array( 'https://github.com' ),
				),
			)
		);
		self::assertInstanceOf( RepositoryProvider::class, $release_provider );
		$bridge   = ( new FakeProtocol13ReleaseBridge( inspect_override: $inspect_override ?? self::release_inspect_callback( $slug, 'plugin.php', $tag, $version ), acquire_override: $acquire_override ) )->bridge();
		$registry = new ProviderRegistry( array( $release_provider ), new ProviderSecretPolicyCatalog() );

		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$this->createStub( WordPressCorePackageExecutor::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			$this->createStub( WordPressUpdaterLock::class ),
			$registry,
			can_manage: static fn ( string $type ): bool => \current_user_can( 'manage_options' ) && \current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' ),
			current_user_id: static fn (): int => 7,
			source_guard: new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			release_bridge: $bridge
		);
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
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request snapshot restored in finally.
		$previous = $_POST;
		$_POST    = $post + ( null !== $password ? array( 'password' => $password ) : array() );
		try {
			$result = $this->with_uploaded_blueprint( $blueprint, static fn (): mixed => $controller->handle_preview(), $password );
			self::assertIsArray( $result );
			self::assertTrue( $result['success'] ?? false, is_string( $result['data']['message'] ?? null ) ? $result['data']['message'] : 'Expected preview success.' );
			self::assertIsString( $result['data']['html'] ?? null );
			return $result['data']['html'];
		} finally {
			$_POST = $previous;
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
			$command[] = '-d';
			$command[] = $ini;
		}
		$command = array_merge( $command, array( '-r', $probe, '--', $repo_root ), $args );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated child PHP process is required for open_basedir, disable_functions, and unremovable output buffers.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$repo_root
		);
		self::assertIsResource( $process );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		foreach ( $pipes as $pipe ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipe );
		}
		self::assertSame( 0, proc_close( $process ), $stderr );
		return array(
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}

	/**
	 * @param list<string> $args
	 * @param list<string> $ini_options
	 * @return array<int|string, mixed>
	 */
	private function run_staged_export_probe( string $admin_ns_body, string $main_body, array $args = array(), array $ini_options = array() ): array {
		$probe  = "namespace RAN\\Admin {\n" . $admin_ns_body . "\n}\nnamespace {\n\trequire \$argv[1] . '/vendor/autoload.php';\n\t\$package = new \\RAN\\Portability\\BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'R_example', 'owner/example', 'main', null );\n\t\$blueprint = new \\RAN\\Portability\\PackageBlueprint( array( \$package ) );\n" . $this->probe_controller_php( bind_staged_export: true ) . "\n" . $main_body . "\n}";
		$result = $this->run_php_probe( $probe, $args, $ini_options );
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
		return new PortabilityReadinessSpySecretsFile(
			true,
			profiles_provider: static fn ( string $p ): array => 'gh' === $p ? array( 'saved-profile' => $profile ) : array(),
			has_available_callback: static fn ( string $p, ?string $id ): bool => 'gh' === $p && 'saved-profile' === $id,
			material_override: static fn ( string $p, ?string $id ): ?array => 'gh' === $p && 'saved-profile' === $id ? self::material_record( 'saved-profile', 'gh', 'classic', $secret ) : null,
			imported_profile_id: $imported_profile_id,
			catalog: $catalog
		);
	}

	private function package_stub( string $identifier = 'example/example.php', string $display_name = 'Example', string $provider = 'gh', string $repository = 'owner/repository', string $provider_repository_id = 'repository-id', string $credential_id = 'valid-profile', bool $is_private = false ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_display_name' )->willReturn( $display_name );
		$package->method( 'get_slug' )->willReturn( (string) strtok( $identifier, '/' ) );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_provider_repository_id' )->willReturn( $provider_repository_id );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, $repository, $provider_repository_id, 'main', $is_private, $credential_id ) );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'is_private' )->willReturn( $is_private );
		$package->method( 'get_subdirectory' )->willReturn( null );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		return $package;
	}

	private function dual_use_lookup_blueprint( string $label = 'Dual-use token' ): PackageBlueprint {
		$package = $this->blueprint_package();
		return new PackageBlueprint( array( $package ), array( $this->blueprint_credential( 'gh', $label, 'ghp_' . str_repeat( 'a', 36 ), array( $package ), 'classic', array( 'owner' => '' ), true ) ) );
	}

	private function probe_controller_php( string $activity_expr = 'null', bool $bind_staged_export = false ): string {
		$staged = $bind_staged_export ? "\n\t\$method = ( new \\ReflectionClass( \$controller ) )->getMethod( 'staged_export_bytes' );" : '';
		return <<<PHP
	\$probe_db = new \\RAN\\Storage\\Database( new \\stdClass() );
	\$probe_plugins = new \\RAN\\Storage\\PluginRepository( \$probe_db );
	\$probe_themes = new \\RAN\\Storage\\ThemeRepository( \$probe_db );
	\$probe_catalog = new \\RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
	\$probe_registry = new \\RAN\\RepositoryProvider\\ProviderRegistry( array(), \$probe_catalog );
	\$probe_secrets = new \\RAN\\Secrets\\SecretsFile( null, array(), \$probe_catalog, location_resolver: new \\RAN\\Secrets\\PrivateLocationCandidateResolver( \$argv[1] ) );
	\$probe_lock = new \\RAN\\WordPress\\WordPressUpdaterLock();
	\$probe_attempts = new \\RAN\\Deployment\\DeploymentAttemptRepository( new \\stdClass(), 'wp_ran_attempts', null, null, \$probe_db );
	\$probe_ops = new \\RAN\\PackageOperationService( \$probe_plugins, \$probe_themes, new \\RAN\\Deployment\\DeploymentCoordinator( \$probe_attempts, \$probe_plugins, \$probe_themes, \$probe_registry, new \\RAN\\Deployment\\WordPressWorkerWakeup( \$probe_attempts ), '/tmp/maintenance', \$probe_lock ), new \\RAN\\PackageRemoval\\PackageRemovalService( \$probe_plugins, \$probe_themes, new \\RAN\\PackageRemoval\\WordPressPackageRemovalGateway(), null, \$probe_lock ), \$probe_lock );
	\$controller = new \\RAN\\Admin\\PortabilityController( new \\RAN\\Portability\\ManagedPackageBlueprintExporter( \$probe_plugins, \$probe_themes, \$probe_secrets ), new \\RAN\\Portability\\BlueprintArchive(), new \\RAN\\Portability\\PortabilityApplicationService( new \\RAN\\Portability\\BlueprintReviewer( \$probe_plugins, \$probe_themes ), new \\RAN\\Portability\\BlueprintRepositoryVerifier( \$probe_registry, \$probe_secrets ), \$probe_ops, \$probe_secrets ), new \\RAN\\Admin\\ProviderSettingsPresenter( \$probe_registry, \$probe_secrets, new \\RAN\\Storage\\CredentialUsageReader( new \\stdClass(), 'wp_ran_packages', \$probe_db ) ), activity: {$activity_expr} );{$staged}
PHP;
	}

	private function export_controller( ?SecretsFile $secrets = null, ?PluginRepository $plugins = null, ?ThemeRepository $themes = null ): PortabilityController {
		if ( null === $plugins ) {
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $this->package_stub() ) );
		}
		if ( null === $themes ) {
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
		}
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->export_activity                   = new ActivityConnection();
		return $this->make_controller( plugins: $plugins, themes: $themes, secrets: $secrets ?? new SecretsFile( null, array() ), activity: new ActivityStore( $this->export_activity, 'test_activity' ) );
	}

	/** @param-out TemporaryCredentialProvider $provider */
	private function preview_controller( SecretsFile $secrets, bool $installed = false, string $type = 'plugin', ?TemporaryCredentialProvider &$provider = null, ?NativeProspectiveReleaseFacade $prospective = null, ?ProviderCredentialStore $provider_credentials = null, ?ProviderSecretPolicyCatalog $catalog = null ): PortabilityController {
		$plugins   = $this->default_plugins_stub( $installed && 'plugin' === $type );
		$themes    = $this->default_themes_stub( $installed && 'theme' === $type );
		$catalog ??= new ProviderSecretPolicyCatalog();
		$provider = new TemporaryCredentialProvider( $provider_credentials ?? $secrets->credentials_for( 'gh' ), 0, 'repository-id' );
		return $this->make_controller( plugins: $plugins, themes: $themes, registry: new ProviderRegistry( array( $provider ), $catalog ), secrets: $secrets, prospective: $prospective );
	}

	private function blueprint_archive( PackageBlueprint $blueprint, #[\SensitiveParameter] ?string $password = null ): string {
		$key = hash( 'sha256', $blueprint->canonical_json() . "\0" . (string) $password );
		if ( isset( self::$archive_cache[ $key ] ) && is_file( self::$archive_cache[ $key ] ) ) {
			return self::$archive_cache[ $key ];
		}
		$file = tempnam( sys_get_temp_dir(), 'ran-booster-portability-controller-' );
		self::assertIsString( $file );
		( new BlueprintArchive() )->write_to( $file, $blueprint, $password );
		self::$archive_cache[ $key ] = $file;

		return $file;
	}

	private function blueprint_package( string $type = 'plugin', ?string $identifier = null, string $provider = 'gh' ): BlueprintPackage {
		return new BlueprintPackage( $type, $identifier ?? ( 'plugin' === $type ? 'example/example.php' : 'example-theme' ), 'Example', $provider, 'repository-id', 'owner/repository', 'main', null );
	}

	private function release_package( string $slug, string $main_file = 'plugin.php', string $channel = 'stable', string $type = 'plugin', ?string $locator = null, ?string $name = null, ?string $repo_id = null ): BlueprintPackage {
		$identifier = 'plugin' === $type ? $slug . '/' . $main_file : $slug;
		return new BlueprintPackage( $type, $identifier, $name ?? 'Release', 'gh', $repo_id ?? 'repository-id', $locator ?? 'owner/' . $slug, '', null, new ManagedReleaseConfiguration( $slug, $main_file, $channel ) );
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

	/** @return array<mixed>&array{status:string,message:string} */
	private function apply_failure( Throwable $failure ): array {
		$result = $this->invoke_private( $this->make_controller(), 'apply_failure', $failure );
		self::assertIsArray( $result );
		self::assertIsString( $result['status'] ?? null );
		self::assertIsString( $result['message'] ?? null );
		return $result;
	}

	private function sign_row_review( PortabilityController $controller, PackageBlueprint $blueprint ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request fixture is signed as the review nonce the controller would issue.
		$row     = (int) $_POST['row'];
		$targets = $this->invoke_private( $controller, 'target_credential_ids' );
		self::assertIsArray( $targets );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request fixture is signed as the review nonce the controller would issue.
		$action = $this->invoke_private( $controller, 'row_review_nonce_action', $blueprint, $row, $this->invoke_private( $controller, 'requested_action' ), '1' === (string) ( $_POST['adopt'] ?? '' ), $targets[ $row ] ?? null, $this->invoke_private( $controller, 'credential_decisions', $blueprint ) );
		self::assertIsString( $action );
		$_POST['review_nonce'] = \wp_create_nonce( $action );
	}

	private function rendered_review_nonce( string $html, int $row ): string {
		return self::extract_attr( $html, '/<tr data-portability-row="' . $row . '"[^>]*\sdata-portability-review-nonce="([^"]+)"/' );
	}

	private function set_uploaded_blueprint( string $file ): void {
		if ( is_file( $file ) ) {
			$upload = tempnam( sys_get_temp_dir(), 'ran-booster-portability-upload-' );
			self::assertIsString( $upload );
			self::assertTrue( copy( $file, $upload ) );
			$this->temp_files[] = $upload;
			$file               = $upload;
		}
		$GLOBALS['ran_booster_repository_admin_uploaded_files'] = array( $file );
		$_FILES['blueprint']                                    = array(
			'error'    => UPLOAD_ERR_OK,
			'tmp_name' => $file,
			'name'     => 'ran-booster-blueprint.zip',
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused evidence-invalidation spy belongs with controller behavior tests.
final class PortabilityEvidenceSpyStore extends RepositoryBranchCheckEvidenceStore {
	public int $bumps = 0;

	public function __construct( private readonly bool $throw_on_bump = false ) {}

	public function bump_provider_generation( string $provider ): void {
		unset( $provider );
		++$this->bumps;
		if ( $this->throw_on_bump ) {
			throw new RuntimeException( 'Fixture evidence store unavailable.' );
		}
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
	public function __construct(
		private readonly bool $ready,
		private readonly ?Closure $profiles_provider = null,
		private readonly ?Closure $has_available_callback = null,
		private readonly ?Closure $material_override = null,
		private readonly ?string $imported_profile_id = null,
		?ProviderSecretPolicyCatalog $catalog = null
	) {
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
