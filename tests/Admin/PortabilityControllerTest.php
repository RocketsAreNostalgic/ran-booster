<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\PackageOperationService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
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
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Theme;
use ReflectionClass;
use RuntimeException;
use RAN\Tests\Portability\TemporaryCredentialProvider;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositorySourceGuardDatabase.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

final class PortabilityControllerTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	/** The Activity connection behind the latest export_controller(); refused and failed exports must leave it empty. */
	private ?\RAN\Tests\Activity\ActivityConnection $export_activity = null;

	#[DataProvider( 'export_filename_sites' )]
	public function test_export_filename_uses_the_site_host_and_utc( string $site_url, string $host ): void {
		$controller = ( new ReflectionClass( PortabilityController::class ) )->newInstanceWithoutConstructor();
		$method     = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'export_filename' );
		$timezone   = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC output is independent of the PHP process timezone.
		date_default_timezone_set( 'Pacific/Auckland' );
		try {
			$filename = $method->invoke( $controller, $site_url, 1793181600 );
			self::assertSame( '20261028-100000_' . $host . '_ran_booster_blueprint.zip', $filename );
			self::assertSame( 1, substr_count( $filename, '.' ) );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $timezone );
		}
	}

	/** @return array<string, array{string, string}> */
	public static function export_filename_sites(): array {
		return array(
			'example'         => array( 'https://example.com/', 'examplecom' ),
			'domain and port' => array( 'https://WWW.Example.com:8443/path', 'wwwexamplecom' ),
			'subdomain'       => array( 'https://a.b.example.com/', 'abexamplecom' ),
			'ipv4 site'       => array( 'http://192.0.2.1:8080/', '192021' ),
			'local site'      => array( 'http://localhost:10008/', 'localhost' ),
			'ipv6 site'       => array( 'http://[::1]:8080/', 'ipv6---1' ),
			'mapped ipv6'     => array( 'http://[::ffff:192.0.2.1]/', 'ipv6---ffff-192021' ),
			'ipv6 lookalike'  => array( 'https://ipv6---1-address/', 'ipv6---1-address' ),
			'utf8 lookalike'  => array( 'https://utf8-42c39c434845522e6465/', 'utf8-42c39c434845522e6465' ),
			'utf8 dns labels' => array( 'https://utf8.42c39c434845522e6465/', 'utf842c39c434845522e6465' ),
			'collapsed a.bc'  => array( 'https://a.bc/', 'abc' ),
			'collapsed ab.c'  => array( 'https://ab.c/', 'abc' ),
			'reserved marker' => array( 'https://utf8__42c39c434845522e6465/', 'site' ),
			'reserved ipv6'   => array( 'https://ipv6__--1/', 'site' ),
			'no host'         => array( '/relative', 'site' ),
			'only dots'       => array( 'https://.../', 'site' ),
			'empty label'     => array( 'https://example..com/', 'site' ),
			'bad label'       => array( 'https://-example.com/', 'site' ),
			'label too long'  => array( 'https://' . str_repeat( 'a', 64 ) . '.com/', 'site' ),
			'unsafe host'     => array( 'https://foo_bar.example/', 'site' ),
			'userinfo'        => array( 'https://user:pass@EXAMPLE.com/', 'site' ),
			'long host'       => array( 'https://' . str_repeat( 'a', 60 ) . '.' . str_repeat( 'b', 60 ) . '/', str_repeat( 'a', 60 ) . str_repeat( 'b', 60 ) ),
			'maximum host'    => array( 'https://' . implode( '.', array_merge( array_fill( 0, 4, str_repeat( 'a', 50 ) ), array( str_repeat( 'b', 13 ) ) ) ) . '/', str_repeat( 'a', 200 ) . str_repeat( 'b', 13 ) ),
			'oversized host'  => array( 'https://' . implode( '.', array_merge( array_fill( 0, 4, str_repeat( 'a', 50 ) ), array( str_repeat( 'b', 14 ) ) ) ) . '/', 'site' ),
			'header control'  => array( "https://example.com\r\nX-Forged.example/", 'site' ),
		);
	}

	public function test_export_filename_handles_internationalized_and_malformed_hosts(): void {
		$controller = ( new ReflectionClass( PortabilityController::class ) )->newInstanceWithoutConstructor();
		$method     = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'export_filename' );
		$has_idna   = function_exists( 'idn_to_ascii' ) && defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) && defined( 'INTL_IDNA_VARIANT_UTS46' );
		foreach ( array(
			'BÜCHER.de'             => $has_idna ? 'xn--bcher-kvade' : 'utf8-' . bin2hex( 'BÜCHER.de' ),
			'faß.de'                => $has_idna ? 'xn--fa-hiade' : 'utf8-' . bin2hex( 'faß.de' ),
			'bücher%2f.example'     => 'site',
			'bücher_unsafe.example' => 'site',
			"bad\xc3.example"       => 'site',
		) as $host => $expected ) {
			$filename = $method->invoke( $controller, 'https://' . $host . '/', 1793181600 );
			self::assertSame( '20261028-100000_' . $expected . '_ran_booster_blueprint.zip', $filename );
			self::assertSame( 1, substr_count( $filename, '.' ) );
		}
	}

	public function test_mixed_preview_compares_release_configuration_without_enabling_apply(): void {
		$release = new BlueprintPackage( 'plugin', 'release/release.php', 'Release', 'gh', 'release-id', 'owner/release', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'release', 'release.php', 'stable' ) );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_material' );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_ready' );
		$provider = null;
		$review   = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' );
		$html     = $review->invoke( $this->preview_controller( $secrets, false, 'plugin', $provider ), new PackageBlueprint( array( $this->blueprint_package(), $release ) ), array(), array() );

		self::assertSame( 2, substr_count( $html, 'Not installed on this site.' ) );
		self::assertSame( 2, substr_count( $html, 'The Blueprint specifies no exact version or commit; the latest has not been determined.' ) );
		self::assertStringNotContainsString( 'This settings comparison does not inspect package files.', $html );
		self::assertStringContainsString( 'data-portability-row="1" data-portability-action="blocked"', $html );
		self::assertStringContainsString( 'Booster does not check compatibility or installed files. Dependencies are not installed automatically.', $html );
		self::assertNotNull( $provider );
		self::assertSame( array( null, null ), $provider->credential_ids );
	}

	public function test_exact_selections_remain_visible_and_blocked_without_provider_reads(): void {
		$branch_record              = $this->blueprint_package()->to_array();
		$branch_record['selection'] = array( 'commit' => str_repeat( 'a', 40 ) );
		$packages                   = array( BlueprintPackage::from_array( $branch_record ) );
		foreach ( array( 'b', 'c' ) as $digest ) {
			$release             = new BlueprintPackage( 'plugin', $digest . '/plugin.php', 'Release', 'gh', 'release-' . $digest, 'owner/' . $digest, '', null, new \RAN\WordPress\ManagedReleaseConfiguration( $digest, 'plugin.php' ) );
			$record              = $release->to_array();
			$record['selection'] = array(
				'release_id'      => 'release<id>',
				'tag'             => 'tag<script>',
				'version'         => '1.0.0<version>',
				'commit'          => str_repeat( 'd', 40 ),
				'artifact_id'     => 'artifact<id>',
				'artifact_sha256' => str_repeat( $digest, 64 ),
				'artifact_size'   => 1234,
			);
			$packages[]          = BlueprintPackage::from_array( $record );
		}
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_material' );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_ready' );
		$provider = null;
		$review   = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' );
		$html     = $review->invoke( $this->preview_controller( $secrets, false, 'plugin', $provider ), new PackageBlueprint( $packages ), array(), array() );

		self::assertSame( 3, substr_count( $html, 'Requested version or commit' ) );
		self::assertStringNotContainsString( 'This settings comparison does not inspect package files.', $html );
		self::assertSame( 3, substr_count( $html, 'data-portability-action="blocked"' ) );
		foreach ( array( str_repeat( 'a', 40 ), str_repeat( 'b', 64 ), str_repeat( 'c', 64 ), str_repeat( 'd', 40 ), 'release&lt;id&gt;', 'tag&lt;script&gt;', '1.0.0&lt;version&gt;', 'artifact&lt;id&gt;', '1234' ) as $value ) {
			self::assertStringContainsString( '<code>' . $value . '</code>', $html );
		}
		self::assertStringNotContainsString( '<script>', $html );
		self::assertNotNull( $provider );
		self::assertSame( array(), $provider->credential_ids );
	}

	public function test_release_preview_displays_different_local_branch_configuration(): void {
		$release = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( true );
		$plugins->method( 'has_management_record' )->willReturn( true );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->managed_plugin( DeploymentPolicy::DISABLED, branch: 'old<branch>' ) );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_material' );
		$registry   = new ProviderRegistry();
		$controller = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $this->createStub( ThemeRepository::class ) ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
				$secrets
			),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
		);
		$review     = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' );
		$html       = $review->invoke( $controller, new PackageBlueprint( array( $release ) ), array(), array() );

		self::assertStringContainsString( 'Settings differ from the Blueprint.', $html );
		self::assertStringContainsString( 'old&lt;branch&gt;', $html );
		self::assertStringContainsString( 'Release asset', $html );
		self::assertStringContainsString( 'Release track', $html );
		self::assertStringContainsString( 'data-portability-action="protected"', $html );
		self::assertStringContainsString( 'Leave unchanged', $html );
	}

	public function test_comparison_details_escape_current_and_requested_configuration(): void {
		$render = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'render_review' );
		$html   = $render->invoke(
			$this->controller(),
			array(
				array(
					'action'     => 'blocked',
					'comparison' => array(
						'state'       => 'different',
						'differences' => array( 'repository', 'source' ),
						'current'     => array(
							'repository' => '<script>current</script>',
							'source'     => array(
								'kind'   => 'branch',
								'branch' => 'old',
							),
						),
						'requested'   => array(
							'repository' => '<img src=x>',
							'source'     => array(
								'kind'    => 'release_asset',
								'channel' => 'stable',
							),
						),
					),
				),
			)
		);

		self::assertStringContainsString( 'Settings differ from the Blueprint.', $html );
		self::assertStringContainsString( 'Current configuration', $html );
		self::assertStringContainsString( 'Requested configuration', $html );
		self::assertStringContainsString( '&lt;script&gt;current&lt;/script&gt;', $html );
		self::assertStringContainsString( '&lt;img src=x&gt;', $html );
		self::assertStringContainsString( 'Release track', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<img src=x>', $html );
	}

	public function test_install_and_adopt_rows_show_source_and_verified_repository_before_apply(): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_material' );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_ready' );
		$secrets->expects( self::never() )->method( 'credential_profiles' );

		$provider  = new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 0, 'repository-id', false, 'gh', 'GitHub' );
		$registry  = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$presenter = new ProviderSettingsPresenter( $registry, $secrets, ( new ReflectionClass( \RAN\Storage\CredentialUsageReader::class ) )->newInstanceWithoutConstructor() );
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$installed = array(
			'adopted-branch/plugin.php'  => true,
			'adopted-release/plugin.php' => true,
			'adopted-cached/plugin.php'  => true,
		);
		$plugins->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => $installed[ $id ] ?? false );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'is_installed' )->willReturn( false );
		$themes->method( 'has_management_record' )->willReturn( false );

		$release_provider = $this->createMockForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				RepositoryReleaseSupport::class,
			)
		);
		$release_provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$release_provider->method( 'resolve_repository' )->willReturn( new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/rel', 'install-rel', 'repository-id', false, 'main', null ) );
		$release_provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/owner/rel' );
		$release_provider->method( 'release_details_url' )->willReturn( 'https://github.com/owner/rel/releases/tag/v2.0.0-rc.1' );
		$release_provider->method( 'list_releases' )->willReturn(
			array(
				'candidates' => array(
					array(
						'release_identity'      => '366',
						'tag'                   => 'v2.0.0-rc.1',
						'version'               => '2.0.0-rc.1',
						'prerelease'            => true,
						'publication_immutable' => true,
						'published_at'          => '2026-08-17T12:00:00Z',
						'details_url'           => 'https://github.com/owner/rel/releases/tag/v2.0.0-rc.1',
						'expected_asset_names'  => array( 'install-rel.zip' ),
					),
				),
			)
		);
		$release_provider->method( 'resolve_release' )->willReturn(
			array(
				'repository_identity' => 'repository-id',
				'release_identity'    => '366',
				'tag'                 => 'v2.0.0-rc.1',
				'draft'               => false,
				'prerelease'          => true,
				'details_url'         => 'https://github.com/owner/rel/releases/tag/v2.0.0-rc.1',
				'commit_identity'     => str_repeat( 'c', 40 ),
				'artifact_filename'   => 'install-rel.zip',
				'artifact_identity'   => '366',
				'artifact_size'       => 24,
				'artifact_sha256'     => str_repeat( 'a', 64 ),
				'assurance_facts'     => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => true,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => true,
					'publication_immutable'         => true,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'download'            => array(
					'url'             => 'https://github.com/owner/rel/releases/download/v2.0.0-rc.1/install-rel.zip',
					'allowed_origins' => array( 'https://github.com' ),
				),
			)
		);
		self::assertInstanceOf( RepositoryProvider::class, $release_provider );
		$bridge      = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $p, string $t, string $l, string $id, string $tag, string $ch, array $context ): array {
				unset( $p, $t, $l, $id, $tag, $ch );
				return array(
					'ok'             => true,
					'code'           => 'release_inspected',
					'value'          => \RAN\Tests\Support\FakeProtocol13ReleaseBridge::inspection_to_facts(
						$context,
						new RepositoryReleaseInspection( '366', 'v2.0.0-rc.1', '2.0.0-rc.1', str_repeat( 'c', 40 ), 'install-rel', 'plugin.php', 'v2:' . str_repeat( 'a', 64 ) )
					),
					'retry_after'    => null,
					'cleanup_status' => 'complete',
				);
			}
		) )->bridge();
		$prospective = $this->native_prospective_facade( $release_provider, $bridge );

		$controller = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
				$secrets,
				prospective_releases: $prospective
			),
			$presenter
		);

		$blueprint = new PackageBlueprint(
			array(
				new BlueprintPackage( 'plugin', 'demo/plugin.php', 'Install Branch', 'gh', 'repository-id', 'owner/mono', 'release-v2', 'plugins/demo' ),
				new BlueprintPackage( 'plugin', 'install-rel/plugin.php', 'Install Release', 'gh', 'repository-id', 'owner/rel', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'install-rel', 'plugin.php', 'prerelease' ) ),
				new BlueprintPackage( 'plugin', 'adopted-branch/plugin.php', 'Adopt Branch', 'gh', 'repository-id', 'owner/adopted-branch', 'main', null ),
				new BlueprintPackage( 'plugin', 'adopted-release/plugin.php', 'Adopt Release', 'gh', 'repository-id', 'owner/adopted-release', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'adopted-release', 'plugin.php', 'stable' ) ),
				new BlueprintPackage( 'plugin', 'adopted-cached/plugin.php', 'Adopt Cached', 'gh', 'repository-id', 'owner/adopted-branch', 'develop', null ),
			)
		);

		$review   = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' );
		$html     = $review->invoke( $controller, $blueprint, array(), array() );
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath  = new \DOMXPath( $document );
		$groups = $xpath->query( '//table[contains(@class,"ran-booster-portability__table")]/tbody' );
		self::assertInstanceOf( \DOMNodeList::class, $groups );
		self::assertCount( 5, $groups );

		// Provider always resolves canonical locator "owner/repository", proving adopt reasons
		// name the provider-confirmed repository rather than the Blueprint alias.
		$expectations = array(
			0 => array(
				'action'  => 'install',
				'summary' => 'GitHub: owner/mono · Branch: release-v2 · Subdirectory: plugins/demo',
				'reason'  => 'Ready to migrate; all checks passed.',
				'details' => array( 'Git provider: GitHub', 'Repository: owner/mono', 'Source: Branch', 'Branch: release-v2', 'Subdirectory: plugins/demo' ),
			),
			1 => array(
				'action'  => 'install',
				'summary' => 'GitHub: owner/rel · Releases (Preview)',
				'reason'  => 'Ready to migrate; all checks passed.',
				'details' => array( 'Git provider: GitHub', 'Repository: owner/rel', 'Source: Release asset', 'Release track: prerelease' ),
			),
			2 => array(
				'action'  => 'adopt',
				'summary' => 'GitHub: owner/adopted-branch · Branch: main · Repository root',
				'reason'  => 'Repository owner/repository verified; ready to connect. Existing files and activation will be preserved.',
				'details' => array( 'Git provider: GitHub', 'Repository: owner/adopted-branch', 'Source: Branch', 'Branch: main', 'Subdirectory: None' ),
			),
			3 => array(
				'action'  => 'adopt',
				'summary' => 'GitHub: owner/adopted-release · Releases (Stable)',
				'reason'  => 'Repository owner/repository verified. Release readiness will be checked when applying; files and activation will be preserved.',
				'details' => array( 'Git provider: GitHub', 'Repository: owner/adopted-release', 'Source: Release asset', 'Release track: stable' ),
			),
			4 => array(
				'action'  => 'adopt',
				'summary' => 'GitHub: owner/adopted-branch · Branch: develop · Repository root',
				'reason'  => 'Repository owner/repository verified; ready to connect. Existing files and activation will be preserved.',
				'details' => array( 'Git provider: GitHub', 'Repository: owner/adopted-branch', 'Source: Branch', 'Branch: develop', 'Subdirectory: None' ),
			),
		);

		foreach ( $expectations as $index => $expected ) {
			$group = $groups->item( $index );
			self::assertInstanceOf( \DOMElement::class, $group );
			self::assertSame(
				1.0,
				$xpath->evaluate( sprintf( 'count(./tr[@data-portability-row="%d"][@data-portability-action="%s"])', $index, $expected['action'] ), $group ),
				'Row ' . $index . ' action mismatch'
			);
			$checkbox_xpath = 'adopt' === $expected['action']
				? sprintf( 'count(./tr[@data-portability-row="%d"]//input[@data-portability-select][@value="%d"][not(@checked)])', $index, $index )
				: sprintf( 'count(./tr[@data-portability-row="%d"]//input[@data-portability-select][@value="%d"][@checked])', $index, $index );
			self::assertSame(
				1.0,
				$xpath->evaluate( $checkbox_xpath, $group ),
				'Row ' . $index . ' Apply checkbox state mismatch'
			);
			$package_cell = trim( (string) $xpath->evaluate( sprintf( 'string(./tr[@data-portability-row="%d"]/td[1])', $index ), $group ) );
			self::assertStringContainsString( $expected['summary'], $package_cell );
			$state_cell = trim( (string) $xpath->evaluate( sprintf( 'string(./tr[@data-portability-row="%d"]/td[3])', $index ), $group ) );
			self::assertStringContainsString( $expected['reason'], $state_cell );
			if ( 'adopt' === $expected['action'] ) {
				self::assertStringNotContainsString( 'Repository owner/adopted-', $state_cell );
			}
			$details_text = trim( (string) $xpath->evaluate( sprintf( 'string(./tr[@data-portability-details-for="%d"])', $index ), $group ) );
			self::assertStringContainsString( 'Requested configuration', $details_text );
			foreach ( $expected['details'] as $detail ) {
				self::assertStringContainsString( $detail, $details_text );
			}
		}
		// Row 4 reused the preview observation cached by Row 2 instead of resolving a 5th time.
		self::assertCount( 4, $provider->credential_ids );
	}

	public function test_install_and_adopt_source_display_escapes_untrusted_values(): void {
		$render = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'render_review' );
		$html   = $render->invoke(
			$this->controller(),
			array(
				array(
					'name'       => 'Demo',
					'identifier' => 'demo/demo.php',
					'type'       => 'Plugin',
					'action'     => 'adopt',
					'reason'     => 'Repository owner/<script>repo</script> verified; ready to adopt.',
					'source'     => array(
						'provider_label' => 'Git<Hub>',
						'repository'     => 'owner/<script>repo</script>',
						'kind'           => 'branch',
						'branch'         => 'feat/<img src=x>',
						'subdirectory'   => 'sub/<b>dir</b>',
						'channel'        => null,
					),
					'comparison' => array(
						'state'       => 'unmanaged',
						'differences' => array(),
						'requested'   => array(
							'provider'   => 'gh',
							'repository' => 'owner/<script>repo</script>',
							'source'     => array(
								'kind'         => 'branch',
								'branch'       => 'feat/<img src=x>',
								'subdirectory' => array( 'unexpected' ),
							),
						),
					),
				),
				array(
					'name'       => 'Rel',
					'identifier' => 'rel/rel.php',
					'type'       => 'Plugin',
					'action'     => 'install',
					'reason'     => 'Ready to migrate; all checks passed.',
					'source'     => array(
						'provider_label' => 'GitHub',
						'repository'     => 'owner/rel',
						'kind'           => 'release_asset',
						'branch'         => null,
						'subdirectory'   => null,
						'channel'        => 'nightly<script>',
					),
				),
			)
		);

		self::assertStringContainsString( 'Git&lt;Hub&gt;: owner/&lt;script&gt;repo&lt;/script&gt; · Branch: feat/&lt;img src=x&gt; · Subdirectory: sub/&lt;b&gt;dir&lt;/b&gt;', $html );
		self::assertStringContainsString( 'Repository owner/&lt;script&gt;repo&lt;/script&gt; verified; ready to adopt.', $html );
		self::assertStringContainsString( 'GitHub: owner/rel · Releases (nightly&lt;script&gt;)', $html );
		self::assertStringNotContainsString( 'Releases (Stable)', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<img src=x>', $html );
		self::assertStringNotContainsString( '<b>dir</b>', $html );
	}

	public function test_requirement_reports_show_uncertainty_conflicts_and_escape_dependencies(): void {
		$render = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'render_review' );
		$html   = $render->invoke(
			$this->controller(),
			array(
				array(
					'action'              => 'blocked',
					'repository_conflict' => true,
					'requirements'        => array(
						'basis'        => 'installed_headers',
						'checks'       => array(
							'requires_php'       => 'failed',
							'requires_wordpress' => 'not_supplied',
						),
						'dependencies' => array(
							'<script>parent</script>' => 'missing',
							'included'                => 'selected',
						),
					),
				),
			),
			array(),
			array(
				'requires_php' => array(
					'minimum'      => '99.0',
					'declared'     => 1,
					'not_declared' => 0,
					'missing'      => 1,
				),
			)
		);
		self::assertStringContainsString( 'Minimum versions reported for all packages in this Blueprint', $html );
		self::assertStringContainsString( '<summary>Minimum requirements</summary>', $html );
		self::assertStringContainsString( '<strong>PHP minimum</strong>: <code>99.0</code>.', $html );
		self::assertStringContainsString( 'missing observations: 1', $html );
		self::assertStringContainsString( 'Declared minimum not met', $html );
		self::assertStringContainsString( 'Observation not supplied', $html );
		self::assertStringContainsString( '<ul class="ran-booster-portability__requirements-exceptions">', $html );
		self::assertStringContainsString( 'Dependencies are not installed automatically.', $html );
		self::assertStringContainsString( 'requested package may differ', $html );
		self::assertStringContainsString( 'conflicting sources', $html );
		self::assertStringContainsString( 'Selected; installation and activation not verified.', $html );
		self::assertStringContainsString( '&lt;script&gt;parent&lt;/script&gt;', $html );
		self::assertStringNotContainsString( '<script>', $html );
	}

	public function test_release_review_is_projected_as_escaped_row_bound_evidence(): void {
		$package                     = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) );
		$review                      = array(
			'release_id'   => '366',
			'tag'          => 'v1.2.3<script>',
			'version'      => '1.2.3',
			'channel'      => 'stable',
			'fingerprint'  => 'v2:' . str_repeat( 'a', 64 ),
			'package_root' => 'example',
			'main_file'    => 'example.php',
		);
		$item                        = new BlueprintPlanItem( $package, TargetPackageAction::INSTALL, TargetPackageReason::NONE, $review );
		$method                      = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'row' );
		$row                         = $method->invoke( $this->controller(), $item );
		$row['release_review_nonce'] = 'nonce<review>';
		$render                      = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'render_review' );
		$html                        = $render->invoke( $this->controller(), array( $row ) );

		self::assertStringContainsString( 'data-portability-release-review="{&quot;release_id&quot;:&quot;366&quot;', $html );
		self::assertStringContainsString( 'data-portability-release-review-nonce="nonce&lt;review&gt;"', $html );
		self::assertStringContainsString( 'Reviewed release 1.2.3 (v1.2.3&lt;script&gt;). Booster installs the Git provider’s first candidate, which may not be the newest.', $html );
	}

	public function test_release_review_nonce_accepts_the_previous_wordpress_nonce_tick(): void {
		$package    = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) );
		$blueprint  = new PackageBlueprint( array( $package ) );
		$review     = array(
			'release_id'   => '366',
			'tag'          => 'v1.2.3',
			'version'      => '1.2.3',
			'channel'      => 'stable',
			'fingerprint'  => 'v2:' . str_repeat( 'a', 64 ),
			'package_root' => 'example',
			'main_file'    => 'example.php',
		);
		$controller = $this->controller();
		$reflection = new ReflectionClass( PortabilityController::class );
		$action     = $reflection->getMethod( 'release_review_nonce_action' )->invoke( $controller, $blueprint, 0, $review, null, array() );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request snapshot restored after nonce-tick verification.
		$previous = $_POST;
		$_POST    = array( 'release_review_nonce' => 'nonce-for-' . $action );
		$GLOBALS['ran_booster_repository_admin_nonce_result'] = 2;

		try {
			self::assertTrue( $reflection->getMethod( 'valid_release_review_nonce' )->invoke( $controller, $blueprint, 0, $review, null, array() ) );
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			$_POST = $previous;
		}
	}

	#[DataProvider( 'invalid_release_review_evidence' )]
	public function test_apply_refuses_missing_or_forged_release_review_evidence_before_provider_work( ?string $nonce ): void {
		$package  = new BlueprintPackage( 'plugin', 'release/release.php', 'Release', 'gh', 'repository-id', 'owner/release', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'release', 'release.php', 'stable' ) );
		$file     = $this->blueprint_archive( new PackageBlueprint( array( $package ) ) );
		$secrets  = $this->createMock( SecretsFile::class );
		$provider = null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request fixture exercises the controller's purpose-specific nonce rejection.
		$previous = $_POST;
		$this->set_uploaded_blueprint( $file );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request fixture exercises the controller's purpose-specific nonce rejection.
		$_POST = array(
			'row'            => '0',
			'review_action'  => 'install',
			'selected_rows'  => array( '0' ),
			'release_review' => (string) wp_json_encode(
				array(
					'release_id'   => '366',
					'tag'          => 'v1.2.3',
					'version'      => '1.2.3',
					'channel'      => 'stable',
					'fingerprint'  => 'v2:' . str_repeat( 'a', 64 ),
					'package_root' => 'release',
					'main_file'    => 'release.php',
				)
			),
		);
		if ( null !== $nonce ) {
			$_POST['release_review_nonce'] = $nonce;
		}

		$this->start_log_capture();
		try {
			$result = $this->preview_controller( $secrets, provider: $provider )->handle_apply();
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			$_POST = $previous;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
		self::assertSame( 'skipped', $result['data']['status'] );
		self::assertStringContainsString( 'reviewed release evidence changed or expired', $result['data']['message'] );
		self::assertSame( array( '[ran-booster] Blueprint package apply finished. {"operation":"portability_apply","outcome_code":"skipped","state":"none","package_slug":"release"}' ), $lines );
		self::assertNotNull( $provider );
		self::assertSame( array(), $provider->credential_ids );
	}

	public function test_controller_generated_release_review_nonce_accepts_its_exact_apply_round_trip_and_refuses_changed_intent(): void {
		$release          = new \RAN\WordPress\ManagedReleaseConfiguration( 'release', 'release.php', 'stable' );
		$blueprint        = new PackageBlueprint(
			array(
				new BlueprintPackage( 'plugin', 'release/release.php', 'Release', 'gh', 'repository-id', 'owner/repository', '', null, $release ),
				new BlueprintPackage( 'theme', 'release-theme', 'Release theme', 'gh', 'repository-id', 'owner/repository', '', null, new \RAN\WordPress\ManagedReleaseConfiguration( 'release-theme', 'style.css', 'stable' ) ),
			)
		);
		$release_provider = $this->createMockForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				RepositoryReleaseSupport::class,
			)
		);
		$release_provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$release_provider->method( 'resolve_repository' )->willReturn( new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'release', 'repository-id', false, 'main', null ) );
		$release_provider->method( 'expected_update_uri' )->willReturn( 'https://github.com/owner/repository' );
		$release_provider->method( 'release_details_url' )->willReturn( 'https://github.com/owner/repository/releases/tag/v1.2.3' );
		$release_provider->method( 'list_releases' )->willReturn(
			array(
				'candidates' => array(
					array(
						'release_identity'      => '366',
						'tag'                   => 'v1.2.3',
						'version'               => '1.2.3',
						'prerelease'            => false,
						'publication_immutable' => true,
						'published_at'          => '2026-08-17T12:00:00Z',
						'details_url'           => 'https://github.com/owner/repository/releases/tag/v1.2.3',
						'expected_asset_names'  => array( 'release.zip' ),
					),
				),
			)
		);
		$release_provider->method( 'resolve_release' )->willReturn(
			array(
				'repository_identity' => 'repository-id',
				'release_identity'    => '366',
				'tag'                 => 'v1.2.3',
				'draft'               => false,
				'prerelease'          => false,
				'details_url'         => 'https://github.com/owner/repository/releases/tag/v1.2.3',
				'commit_identity'     => str_repeat( 'c', 40 ),
				'artifact_filename'   => 'release.zip',
				'artifact_identity'   => '366',
				'artifact_size'       => 24,
				'artifact_sha256'     => str_repeat( 'a', 64 ),
				'assurance_facts'     => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => true,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => true,
					'publication_immutable'         => true,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'download'            => array(
					'url'             => 'https://github.com/owner/repository/releases/download/v1.2.3/release.zip',
					'allowed_origins' => array( 'https://github.com' ),
				),
			)
		);
		$install_calls = 0;
		$bridge        = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $p, string $type, string $l, string $id, string $tag, string $ch, array $context ): array {
				unset( $p, $l, $id, $tag, $ch );
				return array(
					'ok'             => true,
					'code'           => 'release_inspected',
					'value'          => \RAN\Tests\Support\FakeProtocol13ReleaseBridge::inspection_to_facts(
						$context,
						new RepositoryReleaseInspection(
							'366',
							'v1.2.3',
							'1.2.3',
							str_repeat( 'c', 40 ),
							'plugin' === $type ? 'release' : 'release-theme',
							'plugin' === $type ? 'release.php' : 'style.css',
							'v2:' . str_repeat( 'a', 64 )
						)
					),
					'retry_after'    => null,
					'cleanup_status' => 'complete',
				);
			},
			acquire_override: static function () use ( &$install_calls ): array {
				++$install_calls;
				return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'invalid_release' ), 'complete' );
			}
		) )->bridge();
		self::assertInstanceOf( RepositoryProvider::class, $release_provider );
		$facade     = $this->native_prospective_facade( $release_provider, $bridge );
		$secrets    = new PortabilityReadinessSpySecretsFile( true );
		$controller = $this->preview_controller( $secrets, provider: $provider, prospective: $facade );
		$review     = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' );
		$html       = $review->invoke( $controller, $blueprint, array(), array() );
		self::assertSame( 1, preg_match( '/data-portability-release-review="([^"]+)"/', $html, $review_match ) );
		self::assertSame( 1, preg_match( '/data-portability-release-review-nonce="([^"]+)"/', $html, $nonce_match ) );
		if ( ! isset( $review_match[1], $nonce_match[1] ) ) {
			self::fail( 'Expected release review and review nonce attributes.' );
		}
		$review_json    = html_entity_decode( $review_match[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$rendered_nonce = html_entity_decode( $nonce_match[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$release_review = json_decode( $review_json, true );
		self::assertIsArray( $release_review );
		self::assertNotSame( '', $rendered_nonce );
		$review_nonce = $rendered_nonce;
		$file         = $this->blueprint_archive( $blueprint );
		$this->set_uploaded_blueprint( $file );
		$_POST = array(
			'row'                  => '0',
			'review_action'        => 'install',
			'selected_rows'        => array( '0' ),
			'release_review'       => $review_json,
			'release_review_nonce' => $review_nonce,
		);

		try {
			$accepted = $controller->handle_apply();
			self::assertTrue( $accepted['success'] );
			self::assertSame( 'failed', $accepted['data']['status'] );
			self::assertSame( 1, $install_calls, 'The controller-generated nonce must admit its unchanged apply intent.' );

			$changed_artifact = $this->blueprint_archive(
				new PackageBlueprint(
					array(
						new BlueprintPackage( 'plugin', 'release/release.php', 'Changed release', 'gh', 'repository-id', 'owner/repository', '', null, $release ),
						$blueprint->packages[1],
					)
				)
			);
			try {
				foreach ( array(
					'changed artifact'          => static function () use ( $changed_artifact ): void {
						$_FILES['blueprint']['tmp_name'] = $changed_artifact;
						$GLOBALS['ran_booster_repository_admin_uploaded_files'] = array( $changed_artifact );
					},
					'changed row'               => static function (): void {
						$_POST['row'] = '1';
					},
					'changed credential intent' => static function (): void {
						$_POST['target_credentials'] = array( 0 => 'other-profile' );
					},
				) as $label => $change ) {
					$_POST['row'] = '0';
					unset( $_POST['target_credentials'] );
					$this->set_uploaded_blueprint( $file );
					$change();
					$result = $controller->handle_apply();
					self::assertTrue( $result['success'], $label );
					self::assertSame( 'skipped', $result['data']['status'], $label );
					self::assertStringContainsString( 'reviewed release evidence changed or expired', $result['data']['message'], $label );
					self::assertSame( 1, $install_calls, $label . ' must be refused before release installation.' );
				}
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
				unlink( $changed_artifact );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}
	}

	#[DataProvider( 'branch_review_actions' )]
	public function test_controller_generated_branch_review_nonce_admits_its_unchanged_apply_and_refuses_changed_intent( bool $installed ): void {
		$action     = $installed ? 'adopt' : 'install';
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package(), $this->blueprint_package( 'plugin', 'second/second.php' ) ) );
		$secrets    = new PortabilityReadinessSpySecretsFile( true );
		$controller = $this->preview_controller( $secrets, $installed, provider: $provider );
		$html       = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' )->invoke( $controller, $blueprint, array(), array() );
		self::assertIsString( $html );
		self::assertStringContainsString( 'data-portability-action="' . $action . '"', $html );
		self::assertStringNotContainsString( 'data-portability-release-review-nonce', $html );
		$file     = $this->blueprint_archive( $blueprint );
		$variants = array(
			'changed display name' => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Changed', 'gh', 'repository-id', 'owner/repository', 'main', null ), $blueprint->packages[1] ) ) ),
			'changed repository'   => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/other', 'main', null ), $blueprint->packages[1] ) ) ),
			'changed branch'       => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'develop', null ), $blueprint->packages[1] ) ) ),
			'changed subdirectory' => $this->blueprint_archive( new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', 'packages/example' ), $blueprint->packages[1] ) ) ),
		);
		$reviewed = static function () use ( $action, $installed, $html ): array {
			self::assertSame( 1, preg_match( '/<tr data-portability-row="0"[^>]*\sdata-portability-review-nonce="([^"]+)"/', $html, $match ) );
			return array(
				'row'           => '0',
				'review_action' => $action,
				'adopt'         => $installed ? '1' : '0',
				'selected_rows' => array( '0' ),
				'review_nonce'  => html_entity_decode( $match[1] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ),
			);
		};
		$apply    = function ( array $post, ?string $upload = null ) use ( $controller, $file, $secrets, &$provider ): array {
			$this->reset_apply_spies( $secrets, $provider );
			$this->set_uploaded_blueprint( $upload ?? $file );
			$_POST = $post;
			return $controller->handle_apply();
		};

		try {
			foreach ( array( 1, 2 ) as $tick ) {
				$GLOBALS['ran_booster_repository_admin_nonce_result'] = $tick;
				$accepted = $apply( $reviewed() );
				unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
				self::assertTrue( $accepted['success'] );
				self::assertStringNotContainsString( 'reviewed selection changed or expired', $accepted['data']['message'], 'tick ' . $tick );
				self::assertNotSame( array(), $provider->credential_ids, 'The unchanged reviewed selection must reach repository verification on tick ' . $tick . '.' );
			}
			// The real nonce double, not a forced tick, must also admit the unchanged rendered nonce.
			$accepted = $apply( $reviewed() );
			self::assertStringNotContainsString( 'reviewed selection changed or expired', $accepted['data']['message'] );
			self::assertNotSame( array(), $provider->credential_ids );

			$changes = array(
				'missing nonce'           => static function ( array $post ): array {
					unset( $post['review_nonce'] );
					return $post;
				},
				'forged nonce'            => static fn ( array $post ): array => array( 'review_nonce' => 'forged-review-nonce' ) + $post,
				'release nonce field'     => static function ( array $post ): array {
					$post['release_review_nonce'] = $post['review_nonce'];
					unset( $post['review_nonce'] );
					return $post;
				},
				'changed row'             => static fn ( array $post ): array => array( 'row' => '1' ) + $post,
				'changed action'          => static fn ( array $post ): array => array( 'review_action' => 'install' === $post['review_action'] ? 'adopt' : 'install' ) + $post,
				'changed adoption'        => static fn ( array $post ): array => array( 'adopt' => '1' === $post['adopt'] ? '0' : '1' ) + $post,
				'added target credential' => static fn ( array $post ): array => array( 'target_credentials' => array( 0 => 'other-profile' ) ) + $post,
			);
			foreach ( $changes as $label => $change ) {
				$this->assert_review_again( $apply( $change( $reviewed() ) ), $secrets, $provider, $label );
			}
			foreach ( $variants as $label => $variant ) {
				$this->assert_review_again( $apply( $reviewed(), $variant ), $secrets, $provider, $label );
			}
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			foreach ( array( $file, ...array_values( $variants ) ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
				unlink( $path );
			}
		}
	}

	#[DataProvider( 'branch_review_actions' )]
	public function test_branch_review_nonce_binds_the_reviewed_credential_decisions( bool $installed ): void {
		$blueprint = $this->credential_blueprint();
		$secrets   = new PortabilityReadinessSpySecretsFile( true );
		$store     = $this->createStub( \RAN\RepositoryProvider\ProviderCredentialStore::class );
		$store->method( 'credential_material' )->willReturn( array( 'secret' => 'sentinel-portability-token' ) );
		$controller = $this->preview_controller( $secrets, $installed, provider: $provider, provider_credentials: $store );
		$import     = array(
			0 => array(
				'action'    => BlueprintCredentialAction::IMPORT,
				'target_id' => null,
			),
		);
		$html       = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' )->invoke( $controller, $blueprint, $import, array() );
		self::assertIsString( $html );
		$action = $installed ? 'adopt' : 'install';
		self::assertStringContainsString( '<tr data-portability-row="0" data-portability-action="' . $action . '"', $html );
		$file = $this->blueprint_archive( $blueprint, 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$base = array(
			'row'                  => '0',
			'review_action'        => $action,
			'adopt'                => $installed ? '1' : '0',
			'selected_rows'        => array( '0' ),
			'password'             => 'correct-horse-battery-staple',
			'credential_decisions' => array( array( 'action' => 'import' ) ),
			'review_nonce'         => $this->rendered_review_nonce( $html, 0 ),
		);

		try {
			foreach ( array(
				'existing target credential' => array(
					array(
						'action'    => 'target',
						'target_id' => 'saved-profile',
					),
				),
				'no credential'              => array( array( 'action' => 'leave' ) ),
				'no decision'                => array(),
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
			self::assertGreaterThan( 0, $secrets->temporary_credential_uses, 'The unchanged reviewed import must reach the transferred credential.' );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}
	}

	public function test_review_nonces_reject_secret_only_replacement_in_uploaded_blueprint(): void {
		$password    = 'correct-horse-battery-staple';
		$branch_pkg  = $this->blueprint_package();
		$branch_base = new PackageBlueprint(
			array( $branch_pkg ),
			array(
				new BlueprintCredential(
					'gh',
					'Portable token',
					'classic',
					array( 'owner' => '' ),
					'sentinel-portability-token',
					array(
						array(
							'type'       => $branch_pkg->type,
							'identifier' => $branch_pkg->identifier,
						),
					)
				),
			)
		);
		$branch_swap = new PackageBlueprint(
			array( $branch_pkg ),
			array(
				new BlueprintCredential(
					'gh',
					'Portable token',
					'classic',
					array( 'owner' => '' ),
					'replaced-portability-token',
					array(
						array(
							'type'       => $branch_pkg->type,
							'identifier' => $branch_pkg->identifier,
						),
					)
				),
			)
		);
		self::assertSame( $branch_base->artifact_identity(), $branch_swap->artifact_identity() );

		$secrets    = new PortabilityReadinessSpySecretsFile( true );
		$controller = $this->preview_controller( $secrets, false, provider: $provider );
		$import     = array(
			0 => array(
				'action'    => BlueprintCredentialAction::IMPORT,
				'target_id' => null,
			),
		);
		$html       = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' )->invoke( $controller, $branch_base, $import, array() );
		self::assertIsString( $html );

		$branch_file = $this->blueprint_archive( $branch_swap, $password );
		try {
			$this->reset_apply_spies( $secrets, $provider );
			$this->set_uploaded_blueprint( $branch_file );
			$_POST = array(
				'row'                  => '0',
				'review_action'        => 'install',
				'adopt'                => '0',
				'selected_rows'        => array( '0' ),
				'password'             => $password,
				'credential_decisions' => array( array( 'action' => 'import' ) ),
				'review_nonce'         => $this->rendered_review_nonce( $html, 0 ),
			);
			$this->assert_review_again( $controller->handle_apply(), $secrets, $provider, 'branch secret-only replacement' );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $branch_file );
		}

		// Verify release review nonces also refuse a secret-only replacement under the same secret-free artifact_identity().
		$release      = new \RAN\WordPress\ManagedReleaseConfiguration( 'release', 'release.php', 'stable' );
		$release_pkg  = new BlueprintPackage( 'plugin', 'release/release.php', 'Release', 'gh', 'repository-id', 'owner/repository', '', null, $release );
		$release_base = new PackageBlueprint(
			array( $release_pkg ),
			array(
				new BlueprintCredential(
					'gh',
					'Portable token',
					'classic',
					array( 'owner' => '' ),
					'sentinel-portability-token',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'release/release.php',
						),
					)
				),
			)
		);
		$release_swap = new PackageBlueprint(
			array( $release_pkg ),
			array(
				new BlueprintCredential(
					'gh',
					'Portable token',
					'classic',
					array( 'owner' => '' ),
					'replaced-portability-token',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'release/release.php',
						),
					)
				),
			)
		);
		self::assertSame( $release_base->artifact_identity(), $release_swap->artifact_identity() );

		$release_review = array(
			'release_id'   => '366',
			'tag'          => 'v1.2.3',
			'version'      => '1.2.3',
			'channel'      => 'stable',
			'fingerprint'  => 'v2:' . str_repeat( 'a', 64 ),
			'package_root' => 'release',
			'main_file'    => 'release.php',
		);
		$reflection     = new ReflectionClass( PortabilityController::class );
		$release_action = $reflection->getMethod( 'release_review_nonce_action' )->invoke( $controller, $release_base, 0, $release_review, null, $import );
		self::assertIsString( $release_action );
		$release_nonce = \wp_create_nonce( $release_action );
		$release_file  = $this->blueprint_archive( $release_swap, $password );
		try {
			$this->reset_apply_spies( $secrets, $provider );
			$this->set_uploaded_blueprint( $release_file );
			$_POST  = array(
				'row'                  => '0',
				'review_action'        => 'install',
				'selected_rows'        => array( '0' ),
				'password'             => $password,
				'credential_decisions' => array( array( 'action' => 'import' ) ),
				'release_review'       => (string) wp_json_encode( $release_review ),
				'release_review_nonce' => $release_nonce,
			);
			$result = $controller->handle_apply();
			self::assertIsArray( $result );
			self::assertTrue( $result['success'] );
			self::assertSame( 'skipped', $result['data']['status'] );
			self::assertSame( 'The reviewed release evidence changed or expired. Review the Blueprint again.', $result['data']['message'] );
			self::assertSame( 0, $secrets->import_calls );
			self::assertSame( 0, $secrets->temporary_credential_uses );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $release_file );
		}
	}

	/** Forgets the review's own repository verification so each Apply is measured alone. */
	private function reset_apply_spies( PortabilityReadinessSpySecretsFile $secrets, ?TemporaryCredentialProvider $provider ): void {
		self::assertNotNull( $provider );
		$provider->credential_ids           = array();
		$secrets->readiness_checks          = 0;
		$secrets->import_calls              = 0;
		$secrets->temporary_credential_uses = 0;
		$secrets->material_reads            = array();
	}

	/** A refused branch apply asks for a fresh review before any provider, credential, file or management work. */
	private function assert_review_again( mixed $result, PortabilityReadinessSpySecretsFile $secrets, ?TemporaryCredentialProvider $provider, string $label ): void {
		self::assertIsArray( $result, $label );
		self::assertTrue( $result['success'], $label );
		self::assertSame( 'skipped', $result['data']['status'], $label );
		self::assertSame( 'The reviewed selection changed or expired. Review the Blueprint again.', $result['data']['message'], $label );
		self::assertSame( 'none', $result['data']['credential_state'], $label );
		self::assertSame( array(), $provider->credential_ids ?? array(), $label . ' must be refused before repository verification.' );
		self::assertSame( 0, $secrets->readiness_checks, $label );
		self::assertSame( 0, $secrets->import_calls, $label );
		self::assertSame( 0, $secrets->temporary_credential_uses, $label );
		self::assertSame( array(), $secrets->material_reads, $label );
	}

	/** @return iterable<string, array{bool}> */
	public static function branch_review_actions(): iterable {
		yield 'branch install' => array( false );
		yield 'branch adopt' => array( true );
	}

	/** @return iterable<string, array{?string}> */
	public static function invalid_release_review_evidence(): iterable {
		yield 'missing nonce' => array( null );
		yield 'forged nonce' => array( 'forged-release-review-nonce' );
	}

	public function test_selected_row_input_is_bounded_and_strictly_typed(): void {
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'selected_rows' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Snapshot of test-owned request data restored after parser controls.
		$previous = $_POST;
		try {
			$_POST = array();
			self::assertNull( $method->invoke( $this->controller() ) );
			$_POST = array( 'selected_rows' => array( '0', '127' ) );
			self::assertSame( array( 0, 127 ), $method->invoke( $this->controller() ) );
			$refused = 0;
			foreach ( array( array(), array( '128' ), array( '-1' ), array( '01' ), array( 0 ), array( '0' => array() ), '0' ) as $invalid ) {
				$_POST = array( 'selected_rows' => $invalid );
				try {
					$method->invoke( $this->controller() );
					self::fail( 'Invalid row selection was accepted.' );
				} catch ( InvalidArgumentException ) {
					++$refused;
				}
			}
			self::assertSame( 7, $refused );
		} finally {
			$_POST = $previous;
		}
	}

	public function test_saved_credential_choices_consume_the_real_provider_projection(): void {
		$profiles = array(
			array(
				'id'            => 'saved_one',
				'label'         => 'Saved <one>',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'configuration-canary' ),
				'source'        => 'file',
				'configured'    => true,
			),
			array(
				'id'            => 'constant_two',
				'label'         => 'Constant profile',
				'kind'          => 'api-key',
				'configuration' => array(),
				'source'        => 'constant',
				'configured'    => true,
			),
		);
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( $profiles );
		$secrets->expects( self::never() )->method( 'credential_material' );
		$settings   = new ProviderSettingsPresenter(
			new ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'fixture' ) ) ),
			$secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(),
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);
		$reflection = new ReflectionClass( PortabilityController::class );
		$controller = $this->controller();
		$reflection->getProperty( 'provider_settings' )->setValue( $controller, $settings );
		$reflection->getProperty( 'links' )->setValue( $controller, null );
		$choices = $reflection->getMethod( 'credential_choices' );
		self::assertSame( array( 'saved_one' ), array_column( $choices->invoke( $controller, 'fixture', $settings->build_package_list() ), 'id' ) );
		self::assertSame( array(), $choices->invoke( $controller, 'other-provider', $settings->build_package_list() ) );

		$package   = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'fixture', 'source-id', 'owner/example', 'main', null );
		$blueprint = new PackageBlueprint(
			array( $package ),
			array(
				new BlueprintCredential(
					'fixture',
					'Imported',
					'api-key',
					array(),
					'synthetic-secret-canary',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'example/example.php',
						),
					)
				),
			)
		);
		$rows      = $reflection->getMethod( 'credential_rows' )->invoke(
			$controller,
			$blueprint,
			array(
				array(
					'action'    => BlueprintCredentialAction::TARGET,
					'target_id' => 'saved_one',
				),
			),
			array()
		);
		self::assertSame( array( 'saved_one' ), array_column( $rows[0]['target_choices'], 'id' ) );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials', $rows[0]['settings_url'] );
		$unregistered = new \RAN\Admin\ProviderTabLinks( static fn (): \RAN\Admin\AdminTabRegistry => new \RAN\Admin\AdminTabRegistry( new ProviderRegistry() ) );
		$second       = $this->controller();
		$reflection->getProperty( 'provider_settings' )->setValue( $second, $settings );
		$reflection->getProperty( 'links' )->setValue( $second, $unregistered );
		$fallback = $reflection->getMethod( 'credential_rows' )->invoke( $second, $blueprint, array(), array() );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $fallback[0]['settings_url'] );
		$package_item  = new \RAN\Portability\BlueprintPlanItem( $package, \RAN\Portability\TargetPackageAction::INSTALL, \RAN\Portability\TargetPackageReason::NONE );
		$provider_list = null;
		$row_arguments = array( $package_item, null, 'saved_one', false, &$provider_list );
		$row           = $reflection->getMethod( 'row' )->invokeArgs( $second, $row_arguments );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $row['credential']['settings_url'] );
		$html = $reflection->getMethod( 'render_review' )->invoke( $controller, array(), $rows );
		self::assertStringContainsString( 'value="saved_one" selected=', $html );
		self::assertStringContainsString( 'Saved &lt;one&gt;', $html );
		foreach ( array( 'constant_two', 'configuration-canary', 'synthetic-secret-canary', 'No saved credentials are available' ) as $excluded ) {
			self::assertStringNotContainsString( $excluded, $html );
		}
	}

	public function test_preview_credential_settings_urls_use_network_admin_url_on_multisite_and_admin_url_on_single_site(): void {
		$profiles = array(
			'saved_one' => array(
				'id'            => 'saved_one',
				'label'         => 'Saved credential',
				'kind'          => 'pat',
				'configuration' => array(),
				'source'        => 'file',
				'configured'    => true,
			),
		);
		$secrets  = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( $profiles );
		$secrets->method( 'credential_material' )->willReturn(
			array(
				'id'       => 'saved_one',
				'provider' => 'gh',
				'kind'     => 'pat',
				'secret'   => 'sentinel-portability-token',
			)
		);
		$provider_store = $this->createStub( \RAN\RepositoryProvider\ProviderCredentialStore::class );
		$provider_store->method( 'credential_material' )->willReturn(
			array(
				'kind'   => 'pat',
				'secret' => 'sentinel-portability-token',
			)
		);
		$provider = new TemporaryCredentialProvider( $provider_store, 404, 'repository-id', true );
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$settings = new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(),
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( false );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes      = $this->createStub( ThemeRepository::class );
		$lock        = $this->createStub( WordPressUpdaterLock::class );
		$operations  = new PackageOperationService(
			$plugins,
			$themes,
			$this->createStub( \RAN\Deployment\DeploymentCoordinator::class ),
			new \RAN\PackageRemoval\PackageRemovalService(
				$plugins,
				$themes,
				$this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ),
				null,
				$lock
			),
			$lock
		);
		$application = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			$operations,
			$secrets
		);
		$controller  = new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			$application,
			$settings
		);
		$blueprint   = new PackageBlueprint(
			array(
				$this->blueprint_package( 'plugin', 'selected/selected.php', 'gh' ),
				$this->blueprint_package( 'plugin', 'imported/imported.php', 'gh' ),
			),
			array(
				new BlueprintCredential(
					'gh',
					'Imported',
					'pat',
					array(),
					'sentinel-portability-token',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'imported/imported.php',
						),
					)
				),
			)
		);
		$password    = 'correct-horse-battery-staple';
		$file        = $this->blueprint_archive( $blueprint, $password );
		$this->set_uploaded_blueprint( $file );
		$_POST['password']           = $password;
		$_POST['target_credentials'] = array( '0' => 'saved_one' );

		try {
			foreach ( array(
				false => array(
					'expected'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials',
					'unexpected' => 'https://example.test/wp-admin/network/admin.php',
				),
				true  => array(
					'expected'   => 'https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials',
					'unexpected' => 'https://example.test/wp-admin/admin.php',
				),
			) as $is_multisite => $urls ) {
				$GLOBALS['ran_booster_package_view_multisite'] = (bool) $is_multisite;
				$result                                        = $controller->handle_preview();
				self::assertTrue( $result['success'] );
				self::assertSame( 2, substr_count( $result['data']['html'], 'href="' . $urls['expected'] . '"' ) );
				self::assertStringNotContainsString( 'href="' . $urls['unexpected'], $result['data']['html'] );
			}
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}
	}


	public function test_review_reuses_display_choices_across_rows_and_refreshes_on_the_next_review(): void {
		$profiles        = array(
			array(
				'id'            => 'saved',
				'label'         => 'Saved',
				'kind'          => 'api-key',
				'configuration' => array(),
				'source'        => 'file',
				'configured'    => true,
			),
			array(
				'id'            => 'constant',
				'label'         => 'Constant',
				'kind'          => 'api-key',
				'configuration' => array(),
				'source'        => 'constant',
				'configured'    => true,
			),
		);
		$reads           = array();
		$display_secrets = $this->createMock( SecretsFile::class );
		$display_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( string $provider ) use ( &$profiles, &$reads ): array {
				$reads[] = $provider;
				return array_map( static fn ( array $profile ): array => array_replace( $profile, array( 'id' => $provider . '-' . $profile['id'] ) ), $profiles );
			}
		);
		$display_secrets->expects( self::never() )->method( 'credential_material' );
		$provider_store = $this->createStub( \RAN\RepositoryProvider\ProviderCredentialStore::class );
		$provider_store->method( 'credential_material' )->willReturn( array( 'kind' => 'api-key' ) );
		$registry = new ProviderRegistry(
			array(
				new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'fixture', $provider_store ),
				new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'second', $provider_store ),
			)
		);
		$settings = new ProviderSettingsPresenter(
			$registry,
			$display_secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(),
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( false );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes            = $this->createStub( ThemeRepository::class );
		$authority_secrets = $this->createStub( SecretsFile::class );
		$authority_secrets->method( 'credential_material' )->willReturnCallback(
			static fn ( \RAN\RepositoryProvider\ProviderCode|string $provider, string $id ): array => array(
				'id'       => $id,
				'provider' => (string) $provider,
				'kind'     => 'api-key',
				'secret'   => 'synthetic-preview-material',
			)
		);
		$authority_reads = 0;
		$authority_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( string $provider ) use ( &$profiles, &$authority_reads ): array {
				++$authority_reads;
				return array_column( array_map( static fn ( array $profile ): array => array_replace( $profile, array( 'id' => $provider . '-' . $profile['id'] ) ), $profiles ), null, 'id' );
			}
		);
		$application = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $authority_secrets ),
			( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
			$authority_secrets
		);
		$controller  = new PortabilityController( ( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(), new BlueprintArchive(), $application, $settings );
		$packages    = array();
		$selected    = array();
		for ( $index = 0; $index < 128; ++$index ) {
			$provider           = 0 === $index % 2 ? 'fixture' : 'second';
			$packages[]         = new BlueprintPackage( 'plugin', 'example-' . $index . '/plugin.php', 'Example', $provider, 'fixture:owner/example', 'owner/example', 'main', null );
			$selected[ $index ] = $provider . '-saved';
		}
		$blueprint = new PackageBlueprint(
			$packages,
			array(
				new BlueprintCredential(
					'second',
					'Imported',
					'api-key',
					array(),
					'synthetic-secret',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'example-127/plugin.php',
						),
					)
				),
			)
		);
		$review    = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' );
		$html      = $review->invoke( $controller, $blueprint, array(), $selected );
		self::assertSame( array( 'fixture', 'second' ), $reads );
		self::assertSame( 127, $authority_reads, 'Display reuse must not collapse per-row authority checks.' );
		self::assertSame( 127, substr_count( $html, 'data-portability-action="install"' ) );
		self::assertSame( 64, substr_count( $html, '<option value="fixture-saved" selected="selected">Saved</option>' ) );
		self::assertSame( 63, substr_count( $html, '<option value="second-saved" selected="selected">Saved</option>' ) );
		self::assertStringContainsString( 'value="second-saved"', $html );
		self::assertStringNotContainsString( 'fixture-constant', $html );
		self::assertStringNotContainsString( 'second-constant', $html );
		$profiles = array();
		$html     = $review->invoke( $controller, $blueprint, array(), $selected );
		self::assertSame( array( 'fixture', 'second', 'fixture', 'second' ), $reads );
		self::assertSame( 254, $authority_reads );
		self::assertSame( 127, substr_count( $html, 'Previously selected credential is unavailable.' ) );
		self::assertStringContainsString( 'No saved credentials are available', $html );
		$reads = array();
		$review->invoke( $controller, new PackageBlueprint( $packages ), array(), array() );
		self::assertSame( array(), $reads, 'A review without credential pickers must not build display choices.' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$_FILES = array();
		$_POST  = array();
		unset( $GLOBALS['ran_booster_repository_admin_allowed'] );
		unset( $GLOBALS['ran_booster_repository_admin_nonce_valid'] );
		unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		unset( $GLOBALS['ran_booster_repository_admin_uploaded_files'] );
		unset( $GLOBALS['ran_booster_repository_admin_file_read'] );
		unset( $GLOBALS['ran_booster_repository_admin_temporary_files'] );
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		unset( $GLOBALS['ran_booster_activity_options'] );
		$this->export_activity = null;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_FILES = array();
		$_POST  = array();
		unset( $GLOBALS['ran_booster_repository_admin_allowed'] );
		unset( $GLOBALS['ran_booster_repository_admin_nonce_valid'] );
		unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		unset( $GLOBALS['ran_booster_repository_admin_uploaded_files'] );
		unset( $GLOBALS['ran_booster_repository_admin_file_read'] );
		unset( $GLOBALS['ran_booster_repository_admin_temporary_files'] );
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		unset( $GLOBALS['ran_booster_activity_options'] );
		$this->export_activity = null;
		// An export discards listeners' output for the rest of its request; each test is its own request.
		( new \ReflectionProperty( \RAN\Activity\ActivityStore::class, 'discarding' ) )->setValue( null, false );

		parent::tearDown();
	}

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
	public function test_preview_and_apply_refuse_unauthorised_invalid_nonce_and_missing_upload_requests(
		string $handler,
		bool $allowed,
		bool $nonce_valid,
		bool $with_unreadable_upload,
		int $expected_status,
		string $expected_message
	): void {
		$GLOBALS['ran_booster_repository_admin_allowed']     = $allowed;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = $nonce_valid;
		if ( $with_unreadable_upload ) {
			$this->set_uploaded_blueprint( '/not-readable' );
		}

		$result = 'handle_preview' === $handler ? $this->controller()->handle_preview() : $this->controller()->handle_apply();

		self::assertFalse( $result['success'] );
		self::assertSame( $expected_status, $result['status'] );
		self::assertSame( $expected_message, $result['data']['message'] );
	}

	public function test_preview_accepts_areal_uploaded_blueprint_archive(): void {
		$file = $this->blueprint_archive( new PackageBlueprint( array( $this->blueprint_package() ) ) );
		$this->set_uploaded_blueprint( $file );

		try {
			$result = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_preview();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
		self::assertStringContainsString( 'data-portability-row="0"', $result['data']['html'] );
		self::assertStringContainsString( 'data-portability-action="install"', $result['data']['html'] );
	}

	public function test_native_no_js_preview_returns_html_review_locals_for_valid_upload_and_escaped_error_for_missing_upload(): void {
		$original_method           = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['action']           = PortabilityController::PREVIEW_ACTION;

		try {
			// 1. Missing/empty upload returns HTML error local (never raw JSON).
			$missing = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_native_request();
			self::assertSame(
				array( 'portability_native_preview_error' => 'Choose a valid Blueprint ZIP.' ),
				$missing
			);

			// 2. Valid Blueprint upload returns rendered HTML review + row metadata (never raw JSON).
			$file = $this->blueprint_archive( new PackageBlueprint( array( $this->blueprint_package() ) ) );
			$this->set_uploaded_blueprint( $file );
			try {
				$reviewed = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_native_request();
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
				unlink( $file );
			}

			self::assertArrayHasKey( 'portability_native_review_html', $reviewed );
			self::assertArrayHasKey( 'portability_native_review_rows', $reviewed );
			self::assertSame( 'Blueprint reviewed.', $reviewed['portability_native_preview_message'] ?? null );
			self::assertIsString( $reviewed['portability_native_review_html'] );
			self::assertStringContainsString( 'data-portability-row="0"', $reviewed['portability_native_review_html'] );
			self::assertStringContainsString( 'name="selected_rows[]" data-portability-select value="0" checked', $reviewed['portability_native_review_html'] );
			self::assertIsArray( $reviewed['portability_native_review_rows'] );
			self::assertCount( 1, $reviewed['portability_native_review_rows'] );
			self::assertSame( 'install', $reviewed['portability_native_review_rows'][0]['action'] ?? null );
			self::assertIsString( $reviewed['portability_native_review_rows'][0]['review_nonce'] ?? null );

			// 3. Invalid native Apply without Blueprint file returns HTML apply error (never raw JSON).
			$_FILES          = array();
			$_POST['action'] = PortabilityController::APPLY_ACTION;
			$apply_missing   = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) )->handle_native_request();
			self::assertSame(
				array( 'portability_native_apply_error' => 'Choose the same Blueprint ZIP to apply the selected changes.' ),
				$apply_missing
			);
		} finally {
			if ( null === $original_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_method;
			}
		}
	}

	public function test_native_no_js_encrypted_mixed_blueprint_supports_update_review_credential_recovery_saved_credential_and_public_lookup(): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$password        = 'correct-horse-battery-staple';
		$public_package  = new BlueprintPackage( 'plugin', 'alpha/alpha.php', 'Public Plugin', 'gh', 'repo-public', 'owner/public', 'main', null );
		$managed_package = new BlueprintPackage( 'plugin', 'zeta/zeta.php', 'Managed Plugin', 'gh', 'repo-managed', 'owner/managed', 'main', null );
		$credential      = new BlueprintCredential(
			'gh',
			'Mixed PAT',
			'classic',
			array( 'owner' => '' ),
			'ghp_' . str_repeat( 'b', 36 ),
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'zeta/zeta.php',
				),
			),
			true
		);
		$blueprint       = new PackageBlueprint( array( $public_package, $managed_package ), array( $credential ) );
		$file            = $this->blueprint_archive( $blueprint, $password );

		$secrets = new class() extends SecretsFile {
			public int $import_calls = 0;

			public function __construct() {
				parent::__construct( null, array(), new ProviderSecretPolicyCatalog() );
			}

			public function assert_managed_storage_ready(): void {
			}

			public function credential_profiles( ProviderCode|string $provider ): array {
				return 'gh' === (string) $provider
					? array(
						'saved-profile' => array(
							'id'            => 'saved-profile',
							'provider'      => 'gh',
							'label'         => 'Saved profile',
							'kind'          => 'classic',
							'configuration' => array(),
							'source'        => 'file',
							'immutable'     => false,
							'configured'    => true,
							'self_destruct' => false,
							'destroy_on'    => null,
						),
					)
					: array();
			}

			public function has_available_credential( ProviderCode|string $provider, ?string $id = null ): bool {
				return 'gh' === (string) $provider && 'saved-profile' === $id;
			}

			/** @return array<string, mixed>|null */
			public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
				if ( 'gh' === (string) $provider && 'saved-profile' === $id ) {
					return array(
						'id'            => 'saved-profile',
						'provider'      => 'gh',
						'kind'          => 'classic',
						'configuration' => array(),
						'secret'        => 'ghp_' . str_repeat( 'c', 36 ),
					);
				}
				return parent::credential_material( $provider, $id );
			}

			/** @return list<string> */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- Fixture keeps the production SecretsFile contract and only counts imported credentials.
			public function import_credentials_if_absent( #[\SensitiveParameter] PackageBlueprint $blueprint, #[\SensitiveParameter] BlueprintCredential ...$credentials ): array {
				++$this->import_calls;

				return array_fill( 0, count( $credentials ), 'imported-profile-id' );
			}
		};
		$lookups = new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore();
		$managed = Plugin::from_wp_array(
			'zeta/zeta.php',
			array(
				'Name'        => 'Managed Plugin',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Managed Plugin',
				'AuthorName'  => '',
			)
		);
		$managed->set_repository( new ManagedRepository( 'gh', 'owner/managed', 'repo-managed', 'main', true, null ) );
		$managed->set_deployment_policy( DeploymentPolicy::DISABLED );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback(
			static fn ( string $id ): bool => in_array( $id, array( 'alpha/alpha.php', 'zeta/zeta.php' ), true )
		);
		$plugins->method( 'has_management_record' )->willReturnCallback(
			static fn ( string $id ): bool => 'zeta/zeta.php' === $id
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static fn ( string $id ): ?Plugin => 'zeta/zeta.php' === $id ? $managed : null
		);
		$themes   = $this->createStub( ThemeRepository::class );
		$policy   = ( new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 0, 'repo-public' ) )->get_credential_policy();
		$provider = new class( $policy ) implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private readonly \RAN\RepositoryProvider\ProviderCredentialPolicy $policy ) {
			}

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata(
					ProviderCode::parse( 'gh' ),
					'GitHub',
					'https://example.test/',
					'Owner',
					new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata(
						array(
							new \RAN\RepositoryProvider\Admin\CredentialKindMetadata(
								'classic',
								'Classic personal access token',
								'Classic',
								'',
								array()
							),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): \RAN\RepositoryProvider\ProviderCredentialPolicy {
				return $this->policy;
			}

			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the production browse contract.
			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				return new \RAN\RepositoryProvider\RepositoryBrowseResult( array() );
			}

			public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
				$repo_id = 'owner/public' === $request->locator ? 'repo-public' : 'repo-managed';
				return new \RAN\RepositoryProvider\RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					$request->locator,
					'example',
					$repo_id,
					'owner/managed' === $request->locator,
					'main',
					$request->credential_id
				);
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the production provider contract.
			public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
				throw new RuntimeException( 'Archive preparation is not used by this test.' );
			}
		};
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );

		$provider_settings = new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			$lookups,
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);

		$controller = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
				$secrets,
				providers: $registry,
				public_lookup_profiles: $lookups
			),
			$provider_settings
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_uploaded_blueprint( $file );

		try {
			// 1. Initial native Preview with encrypted Blueprint + empty untouched target_id select.
			$_POST   = array(
				'action'   => PortabilityController::PREVIEW_ACTION,
				'nonce'    => 'preview-nonce',
				'password' => $password,
			);
			$initial = $controller->handle_native_request();
			self::assertSame( 'Blueprint reviewed.', $initial['portability_native_preview_message'] ?? null );
			self::assertSame( array( 0 => '' ), $initial['portability_native_review_lookups'] ?? null );
			self::assertStringContainsString( '<label class="ran-booster-portability__toolbar-select" hidden>', (string) ( $initial['portability_native_review_html'] ?? '' ) );
			self::assertSame( 1, preg_match( '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/', (string) ( $initial['portability_native_review_html'] ?? '' ), $initial_lookup_nonce_match ) );
			$initial_lookup_nonce = $initial_lookup_nonce_match[1] ?? '';
			$initial_rows         = is_array( $initial['portability_native_review_rows'] ?? null ) ? $initial['portability_native_review_rows'] : array();
			$initial_nonce        = $initial_rows[0]['review_nonce'] ?? '';
			self::assertIsString( $initial_nonce );
			self::assertSame( 'adopt', $initial_rows[0]['action'] ?? null );
			self::assertSame( 'managed', $initial_rows[1]['action'] ?? null );
			self::assertArrayNotHasKey( 'credential_recovery', $initial_rows[1] ?? array() );

			// 2. Native Update review via preview_nonce: choose "Import this credential" (with enabled select submitting empty target_id) + public lookup target, and uncheck Row 0.
			$_POST   = array(
				'action'                  => PortabilityController::PREVIEW_ACTION,
				'preview_nonce'           => 'preview-nonce',
				'nonce'                   => 'apply-nonce',
				'password'                => $password,
				'selected_rows_submitted' => '1',
				'selected_rows'           => array( '1' ),
				'credential_decisions'    => array(
					0 => array(
						'action'    => 'import',
						'target_id' => '',
					),
				),
				'lookup_decisions'        => array(
					0 => array(
						'action'       => 'target',
						'target_id'    => 'saved-profile',
						'expected'     => '',
						'review_nonce' => $initial_lookup_nonce,
					),
				),
			);
			$updated = $controller->handle_native_request();
			self::assertSame( 'Blueprint reviewed.', $updated['portability_native_preview_message'] ?? null );
			$updated_rows = is_array( $updated['portability_native_review_rows'] ?? null ) ? $updated['portability_native_review_rows'] : array();
			$updated_html = (string) ( $updated['portability_native_review_html'] ?? '' );
			self::assertNotSame( $initial_nonce, $updated_rows[0]['review_nonce'] ?? '' );
			self::assertTrue( (bool) ( $updated_rows[1]['credential_recovery'] ?? false ) );
			self::assertIsString( $updated_rows[1]['review_nonce'] ?? null );
			self::assertSame( 1, preg_match( '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/', $updated_html, $updated_lookup_nonce_match ) );
			$updated_lookup_nonce = $updated_lookup_nonce_match[1] ?? '';
			self::assertNotSame( '', $updated_lookup_nonce );
			self::assertNotSame( $initial_lookup_nonce, $updated_lookup_nonce );
			self::assertStringContainsString( 'name="lookup_decisions[0][action]" value="target" data-portability-lookup-action checked', $updated_html );
			self::assertStringContainsString( 'value="saved-profile" selected', $updated_html );
			// Submitted selected_rows[]=1 is preserved: Row 0 unchecked, Row 1 checked.
			self::assertStringContainsString( 'name="selected_rows[]" data-portability-select value="0">', $updated_html );
			self::assertStringContainsString( 'name="selected_rows[]" data-portability-select value="1" checked', $updated_html );
			self::assertStringContainsString( '<span data-portability-selected-count>1 selected</span>', $updated_html );

			// 2b. Native Update review with selected_rows_submitted=1 and NO selected_rows[] keeps all actionable rows unchecked.
			$_POST             = array(
				'action'                  => PortabilityController::PREVIEW_ACTION,
				'preview_nonce'           => 'preview-nonce',
				'nonce'                   => 'apply-nonce',
				'password'                => $password,
				'selected_rows_submitted' => '1',
				'credential_decisions'    => array(
					0 => array(
						'action'    => 'import',
						'target_id' => '',
					),
				),
				'lookup_decisions'        => array(
					0 => array(
						'action'       => 'target',
						'target_id'    => 'saved-profile',
						'expected'     => '',
						'review_nonce' => $updated_lookup_nonce,
					),
				),
			);
			$all_unchecked     = $controller->handle_native_request();
			$all_unchecked_htm = (string) ( $all_unchecked['portability_native_review_html'] ?? '' );
			self::assertSame( 'Blueprint reviewed.', $all_unchecked['portability_native_preview_message'] ?? null );
			self::assertStringContainsString( 'name="selected_rows[]" data-portability-select value="0">', $all_unchecked_htm );
			self::assertStringContainsString( 'name="selected_rows[]" data-portability-select value="1">', $all_unchecked_htm );
			self::assertStringContainsString( '<span data-portability-selected-count>0 selected</span>', $all_unchecked_htm );

			// 3. Native Update review also accepts "Use a saved credential" submitted directly from the enabled <select>.
			$_POST            = array(
				'action'               => PortabilityController::PREVIEW_ACTION,
				'preview_nonce'        => 'preview-nonce',
				'password'             => $password,
				'credential_decisions' => array(
					0 => array(
						'action'    => 'target',
						'target_id' => 'saved-profile',
					),
				),
				'lookup_decisions'     => array(
					0 => array(
						'action'    => 'leave',
						'target_id' => '',
						'expected'  => '',
					),
				),
			);
			$saved_cred_check = $controller->handle_native_request();
			self::assertSame( 'Blueprint reviewed.', $saved_cred_check['portability_native_preview_message'] ?? null );
			self::assertArrayNotHasKey( 'portability_native_preview_error', $saved_cred_check );

			// 4. Native Apply with stale Step 1 nonce after changing credential decision is rejected cleanly (PT-019).
			$_POST      = array(
				'action'               => PortabilityController::APPLY_ACTION,
				'nonce'                => 'apply-nonce',
				'password'             => $password,
				'selected_rows'        => array( '0' ),
				'row_actions'          => array( 0 => 'adopt' ),
				'row_review_nonces'    => array( 0 => $initial_nonce ),
				'credential_decisions' => array(
					0 => array(
						'action'    => 'import',
						'target_id' => '',
					),
				),
			);
			$stale_resp = $controller->handle_native_request();
			self::assertSame( 'skipped', $stale_resp['portability_native_apply_results'][0]['status'] ?? null );

			// 4b. Native Apply refuses switched Blueprint ZIP for BOTH package rows AND public lookup with zero credential writes.
			$replacement_credential = new BlueprintCredential(
				'gh',
				'Replacement PAT',
				'classic',
				array( 'owner' => '' ),
				'ghp_' . str_repeat( 'z', 36 ),
				array(
					array(
						'type'       => 'plugin',
						'identifier' => 'zeta/zeta.php',
					),
				),
				true
			);
			$replacement_file       = $this->blueprint_archive( new PackageBlueprint( array( $public_package, $managed_package ), array( $replacement_credential ) ), $password );
			$this->set_uploaded_blueprint( $replacement_file );
			try {
				$_POST         = array(
					'action'               => PortabilityController::APPLY_ACTION,
					'nonce'                => 'apply-nonce',
					'password'             => $password,
					'selected_rows'        => array( '1' ),
					'row_actions'          => array(
						0 => 'adopt',
						1 => 'managed',
					),
					'row_review_nonces'    => array(
						0 => $updated_rows[0]['review_nonce'],
						1 => $updated_rows[1]['review_nonce'],
					),
					'credential_decisions' => array(
						0 => array(
							'action'    => 'import',
							'target_id' => '',
						),
					),
					'lookup_decisions'     => array(
						0 => array(
							'action'       => 'target',
							'target_id'    => 'saved-profile',
							'expected'     => '',
							'review_nonce' => $updated_lookup_nonce,
						),
					),
				);
				$switched_resp = $controller->handle_native_request();
				$switched_rows = is_array( $switched_resp['portability_native_apply_results'] ?? null ) ? $switched_resp['portability_native_apply_results'] : array();
				self::assertCount( 2, $switched_rows );
				self::assertSame( 'skipped', $switched_rows[0]['status'] ?? null );
				self::assertSame( 'skipped', $switched_rows[1]['status'] ?? null );
				self::assertSame( 0, $secrets->import_calls );
				self::assertNull( $lookups->get( 'gh' ) );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary archive is outside WordPress media handling.
				unlink( $replacement_file );
				$this->set_uploaded_blueprint( $file );
			}

			// 4c. Native Apply also refuses a lookup choice tampered after review or missing review_nonce with zero writes.
			foreach ( array(
				array(
					'action'       => 'import',
					'target_id'    => '',
					'expected'     => '',
					'review_nonce' => $updated_lookup_nonce,
				),
				array(
					'action'    => 'target',
					'target_id' => 'saved-profile',
					'expected'  => '',
				),
			) as $tampered_lookup ) {
				$_POST            = array(
					'action'           => PortabilityController::APPLY_ACTION,
					'nonce'            => 'apply-nonce',
					'password'         => $password,
					'lookup_decisions' => array( 0 => $tampered_lookup ),
				);
				$tampered_choice  = $controller->handle_native_request();
				$tampered_results = is_array( $tampered_choice['portability_native_apply_results'] ?? null ) ? $tampered_choice['portability_native_apply_results'] : array();
				self::assertCount( 1, $tampered_results );
				self::assertSame( 'skipped', $tampered_results[0]['status'] ?? null );
				self::assertSame( 0, $secrets->import_calls );
				self::assertNull( $lookups->get( 'gh' ) );
			}

			// 5. Native Apply with Step 2 fresh nonces, selecting ONLY Row 1 (Row 0 unchecked) + public lookup target.
			$_POST   = array(
				'action'               => PortabilityController::APPLY_ACTION,
				'nonce'                => 'apply-nonce',
				'password'             => $password,
				'selected_rows'        => array( '1' ),
				'row_actions'          => array(
					0 => 'adopt',
					1 => 'managed',
				),
				'row_review_nonces'    => array(
					0 => $updated_rows[0]['review_nonce'],
					1 => $updated_rows[1]['review_nonce'],
				),
				'credential_decisions' => array(
					0 => array(
						'action'    => 'import',
						'target_id' => '',
					),
				),
				'lookup_decisions'     => array(
					0 => array(
						'action'       => 'target',
						'target_id'    => 'saved-profile',
						'expected'     => '',
						'review_nonce' => $updated_lookup_nonce,
					),
				),
			);
			$applied = $controller->handle_native_request();
			$results = is_array( $applied['portability_native_apply_results'] ?? null ) ? $applied['portability_native_apply_results'] : array();
			self::assertCount( 2, $results );
			// Exact user selection honored: only Row 1 (credential_available) and Lookup 0 (lookup_set), NOT Row 0.
			self::assertSame( 'Managed Plugin (zeta/zeta.php)', $results[0]['label'] ?? null );
			self::assertSame( 'credential_available', $results[0]['status'] ?? null );
			self::assertSame( 'Public repository lookup “Mixed PAT”', $results[1]['label'] ?? null );
			self::assertSame( 'lookup_set', $results[1]['status'] ?? null );
			self::assertSame( 'saved-profile', $lookups->get( 'gh' ) );
			self::assertSame( 1, $secrets->import_calls );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary archive is outside WordPress media handling.
			unlink( $file );
			if ( null === $original_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_method;
			}
		}
	}

	public function test_native_no_js_apply_refuses_mixed_submission_with_unreviewed_lookup_or_row_before_any_writes(): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$password        = 'correct-horse-battery-staple';
		$public_package  = new BlueprintPackage( 'plugin', 'alpha/alpha.php', 'Public Plugin', 'gh', 'repo-public', 'owner/public', 'main', null );
		$managed_package = new BlueprintPackage( 'plugin', 'zeta/zeta.php', 'Managed Plugin', 'gh', 'repo-managed', 'owner/managed', 'main', null );
		$credential      = new BlueprintCredential(
			'gh',
			'Mixed PAT',
			'classic',
			array( 'owner' => '' ),
			'ghp_' . str_repeat( 'b', 36 ),
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'zeta/zeta.php',
				),
			),
			true
		);
		$file            = $this->blueprint_archive( new PackageBlueprint( array( $public_package, $managed_package ), array( $credential ) ), $password );

		$secrets = new class() extends SecretsFile {
			public int $import_calls = 0;

			public function __construct() {
				parent::__construct( null, array(), new ProviderSecretPolicyCatalog() );
			}

			public function assert_managed_storage_ready(): void {
			}

			public function credential_profiles( ProviderCode|string $provider ): array {
				return 'gh' === (string) $provider
					? array(
						'saved-profile' => array(
							'id'            => 'saved-profile',
							'provider'      => 'gh',
							'label'         => 'Saved profile',
							'kind'          => 'classic',
							'configuration' => array(),
							'source'        => 'file',
							'immutable'     => false,
							'configured'    => true,
							'self_destruct' => false,
							'destroy_on'    => null,
						),
					)
					: array();
			}

			public function has_available_credential( ProviderCode|string $provider, ?string $id = null ): bool {
				return 'gh' === (string) $provider && 'saved-profile' === $id;
			}

			/** @return list<string> */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- Fixture keeps the production SecretsFile contract and only counts imported credentials.
			public function import_credentials_if_absent( #[\SensitiveParameter] PackageBlueprint $blueprint, #[\SensitiveParameter] BlueprintCredential ...$credentials ): array {
				++$this->import_calls;

				return array_fill( 0, count( $credentials ), 'imported-profile-id' );
			}
		};
		$lookups = new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore();
		$managed = Plugin::from_wp_array(
			'zeta/zeta.php',
			array(
				'Name'        => 'Managed Plugin',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Managed Plugin',
				'AuthorName'  => '',
			)
		);
		$managed->set_repository( new ManagedRepository( 'gh', 'owner/managed', 'repo-managed', 'main', true, null ) );
		$managed->set_deployment_policy( DeploymentPolicy::DISABLED );

		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback(
			static fn ( string $id ): bool => in_array( $id, array( 'alpha/alpha.php', 'zeta/zeta.php' ), true )
		);
		$plugins->method( 'has_management_record' )->willReturnCallback(
			static fn ( string $id ): bool => 'zeta/zeta.php' === $id
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static fn ( string $id ): ?Plugin => 'zeta/zeta.php' === $id ? $managed : null
		);
		$plugins->expects( self::never() )->method( 'adopt' );
		$plugins->expects( self::never() )->method( 'adopt_release' );
		$plugins->expects( self::never() )->method( 'edit_plugin' );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::never() )->method( 'adopt' );
		$coordinator = $this->createMock( \RAN\Deployment\DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$operations = new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			( new ReflectionClass( \RAN\PackageRemoval\PackageRemovalService::class ) )->newInstanceWithoutConstructor(),
			$this->createStub( WordPressUpdaterLock::class ),
			new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) )
		);

		$policy   = ( new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 0, 'repo-public' ) )->get_credential_policy();
		$provider = new class( $policy ) implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private readonly \RAN\RepositoryProvider\ProviderCredentialPolicy $policy ) {
			}

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata(
					ProviderCode::parse( 'gh' ),
					'GitHub',
					'https://example.test/',
					'Owner',
					new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata(
						array(
							new \RAN\RepositoryProvider\Admin\CredentialKindMetadata(
								'classic',
								'Classic personal access token',
								'Classic',
								'',
								array()
							),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): \RAN\RepositoryProvider\ProviderCredentialPolicy {
				return $this->policy;
			}

			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the production browse contract.
			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				return new \RAN\RepositoryProvider\RepositoryBrowseResult( array() );
			}

			public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
				$repo_id = 'owner/public' === $request->locator ? 'repo-public' : 'repo-managed';
				return new \RAN\RepositoryProvider\RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					$request->locator,
					'example',
					$repo_id,
					'owner/managed' === $request->locator,
					'main',
					$request->credential_id
				);
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the production provider contract.
			public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
				throw new RuntimeException( 'Archive preparation is not used by this test.' );
			}
		};
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );

		$controller = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				$operations,
				$secrets,
				providers: $registry,
				public_lookup_profiles: $lookups
			),
			new ProviderSettingsPresenter(
				$registry,
				$secrets,
				new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				$lookups,
				new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
			)
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_uploaded_blueprint( $file );

		try {
			// Review with credential import (Row 1 recovery) + adoptable Row 0 + public lookup target on the SAME ZIP.
			$_POST       = array(
				'action'                  => PortabilityController::PREVIEW_ACTION,
				'preview_nonce'           => 'preview-nonce',
				'password'                => $password,
				'selected_rows_submitted' => '1',
				'selected_rows'           => array( '0', '1' ),
				'credential_decisions'    => array(
					0 => array(
						'action'    => 'import',
						'target_id' => '',
					),
				),
				'lookup_decisions'        => array(
					0 => array(
						'action'    => 'target',
						'target_id' => 'saved-profile',
						'expected'  => '',
					),
				),
			);
			$reviewed    = $controller->handle_native_request();
			$review_rows = is_array( $reviewed['portability_native_review_rows'] ?? null ) ? $reviewed['portability_native_review_rows'] : array();
			$review_html = (string) ( $reviewed['portability_native_review_html'] ?? '' );
			$row_0_nonce = is_string( $review_rows[0]['review_nonce'] ?? null ) ? $review_rows[0]['review_nonce'] : '';
			$row_1_nonce = is_string( $review_rows[1]['review_nonce'] ?? null ) ? $review_rows[1]['review_nonce'] : '';
			self::assertNotSame( '', $row_0_nonce );
			self::assertNotSame( '', $row_1_nonce );
			self::assertSame( 1, preg_match( '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/', $review_html, $lookup_nonce_match ) );
			$lookup_nonce = $lookup_nonce_match[1] ?? '';
			self::assertNotSame( '', $lookup_nonce );

			// 1. Valid credential-import package row (+ adoptable row) paired with a changed, missing, or invalid lookup review nonce on the SAME ZIP.
			foreach ( array(
				'changed lookup choice' => array(
					'selected_rows' => array( '1' ),
					'lookup'        => array(
						'action'       => 'import',
						'target_id'    => '',
						'expected'     => '',
						'review_nonce' => $lookup_nonce,
					),
				),
				'missing lookup nonce'  => array(
					'selected_rows' => array( '1' ),
					'lookup'        => array(
						'action'    => 'target',
						'target_id' => 'saved-profile',
						'expected'  => '',
					),
				),
				'invalid lookup nonce'  => array(
					'selected_rows' => array( '0', '1' ),
					'lookup'        => array(
						'action'       => 'target',
						'target_id'    => 'saved-profile',
						'expected'     => '',
						'review_nonce' => 'invalid-lookup-review-nonce',
					),
				),
			) as $case => $input ) {
				$_POST    = array(
					'action'               => PortabilityController::APPLY_ACTION,
					'nonce'                => 'apply-nonce',
					'password'             => $password,
					'selected_rows'        => $input['selected_rows'],
					'row_actions'          => array(
						0 => 'adopt',
						1 => 'managed',
					),
					'row_review_nonces'    => array(
						0 => $row_0_nonce,
						1 => $row_1_nonce,
					),
					'credential_decisions' => array(
						0 => array(
							'action'    => 'import',
							'target_id' => '',
						),
					),
					'lookup_decisions'     => array( 0 => $input['lookup'] ),
				);
				$response = $controller->handle_native_request();
				$results  = is_array( $response['portability_native_apply_results'] ?? null ) ? $response['portability_native_apply_results'] : array();
				self::assertCount( 1, $results, $case );
				self::assertSame( 'Public repository lookup “Mixed PAT”', $results[0]['label'] ?? null, $case );
				self::assertSame( 'skipped', $results[0]['status'] ?? null, $case );
				self::assertStringContainsString( 'No changes were applied. Update the review before applying.', (string) ( $results[0]['message'] ?? '' ), $case );
				self::assertSame( 0, $secrets->import_calls, $case );
				self::assertNull( $lookups->get( 'gh' ), $case );
			}

			// 2. Reverse mixed submission: invalid or missing package row review nonce paired with a VALID pending lookup choice on the SAME ZIP.
			foreach ( array(
				'invalid row nonce with valid lookup' => array(
					'selected_rows'     => array( '1' ),
					'row_review_nonces' => array(
						0 => $row_0_nonce,
						1 => 'invalid-row-review-nonce',
					),
					'expected_label'    => 'Managed Plugin (zeta/zeta.php)',
				),
				'missing row nonce with valid sibling row and valid lookup' => array(
					'selected_rows'     => array( '0', '1' ),
					'row_review_nonces' => array(
						1 => $row_1_nonce,
					),
					'expected_label'    => 'Public Plugin (alpha/alpha.php)',
				),
			) as $case => $input ) {
				$_POST    = array(
					'action'               => PortabilityController::APPLY_ACTION,
					'nonce'                => 'apply-nonce',
					'password'             => $password,
					'selected_rows'        => $input['selected_rows'],
					'row_actions'          => array(
						0 => 'adopt',
						1 => 'managed',
					),
					'row_review_nonces'    => $input['row_review_nonces'],
					'credential_decisions' => array(
						0 => array(
							'action'    => 'import',
							'target_id' => '',
						),
					),
					'lookup_decisions'     => array(
						0 => array(
							'action'       => 'target',
							'target_id'    => 'saved-profile',
							'expected'     => '',
							'review_nonce' => $lookup_nonce,
						),
					),
				);
				$response = $controller->handle_native_request();
				$results  = is_array( $response['portability_native_apply_results'] ?? null ) ? $response['portability_native_apply_results'] : array();
				self::assertCount( 1, $results, $case );
				self::assertSame( $input['expected_label'], $results[0]['label'] ?? null, $case );
				self::assertSame( 'skipped', $results[0]['status'] ?? null, $case );
				self::assertStringContainsString( 'No changes were applied. Update the review before applying.', (string) ( $results[0]['message'] ?? '' ), $case );
				self::assertSame( 0, $secrets->import_calls, $case );
				self::assertNull( $lookups->get( 'gh' ), $case );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary archive is outside WordPress media handling.
			unlink( $file );
			if ( null === $original_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_method;
			}
		}
	}

	public function test_preview_success_preserves_json_for_non_htmx_requests(): void {
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'preview_success' );

		self::assertSame(
			array(
				'success' => true,
				'data'    => array( 'html' => '<div id="review">Safe review</div>' ),
			),
			$method->invoke( $this->controller(), '<div id="review">Safe review</div>' )
		);
	}

	public function test_preview_success_writes_html_for_htmx_requests(): void {
		$_SERVER['HTTP_HX_REQUEST'] = ' TRUE ';
		$method                     = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'preview_success' );

		ob_start();
		try {
			$method->invoke( $this->controller(), '<div id="review">Safe review</div>' );
			self::fail( 'The HTMX response must terminate through wp_die after writing the review HTML.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'ran_booster_test_wp_die', $failure->getMessage() );
		} finally {
			$output = (string) ob_get_clean();
		}

		self::assertSame( '<div id="review">Safe review</div>', $output );
		self::assertStringNotContainsString( '"success"', $output );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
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

		self::assertStringContainsString( $expected_class, $html );
		self::assertStringContainsString( 'data-portability-apply-status="' . $status . '"', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<img', $html );
		self::assertStringNotContainsString( '<b>', $html );
	}

	public function test_handle_preview_htmx_refuses_unauthorized_before_upload_read(): void {
		$_SERVER['HTTP_HX_REQUEST']                      = 'true';
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;

		ob_start();
		try {
			$this->controller()->handle_preview();
			self::fail( 'Expected wp_die() for HTMX preview error.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'ran_booster_test_wp_die', $failure->getMessage() );
		} finally {
			$output = (string) ob_get_clean();
		}

		self::assertStringContainsString( 'id="ran-booster-portability-import-preview-message"', $output );
		self::assertStringContainsString( 'is-error', $output );
	}

	public function test_apply_recomputes_and_skips_astale_submitted_action(): void {
		$blueprint              = new PackageBlueprint( array( $this->blueprint_package() ) );
		$file                   = $this->blueprint_archive( $blueprint );
		$_POST['row']           = '0';
		$_POST['review_action'] = 'adopt';
		$this->set_uploaded_blueprint( $file );

		try {
			$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), provider: $provider );
			$this->sign_row_review( $controller, $blueprint );
			$result = $controller->handle_apply();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
		self::assertSame( 'skipped', $result['data']['status'] );
		self::assertStringContainsString( 'changed since review', $result['data']['message'] );
	}

	public function test_preview_and_apply_reject_malformed_target_credentials_with_http_400_error(): void {
		$file                        = $this->blueprint_archive( new PackageBlueprint( array( $this->blueprint_package() ) ) );
		$_POST['row']                = '0';
		$_POST['review_action']      = 'install';
		$_POST['target_credentials'] = array( 0 => '<invalid>' );
		$this->set_uploaded_blueprint( $file );

		try {
			$controller     = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), provider: $provider );
			$preview_result = $controller->handle_preview();
			$apply_result   = $controller->handle_apply();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertFalse( $preview_result['success'] );
		self::assertSame( 400, $preview_result['status'] );
		self::assertSame( 'The repository credential decisions are invalid. Review the Blueprint again.', $preview_result['data']['message'] );

		self::assertFalse( $apply_result['success'] );
		self::assertSame( 400, $apply_result['status'] );
		self::assertSame( 'The repository credential decisions are invalid. Review the Blueprint again.', $apply_result['data']['message'] );
	}

	public function test_apply_row_bound_matches_the_blueprint_package_bound(): void {
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'requested_index' );

		$_POST['row'] = '127';
		self::assertSame( 127, $method->invoke( $this->controller(), 'row', PackageBlueprint::MAX_PACKAGES ) );

		$_POST['row'] = '128';
		self::assertNull( $method->invoke( $this->controller(), 'row', PackageBlueprint::MAX_PACKAGES ) );
	}

	public function test_target_credential_ids_accept_only_explicit_canonical_choices(): void {
		$method                      = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'target_credential_ids' );
		$_POST['target_credentials'] = array(
			0   => 'saved-profile',
			127 => 'last-profile',
			2   => '',
		);
		self::assertSame(
			array(
				0   => 'saved-profile',
				127 => 'last-profile',
			),
			$method->invoke( $this->controller() )
		);

		foreach ( array( 'not-an-array', array( '01' => 'profile' ), array( 128 => 'profile' ), array( 0 => array( 'profile' ) ), array( 0 => '<profile>' ), array( 0 => SecretsFile::CONSTANT_PROFILE ), array( 0 => str_repeat( 'x', 65 ) ) ) as $invalid ) {
			$_POST['target_credentials'] = $invalid;
			try {
				$method->invoke( $this->controller() );
				self::fail( 'Malformed explicit credentials must not silently become anonymous access.' );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_credential_decision_parser_accepts_only_the_closed_ordinal_shape(): void {
		$blueprint                     = $this->credential_blueprint();
		$_POST['credential_decisions'] = array(
			'0' => array(
				'action'    => 'target',
				'target_id' => 'saved-profile',
			),
		);
		$method                        = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'credential_decisions' );

		self::assertSame(
			array(
				0 => array(
					'action'    => BlueprintCredentialAction::TARGET,
					'target_id' => 'saved-profile',
				),
			),
			$method->invoke( $this->controller(), $blueprint )
		);
	}

	#[DataProvider( 'invalid_credential_decisions' )]
	public function test_credential_decision_parser_rejects_ambiguous_or_malformed_input( mixed $input ): void {
		$_POST['credential_decisions'] = $input;
		$method                        = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'credential_decisions' );

		$this->expectException( InvalidArgumentException::class );
		$method->invoke( $this->controller(), $this->credential_blueprint() );
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalid_credential_decisions(): iterable {
		yield 'scalar root' => array( 'import' );
		yield 'unknown ordinal' => array( array( 1 => array( 'action' => 'import' ) ) );
		yield 'non-canonical ordinal' => array( array( '00' => array( 'action' => 'import' ) ) );
		yield 'unknown action' => array( array( 0 => array( 'action' => 'automatic' ) ) );
		yield 'extra key' => array(
			array(
				0 => array(
					'action'   => 'import',
					'fallback' => 'target',
				),
			),
		);
		yield 'target missing id' => array( array( 0 => array( 'action' => 'target' ) ) );
		yield 'import with target id' => array(
			array(
				0 => array(
					'action'    => 'import',
					'target_id' => 'saved-profile',
				),
			),
		);
		yield 'constant target' => array(
			array(
				0 => array(
					'action'    => 'target',
					'target_id' => SecretsFile::CONSTANT_PROFILE,
				),
			),
		);
	}

	public function test_missing_credential_decision_leaves_apply_unchanged_without_storage_or_provider_work(): void {
		$secrets                = new PortabilityReadinessSpySecretsFile( false );
		$blueprint              = $this->credential_blueprint();
		$file                   = $this->blueprint_archive( $blueprint, 'correct-horse-battery-staple' );
		$_POST['row']           = '0';
		$_POST['review_action'] = 'install';
		$_POST['password']      = 'correct-horse-battery-staple';
		$this->set_uploaded_blueprint( $file );

		try {
			$controller = $this->preview_controller( $secrets, provider: $provider );
			$this->sign_row_review( $controller, $blueprint );
			$result = $controller->handle_apply();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
		self::assertSame( 'skipped', $result['data']['status'] );
		self::assertSame( 'This package was left unchanged by the repository credential decision.', $result['data']['message'] );
		self::assertSame( 'none', $result['data']['credential_state'] );
		self::assertSame( 0, $secrets->readiness_checks );
	}

	public function test_export_parses_the_exact_bounded_credential_selection(): void {
		$expected             = array(
			'gh' => array( 'classic-profile', 'fine_grained-profile' ),
			'bb' => array( 'bitbucket-profile' ),
		);
		$_POST['credentials'] = $expected;

		self::assertSame( $expected, $this->selected_credentials() );
		unset( $_POST['credentials'] );
		self::assertSame( array(), $this->selected_credentials() );
	}

	public function test_export_reads_the_complete_bounded_archive_before_sending_download_headers(): void {
		$path   = tempnam( sys_get_temp_dir(), 'ran-booster-controller-archive-' );
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'archive_bytes' );
		self::assertIsString( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Focused temporary-file tests exercise the native archive and debug-capture boundaries.
		self::assertNotFalse( file_put_contents( $path, 'complete-archive-bytes' ) );

		try {
			self::assertSame( 'complete-archive-bytes', $method->invoke( $this->controller(), $path ) );
			$GLOBALS['ran_booster_repository_admin_file_read'] = static fn(): string => 'short';
			try {
				$method->invoke( $this->controller(), $path );
				self::fail( 'A short archive read must fail before download headers are sent.' );
			} catch ( \ReflectionException $failure ) {
				throw $failure;
			} catch ( \Throwable $failure ) {
				self::assertInstanceOf( InvalidArgumentException::class, $failure );
			}

			$GLOBALS['ran_booster_repository_admin_file_read'] = false;
			$this->expectException( InvalidArgumentException::class );
			$method->invoke( $this->controller(), $path );
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_file_read'] );
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Focused temporary-file tests exercise the native archive and debug-capture boundaries.
				unlink( $path );
			}
		}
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
		try {
			$result = $this->export_controller()->handle_export();
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"archive_read","http_status":"500","exception_class":"InvalidArgumentException","exception_code":"0"}' ), $lines );
		self::assertSame( false, $result['success'] );
		self::assertSame( 500, $result['status'] );
		self::assertSame( 'Booster could not read the Blueprint ZIP. Try again.', $result['data']['message'] );
		self::assertSame( array(), $this->export_activity?->inserted );
		self::assertNotSame( '', $staged_path );
		self::assertFileDoesNotExist( $staged_path );
		self::assertDirectoryDoesNotExist( dirname( $staged_path ) );
	}

	public function test_package_only_export_uses_a_fresh_private_directory_and_cleans_up_before_delivery_without_sodium(): void {
		$directories = array();
		$blueprint   = new PackageBlueprint( array( $this->blueprint_package() ) );
		$controller  = $this->export_controller();
		$method      = ( new ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
		$step        = 'temp_dir';
		$GLOBALS['ran_booster_repository_admin_file_read']    = static function ( string $path ) use ( &$directories, $blueprint ): string|false {
			$directory     = dirname( $path );
			$directories[] = $directory;
			self::assertSame( realpath( sys_get_temp_dir() ), dirname( $directory ) );
			self::assertSame( 0700, fileperms( $directory ) & 0777 );
			self::assertSame( $blueprint->canonical_json(), ( new BlueprintArchive() )->read_from( $path, null )->canonical_json() );
			return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only the verified temporary ZIP fixture.
		};
		$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		try {
			for ( $export = 0; $export < 2; ++$export ) {
				self::assertStringStartsWith( 'PK', $method->invokeArgs( $controller, array( $blueprint, null, &$step ) ) );
				self::assertDirectoryDoesNotExist( $directories[ $export ] );
			}
			self::assertNotSame( $directories[0], $directories[1] );
		} finally {
			unset( $GLOBALS['ran_booster_test_without_blueprint_sodium'], $GLOBALS['ran_booster_repository_admin_file_read'] );
		}
	}

	public function test_a_delivered_package_only_export_records_one_site_row_with_its_counts_and_names(): void {
		$database = new \RAN\Tests\Activity\ActivityConnection();

		$lines = $this->record_export( new PackageBlueprint( array( $this->named_package( 'plugin', 'one/one.php', 'Alpha' ), $this->named_package( 'plugin', 'two/two.php', 'Beta' ), $this->named_package( 'theme', 'three', 'Gamma' ) ) ), $database );

		self::assertSame( array( '[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":2,"theme_count":1,"credential_count":0}' ), $lines );
		$facts = $this->assert_one_site_row( $database );
		self::assertSame(
			array(
				'credential_count' => 0,
				'exported_plugins' => "Alpha\x1FBeta",
				'exported_themes'  => 'Gamma',
				'plugin_count'     => 2,
				'theme_count'      => 1,
			),
			$facts
		);
		self::assertSame(
			array(
				'Plugins'     => '2 (Alpha and Beta)',
				'Themes'      => '1 (Gamma)',
				'Credentials' => '0',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( $facts ) )
		);
	}

	public function test_a_credential_export_lists_labels_only_in_activity_and_never_secrets(): void {
		$database  = new \RAN\Tests\Activity\ActivityConnection();
		$blueprint = new PackageBlueprint(
			array( $this->named_package( 'plugin', 'one/one.php', 'Alpha', 'gh' ), $this->named_package( 'theme', 'two', 'Beta', 'gh' ), $this->named_package( 'plugin', 'three/three.php', 'Gamma', 'bb' ) ),
			array(
				$this->export_credential( 'gh', 'Work account', 'secret-alpha-canary', 'plugin', 'one/one.php' ),
				$this->export_credential( 'bb', 'token: hidden-label-canary', 'secret-beta-canary', 'plugin', 'three/three.php' ),
			)
		);

		$lines = $this->record_export( $blueprint, $database );

		self::assertSame( array( '[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":2,"theme_count":1,"credential_count":2}' ), $lines );
		$facts = $this->assert_one_site_row( $database );
		self::assertSame( array( 2, 'Work account', "Alpha\x1FGamma", 'Beta' ), array( $facts['credential_count'], $facts['exported_credentials'], $facts['exported_plugins'], $facts['exported_themes'] ) );
		self::assertSame( '2 (Work account and 1 more)', \RAN\Admin\DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( $facts ) )['Credentials'] );
		$recorded = $this->recorded_text( array( $lines, $database->inserted, $database->prepared ) );
		foreach ( array( 'secret-', 'hidden-label-canary', 'one/one.php', 'three/three.php', 'owner/repository', 'repository-id' ) as $private ) {
			self::assertStringNotContainsString( $private, $recorded );
		}
		foreach ( array( 'Alpha', 'Beta', 'Gamma', 'Work account' ) as $name ) {
			self::assertStringNotContainsString( $name, $this->recorded_text( $lines ) );
		}
	}

	public function test_long_non_ascii_names_stay_within_budget_and_keep_the_details_visible(): void {
		$database    = new \RAN\Tests\Activity\ActivityConnection();
		$packages    = array();
		$credentials = array();
		for ( $index = 0; $index < 40; ++$index ) {
			$name          = 'Ünïcödé 插件 ' . $index . ' ' . str_repeat( '名', 40 );
			$packages[]    = $this->named_package( 'plugin', 'plugin-' . $index . '/plugin.php', $name );
			$packages[]    = $this->named_package( 'theme', 'theme-' . $index, $name );
			$credentials[] = $this->export_credential( 'gh', mb_substr( $name, 0, 40 ), 'secret-' . $index, 'plugin', 'plugin-' . $index . '/plugin.php' );
		}

		$this->record_export( new PackageBlueprint( $packages, $credentials ), $database );

		$facts   = $this->assert_one_site_row( $database );
		$encoded = (string) wp_json_encode( $facts );
		self::assertLessThanOrEqual( 4096, strlen( $encoded ) );
		foreach ( array( 'exported_plugins', 'exported_themes', 'exported_credentials' ) as $key ) {
			self::assertIsString( $facts[ $key ] );
			self::assertLessThanOrEqual( 1300, strlen( (string) wp_json_encode( $facts[ $key ] ) ) );
			self::assertLessThan( 40, count( explode( "\x1F", $facts[ $key ] ) ) );
		}
		$details = \RAN\Admin\DeploymentOutcomeMessage::activity_facts( $encoded );
		self::assertSame( array( 'Plugins', 'Themes', 'Credentials' ), array_keys( $details ) );
		foreach ( $details as $value ) {
			self::assertMatchesRegularExpression( '/\A40 \(Ünïcödé .* and \d+ more\)\z/u', $value );
		}
	}

	public function test_names_stay_a_prefix_in_export_order_and_skip_token_shapes(): void {
		$database = new \RAN\Tests\Activity\ActivityConnection();
		$long     = static fn ( string $word ): string => trim( str_repeat( $word . ' ', 31 ) );
		$packages = array( $this->named_package( 'plugin', 'one/one.php', 'Alpha' ) );
		foreach ( array( 'bravo', 'charl', 'delta', 'echoo', 'foxtr', 'golfy', 'hotel' ) as $word ) {
			$packages[] = $this->named_package( 'plugin', $word . '/' . $word . '.php', $long( $word ) );
		}
		$packages[]  = $this->named_package( 'plugin', 'eight/eight.php', 'Zed' );
		$packages[]  = $this->named_package( 'theme', 'zero', '0' );
		$credentials = array();
		$labels      = array( 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'Docs https://example.com', 'team@example.com', 'Work account' );
		foreach ( $labels as $index => $label ) {
			$credentials[] = $this->export_credential( 'gh', $label, 'secret-' . $index, 'plugin', $packages[ $index ]->identifier );
		}

		$this->record_export( new PackageBlueprint( $packages, $credentials ), $database );

		$facts = $this->assert_one_site_row( $database );
		self::assertSame( array( 'Alpha', $long( 'bravo' ), $long( 'charl' ), $long( 'delta' ), $long( 'echoo' ), $long( 'foxtr' ), $long( 'golfy' ) ), explode( "\x1F", $facts['exported_plugins'] ) );
		self::assertSame( '0', $facts['exported_themes'] );
		$details = \RAN\Admin\DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( $facts ) );
		self::assertSame( '1 (0)', $details['Themes'] );
		self::assertSame( "Docs https://example.com\x1Fteam@example.com\x1FWork account", $facts['exported_credentials'] );
		self::assertSame( '4 (Docs https://example.com, team@example.com, Work account and 1 more)', $details['Credentials'] );
		self::assertStringEndsWith( ' and 2 more)', $details['Plugins'] );
	}

	public function test_ordinary_names_are_listed_and_token_shaped_names_are_skipped(): void {
		$database = new \RAN\Tests\Activity\ActivityConnection();
		$names    = array( 'Health Check & Troubleshooting', 'Basic Theme', 'WooCommerce MailChimp', 'A/B Testing', 'Import/Export', 'Staging & Production', 'Plugin | Pro', '[Staging] GitHub', 'Café Menu' );
		$tokens   = array( 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'github_pat_11ABCDEFG0123456789abcdef', 'sk_live_abcdefghijklmnop1234', str_repeat( '0123456789', 4 ) );
		$packages = array();
		foreach ( array_merge( $names, $tokens ) as $index => $name ) {
			$packages[] = $this->named_package( 'plugin', 'plugin-' . $index . '/plugin.php', $name );
		}

		$this->record_export( new PackageBlueprint( $packages ), $database );

		$facts = $this->assert_one_site_row( $database );
		self::assertSame( $names, explode( "\x1F", $facts['exported_plugins'] ) );
		self::assertSame( 13, $facts['plugin_count'] );
	}

	public function test_a_failed_activity_write_after_the_download_prints_nothing_and_still_logs_the_export(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$database                                = new class() extends \wpdb {
			/**
			 * @param string $query
			 * @param mixed  ...$arguments
			 */
			public function prepare( $query, ...$arguments ): string {
				unset( $arguments );
				return (string) $query;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return array();
			}

			/**
			 * @param string $query
			 * @return int
			 */
			public function query( $query ) {
				unset( $query );
				return 1;
			}

			/**
			 * @param string                    $table
			 * @param array<string, mixed>      $data
			 * @param array<string>|string|null $format
			 */
			public function insert( $table, $data, $format = null ): never {
				unset( $table, $data, $format );
				echo '<div id="error"><p class="wpdberror">Database error</p></div>';
				throw new RuntimeException( 'Database unavailable.', 2006 );
			}
		};
		$controller                              = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			( new ReflectionClass( PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			activity: new \RAN\Activity\ActivityStore( $database, 'test_activity' )
		);
		$this->start_log_capture();
		$level = ob_get_level();
		ob_start();
		echo 'ZIP-BYTES';
		try {
			( new ReflectionClass( PortabilityController::class ) )->getMethod( 'record_export' )->invoke( $controller, new PackageBlueprint( array( $this->blueprint_package() ) ) );
			$lines = $this->captured_log_lines();
		} finally {
			$open    = ob_get_level();
			$printed = (string) ob_get_clean();
			$this->stop_log_capture();
		}

		self::assertSame( $level + 1, $open, 'Only the buffer opened for the Activity write is closed.' );
		self::assertSame( 'ZIP-BYTES', $printed );
		self::assertSame(
			array(
				'[ran-booster] Blueprint export Activity not recorded. {"operation":"portability_export","step":"activity","exception_class":"RuntimeException","exception_code":"2006"}',
				'[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":1,"theme_count":0,"credential_count":0}',
			),
			$lines
		);
	}

	/** A controller whose export stores its Activity row and reads it back for the announcement. */
	private function recording_export_controller(): PortabilityController {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$database                                = new \RAN\Tests\Activity\ActivityConnection();
		$database->read_results                  = array(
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
					'completed_at'     => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
					'facts'            => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
					'provenance'       => 'core',
				),
			),
		);

		return new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			( new ReflectionClass( PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			activity: new \RAN\Activity\ActivityStore( $database, 'test_activity' )
		);
	}

	public function test_a_listener_flushing_its_output_adds_no_byte_after_the_export_zip(): void {
		$controller = $this->recording_export_controller();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function (): void {
			echo 'trailing';
			ob_flush();
			throw new \DomainException( 'Listener failure.' );
		};
		// The response so far ends with the ZIP's end-of-central-directory record.
		$zip   = 'ZIP-BYTES' . "PK\x05\x06" . str_repeat( "\0", 18 );
		$level = ob_get_level();
		ob_start();
		echo $zip; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Stands in for the ZIP the export emits.
		$thrown = null;
		try {
			( new ReflectionClass( PortabilityController::class ) )->getMethod( 'record_export' )->invoke( $controller, new PackageBlueprint( array( $this->blueprint_package() ) ) );
		} catch ( \DomainException $exception ) {
			$thrown = $exception;
		} finally {
			$open    = ob_get_level();
			$printed = (string) ob_get_clean();
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
		}

		self::assertInstanceOf( \DomainException::class, $thrown );
		self::assertSame( $level + 1, $open );
		self::assertSame( $zip, $printed );
	}

	/** @return iterable<string, array{string, array{int, string|null}}> */
	public static function export_request_ends(): iterable {
		// WordPress's shutdown flush cannot remove the unremovable buffer either; it stays open until exit.
		yield 'a listener leaves an unremovable buffer' => array( 'unremovable', array( 2, null ) );
		// Only WordPress's shutdown flush runs the listener's handler, so its failure surfaces there.
		yield 'a listener leaves a buffer with its own handler' => array( 'own handler', array( 1, 'Handler failure.' ) );
		// An earlier held outcome's listener throws, so the export's outcome waits for Booster's next announcement,
		// here another update check's save before the request ends, or the shutdown announcement, which runs after
		// WordPress has flushed every buffer.
		yield 'an earlier held listener throws, then a save announces' => array( 'held, then saved', array( 0, null ) );
		yield 'an earlier held listener throws, then shutdown announces' => array( 'held', array( 0, null ) );
	}

	/** @param array{int, string|null} $shutdown */
	#[DataProvider( 'export_request_ends' )]
	public function test_nothing_follows_the_export_zip_and_the_listener_exception_escapes_intact( string $buffer, array $shutdown ): void {
		$repo_root = realpath( dirname( __DIR__, 2 ) );
		self::assertIsString( $repo_root );
		// A child process, because PHPUnit cannot remove a buffer PHP marks unremovable; PHP closes it at exit.
		$probe = <<<'PHP'
namespace RAN\Admin {
	function get_current_user_id(): int {
		return 0;
	}

	function wp_json_encode( mixed $value ): string|false {
		return json_encode( $value );
	}
}
namespace {
	// WordPress's add_action(), keeping each shutdown callback with its priority.
	function add_action( string $hook, callable $callback, int $priority = 10 ): bool {
		$GLOBALS['ran_booster_shutdown'][] = array( $priority, $callback );
		return true;
	}

	require $argv[1] . '/vendor/autoload.php';
	require $argv[1] . '/tests/Activity/ActivityWordPressFunctions.php';
	require $argv[1] . '/tests/Activity/ActivityConnection.php';
	// A strict site turns notices into exceptions, which would replace the listener's own.
	set_error_handler(
		static function ( int $level, string $message ): never {
			throw new \ErrorException( $message, 0, $level );
		}
	);
	$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
	$database = new \RAN\Tests\Activity\ActivityConnection();
	// The stored export row the announcement reads back.
	$database->read_results = array(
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
				'completed_at'     => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
				'facts'            => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
				'provenance'       => 'core',
			),
		),
	);
	$controller = new \RAN\Admin\PortabilityController(
		( new \ReflectionClass( \RAN\Portability\ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
		new \RAN\Portability\BlueprintArchive(),
		( new \ReflectionClass( \RAN\Portability\PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
		( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
		activity: new \RAN\Activity\ActivityStore( $database, 'test_activity' )
	);
	$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $argv ): void {
		$GLOBALS['ran_booster_heard'][] = $record['operation'];
		if ( str_starts_with( $argv[2], 'held' ) ) {
			echo 'printed';
			return;
		}
		if ( 'unremovable' === $argv[2] ) {
			ob_start( null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE );
		} else {
			ob_start(
				static function (): never {
					throw new \RuntimeException( 'Handler failure.' );
				}
			);
		}
		echo 'trailing';
		throw new \DomainException( 'Listener failure.' );
	};
	// Booster's release checks announce what is still held at shutdown, after its own shutdown work.
	add_action( 'shutdown', array( \RAN\Activity\ActivityStore::class, 'announce_at_shutdown' ), PHP_INT_MAX );
	if ( str_starts_with( $argv[2], 'held' ) ) {
		// Held work the export runs inside already holds an outcome whose listener throws.
		( new \ReflectionProperty( \RAN\Activity\ActivityStore::class, 'held' ) )->setValue(
			null,
			array(
				static function (): never {
					throw new \DomainException( 'Listener failure.' );
				},
			)
		);
	}
	echo 'ZIP-BYTES';
	$caught = null;
	try {
		\RAN\Activity\ActivityStore::announce_after(
			static fn () => ( new \ReflectionClass( $controller ) )->getMethod( 'record_export' )->invoke( $controller, new \RAN\Portability\PackageBlueprint( array( new \RAN\Portability\BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'R_example', 'owner/example', 'main', null ) ) ) )
		);
	} catch ( \Throwable $exception ) {
		$caught = $exception;
	}
	$open = ob_get_level();
	if ( 'held, then saved' === $argv[2] ) {
		// Another update check's save announces before the request ends.
		\RAN\Activity\ActivityStore::update_checks_saved( 'update_themes' );
	}
	// WordPress's shutdown action: wp_ob_end_flush_all() first meets the buffers the listener left, then the other
	// callbacks run by priority.
	$failure = null;
	// Its notices for a buffer it cannot remove are not under test.
	set_error_handler( static fn (): bool => true );
	try {
		for ( $levels = ob_get_level(), $i = 0; $i < $levels; $i++ ) {
			ob_end_flush();
		}
		usort( $GLOBALS['ran_booster_shutdown'], static fn ( array $first, array $second ): int => $first[0] <=> $second[0] );
		foreach ( $GLOBALS['ran_booster_shutdown'] as $action ) {
			( $action[1] )();
		}
	} catch ( \Throwable $exception ) {
		$failure = $exception->getMessage();
	}
	// Reported on stderr: anything printed now may land in a buffer the listener left open.
	fwrite( STDERR, json_encode( array( get_debug_type( $caught ), $caught?->getMessage(), null === $caught?->getPrevious(), $open, array( ob_get_level(), $failure ), $GLOBALS['ran_booster_heard'] ?? array() ) ) );
}
PHP;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- An unremovable output buffer can only be closed when its own process exits.
		$process = proc_open(
			array( PHP_BINARY, '-d', 'max_execution_time=20', '-r', $probe, '--', $repo_root, $buffer ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$repo_root
		);
		self::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), (string) $stderr );

		// Nothing reached the response after the ZIP through shutdown or exit: the export's discarding buffer lies
		// beneath any the listener left, and its shutdown buffer holds what the shutdown announcement prints.
		// Cleanup ran no listener code, so the listener's exception escaped intact, and the export was announced.
		self::assertSame( 'ZIP-BYTES', $stdout );
		$open = str_starts_with( $buffer, 'held' ) ? 0 : 2;
		self::assertSame( array( 'DomainException', 'Listener failure.', true, $open, $shutdown, array( 'blueprint.export' ) ), json_decode( (string) $stderr, true, 4, JSON_THROW_ON_ERROR ) );
	}

	public function test_an_export_inside_held_work_announces_before_the_request_ends(): void {
		$controller = $this->recording_export_controller();
		$heard      = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record['operation'] . ' ' . $record['reason'] );
		};
		ob_start();
		try {
			\RAN\Activity\ActivityStore::announce_after(
				function () use ( $controller, $heard ): void {
					( new ReflectionClass( PortabilityController::class ) )->getMethod( 'record_export' )->invoke( $controller, new PackageBlueprint( array( $this->blueprint_package() ) ) );
					// handle_export() exits next, so the enclosing work never reaches its own announcement.
					self::assertSame( array( 'blueprint.export blueprint.exported' ), $heard->getArrayCopy() );
				}
			);
		} finally {
			ob_end_clean();
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
		}
		self::assertCount( 1, $heard );
	}

	public function test_a_throwing_activity_listener_runs_after_the_export_is_recorded_and_prints_nothing(): void {
		$controller = $this->recording_export_controller();
		$heard      = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record['operation'] . ' ' . $record['reason'] );
			echo 'LISTENER-OUTPUT';
			throw new \DomainException( 'Listener failure.' );
		};
		$this->start_log_capture();
		$level = ob_get_level();
		ob_start();
		echo 'ZIP-BYTES';
		$thrown = null;
		try {
			( new ReflectionClass( PortabilityController::class ) )->getMethod( 'record_export' )->invoke( $controller, new PackageBlueprint( array( $this->blueprint_package() ) ) );
		} catch ( \DomainException $exception ) {
			$thrown = $exception;
		} finally {
			$lines   = $this->captured_log_lines();
			$open    = ob_get_level();
			$printed = (string) ob_get_clean();
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
		}

		// The listener's exception reaches the caller instead of being logged as an unrecorded export.
		self::assertInstanceOf( \DomainException::class, $thrown );
		self::assertSame( array( 'blueprint.export blueprint.exported' ), $heard->getArrayCopy() );
		self::assertSame( $level + 1, $open, 'Only the buffer opened around the listeners is closed.' );
		self::assertSame( 'ZIP-BYTES', $printed );
		self::assertSame(
			array( '[ran-booster] Blueprint export finished. {"operation":"portability_export","outcome_code":"exported","plugin_count":1,"theme_count":0,"credential_count":0}' ),
			$lines
		);
	}

	public function test_a_throwing_activity_listener_runs_after_the_apply_result_and_never_becomes_a_failed_install(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$plugins                                 = $this->createStub( PluginRepository::class );
		$themes                                  = $this->createStub( ThemeRepository::class );
		$provider                                = $this->createStub( \RAN\RepositoryProvider\RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new \RAN\RepositoryProvider\ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://provider.example.test/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturn( new \RAN\RepositoryProvider\RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'example', 'repository-id', false, 'main', null ) );
		$database               = new \RAN\Tests\Activity\ActivityConnection();
		$database->read_results = array(
			array(
				(object) array(
					'correlation'      => str_repeat( 'b', 32 ),
					'operation'        => 'install',
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'example/example.php',
					'status'           => 'failed',
					'stage'            => '',
					'reason'           => 'provider_unavailable',
					'actor'            => '1',
					'started_at'       => '2026-12-03 10:00:00',
					'completed_at'     => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
					'facts'            => '[]',
					'provenance'       => 'core',
				),
			),
		);
		$activity               = new \RAN\Activity\ActivityStore( $database, 'test_activity' );
		$coordinator            = $this->createMock( \RAN\Deployment\DeploymentCoordinator::class );
		// Like the coordinator: the deployment stores its outcome inside its own hold and returns its result.
		$coordinator->expects( self::once() )->method( 'execute_manual' )->willReturnCallback(
			static fn (): array => \RAN\Activity\ActivityStore::announce_after(
				static function () use ( $activity ): array {
					self::assertTrue( $activity->complete( 1, 'failed', 'provider_unavailable' ) );
					return array(
						'status'         => 'failed',
						'outcome_code'   => 'provider_unavailable',
						'correlation_id' => str_repeat( 'b', 32 ),
					);
				}
			)
		);
		$catalog    = new ProviderSecretPolicyCatalog();
		$secrets    = new SecretsFile( null, array(), $catalog );
		$controller = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( new ProviderRegistry( array( $provider ), $catalog ), $secrets ),
				new PackageOperationService( $plugins, $themes, $coordinator, ( new ReflectionClass( \RAN\PackageRemoval\PackageRemovalService::class ) )->newInstanceWithoutConstructor(), $this->createStub( \RAN\WordPress\WordPressUpdaterLock::class ), new \RAN\Storage\RepositorySourceGuard( new \stdClass(), $this->createStub( \RAN\Storage\Database::class ) ) ),
				$secrets
			),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
		);
		$blueprint  = new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null ) ) );
		$file       = $this->blueprint_archive( $blueprint );
		$this->set_uploaded_blueprint( $file );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Snapshot of test-owned request data restored below.
		$previous = $_POST;
		$_POST    = array(
			'row'           => '0',
			'review_action' => 'install',
			'selected_rows' => array( '0' ),
		);
		$this->sign_row_review( $controller, $blueprint );
		$heard = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record['operation'] . ' ' . $record['status'] . ' ' . $record['reason'] );
			throw new \DomainException( 'Listener failure.' );
		};
		$this->start_log_capture();
		$thrown = null;
		try {
			$controller->handle_apply();
		} catch ( \DomainException $exception ) {
			$thrown = $exception;
		} finally {
			$lines = $this->captured_log_lines();
			$this->stop_log_capture();
			$_POST = $previous;
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		// The package's own result is settled and logged first; the listener's exception then reaches the caller
		// instead of being converted into a generic failed apply.
		self::assertInstanceOf( \DomainException::class, $thrown );
		self::assertSame( array( 'package.install failed provider_unavailable' ), $heard->getArrayCopy() );
		self::assertSame( array( '[ran-booster] Blueprint package apply finished. {"operation":"portability_apply","outcome_code":"failed","state":"none","package_slug":"example"}' ), $lines );
	}

	public function test_a_throwing_activity_readback_during_apply_announcement_still_delivers_the_json_response(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$plugins                                 = $this->createStub( PluginRepository::class );
		$themes                                  = $this->createStub( ThemeRepository::class );
		$provider                                = $this->createStub( \RAN\RepositoryProvider\RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new \RAN\RepositoryProvider\ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://provider.example.test/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturn( new \RAN\RepositoryProvider\RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'example', 'repository-id', false, 'main', null ) );
		$database               = new \RAN\Tests\Activity\ActivityConnection();
		$database->read_failure = new RuntimeException( 'Activity readback unavailable.' );
		$activity               = new \RAN\Activity\ActivityStore( $database, 'test_activity' );
		$coordinator            = $this->createMock( \RAN\Deployment\DeploymentCoordinator::class );
		$coordinator->expects( self::once() )->method( 'execute_manual' )->willReturnCallback(
			static fn (): array => \RAN\Activity\ActivityStore::announce_after(
				static function () use ( $activity ): array {
					self::assertTrue( $activity->complete( 1, 'failed', 'provider_unavailable' ) );
					return array(
						'status'         => 'failed',
						'outcome_code'   => 'provider_unavailable',
						'correlation_id' => str_repeat( 'b', 32 ),
					);
				}
			)
		);
		$catalog    = new ProviderSecretPolicyCatalog();
		$registry   = new ProviderRegistry( array( $provider ), $catalog );
		$secrets    = new SecretsFile( null, array(), $catalog );
		$lock       = $this->createStub( WordPressUpdaterLock::class );
		$controller = new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				new PackageOperationService(
					$plugins,
					$themes,
					$coordinator,
					new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, $this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ), null, $lock ),
					$lock,
					new RepositorySourceGuard( new \stdClass(), $this->createStub( Database::class ) ),
					$activity
				),
				$secrets,
				activity: $activity
			),
			new ProviderSettingsPresenter( $registry, $secrets, new \RAN\Storage\CredentialUsageReader( new \stdClass(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ) ),
			activity: $activity
		);
		$blueprint  = new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null ) ) );
		$file       = $this->blueprint_archive( $blueprint );
		$this->set_uploaded_blueprint( $file );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Snapshot of test-owned request data restored below.
		$previous = $_POST;
		$_POST    = array(
			'row'           => '0',
			'review_action' => 'install',
			'selected_rows' => array( '0' ),
		);
		$this->sign_row_review( $controller, $blueprint );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function (): void {
			// Listener presence triggers ActivityStore::fire() readback.
		};
		$this->start_log_capture();
		try {
			$response = $controller->handle_apply();
		} finally {
			$lines = $this->captured_log_lines();
			$this->stop_log_capture();
			$_POST = $previous;
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		self::assertIsArray( $response );
		self::assertTrue( $response['success'] ?? false );
		self::assertSame( 'failed', $response['data']['status'] ?? null );
		self::assertStringNotContainsString( 'Activity readback unavailable.', (string) ( $response['data']['message'] ?? '' ) );
		self::assertCount( 2, $lines );
		self::assertStringContainsString( 'Blueprint package apply finished.', $lines[0] );
		self::assertStringContainsString( 'An Activity action was not fired.', $lines[1] );
	}

	public function test_a_preconstructed_listener_exception_during_apply_announcement_propagates_verbatim(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$plugins                                 = $this->createStub( PluginRepository::class );
		$themes                                  = $this->createStub( ThemeRepository::class );
		$provider                                = $this->createStub( \RAN\RepositoryProvider\RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new \RAN\RepositoryProvider\ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://provider.example.test/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturn( new \RAN\RepositoryProvider\RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'example', 'repository-id', false, 'main', null ) );
		$database               = new \RAN\Tests\Activity\ActivityConnection();
		$database->read_results = array(
			array(
				(object) array(
					'correlation'      => str_repeat( 'c', 32 ),
					'operation'        => 'install',
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'example/example.php',
					'status'           => 'failed',
					'stage'            => '',
					'reason'           => 'provider_unavailable',
					'actor'            => '1',
					'started_at'       => '2026-12-03 10:00:00',
					'completed_at'     => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
					'facts'            => '[]',
					'provenance'       => 'core',
				),
			),
		);
		$activity               = new \RAN\Activity\ActivityStore( $database, 'test_activity' );
		$coordinator            = $this->createMock( \RAN\Deployment\DeploymentCoordinator::class );
		$coordinator->expects( self::once() )->method( 'execute_manual' )->willReturnCallback(
			static fn (): array => \RAN\Activity\ActivityStore::announce_after(
				static function () use ( $activity ): array {
					self::assertTrue( $activity->complete( 1, 'failed', 'provider_unavailable' ) );
					return array(
						'status'         => 'failed',
						'outcome_code'   => 'provider_unavailable',
						'correlation_id' => str_repeat( 'c', 32 ),
					);
				}
			)
		);
		$catalog        = new ProviderSecretPolicyCatalog();
		$registry       = new ProviderRegistry( array( $provider ), $catalog );
		$secrets        = new SecretsFile( null, array(), $catalog );
		$lock           = $this->createStub( WordPressUpdaterLock::class );
		$controller     = new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				new PackageOperationService(
					$plugins,
					$themes,
					$coordinator,
					new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, $this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ), null, $lock ),
					$lock,
					new RepositorySourceGuard( new \stdClass(), $this->createStub( Database::class ) ),
					$activity
				),
				$secrets,
				activity: $activity
			),
			new ProviderSettingsPresenter( $registry, $secrets, new \RAN\Storage\CredentialUsageReader( new \stdClass(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ) ),
			activity: $activity
		);
		$blueprint      = new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/repository', 'main', null ) ) );
		$file           = $this->blueprint_archive( $blueprint );
		$preconstructed = new \DomainException( 'Preconstructed listener failure.' );
		$this->set_uploaded_blueprint( $file );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Snapshot of test-owned request data restored below.
		$previous = $_POST;
		$_POST    = array(
			'row'           => '0',
			'review_action' => 'install',
			'selected_rows' => array( '0' ),
		);
		$this->sign_row_review( $controller, $blueprint );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function () use ( $preconstructed ): void {
			throw $preconstructed;
		};
		$thrown = null;
		try {
			$controller->handle_apply();
		} catch ( \DomainException $exception ) {
			$thrown = $exception;
		} finally {
			$_POST = $previous;
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		self::assertSame( $preconstructed, $thrown );
	}

	/** @return array<string, mixed> The one completed row's facts. */
	private function assert_one_site_row( \RAN\Tests\Activity\ActivityConnection $database ): array {
		self::assertCount( 1, $database->inserted );
		$row = $database->inserted[0];
		self::assertSame(
			array( '', 'blueprint.export', 'site', 'site', '', 'core', null ),
			array( $row['provider'], $row['operation'], $row['subject_type'], $row['subject_identity'], $row['context'], $row['provenance'], $row['purpose'] )
		);
		$completions = array_values( array_filter( $database->prepared, static fn ( array $query ): bool => str_contains( $query['sql'], 'SET status =' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( array( 'succeeded', 'blueprint.exported', '', '' ), array_slice( $completions[0]['args'], 0, 4 ) );
		$facts = json_decode( (string) $completions[0]['args'][4], true );
		self::assertIsArray( $facts );
		return $facts;
	}

	/** @param array<array-key, mixed> $values */
	private function recorded_text( array $values ): string {
		$recorded = '';
		array_walk_recursive(
			$values,
			static function ( mixed $value ) use ( &$recorded ): void {
				$recorded .= is_scalar( $value ) ? "\n" . (string) $value : '';
			}
		);
		return $recorded;
	}

	private function named_package( string $type, string $identifier, string $name, string $provider = 'gh' ): BlueprintPackage {
		return new BlueprintPackage( $type, $identifier, $name, $provider, 'repository-id', 'owner/repository', 'main', null );
	}

	/** @return list<string> */
	private function record_export( PackageBlueprint $blueprint, \RAN\Tests\Activity\ActivityConnection $database ): array {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$controller                              = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			( new ReflectionClass( PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			activity: new \RAN\Activity\ActivityStore( $database, 'test_activity' )
		);
		$this->start_log_capture();
		try {
			( new ReflectionClass( PortabilityController::class ) )->getMethod( 'record_export' )->invoke( $controller, $blueprint );
			return $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	private function export_credential( string $provider, string $label, string $secret, string $type, string $identifier ): BlueprintCredential {
		return new BlueprintCredential(
			$provider,
			$label,
			'api-key',
			array(),
			$secret,
			array(
				array(
					'type'       => $type,
					'identifier' => $identifier,
				),
			)
		);
	}

	public function test_a_refused_export_password_logs_only_its_step(): void {
		$_POST['packages']              = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']       = 'json';
		$_POST['credentials']           = array( 'gh' => array( 'valid-profile' ) );
		$_POST['password']              = 'marker-password-one';
		$_POST['password_confirmation'] = 'marker-password-two';

		$this->start_log_capture();
		try {
			$result = $this->export_controller()->handle_export();
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame( 400, $result['status'] );
		self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"password","http_status":"400"}' ), $lines );
		self::assertSame( array(), $this->export_activity?->inserted );
	}

	public function test_credential_export_needs_secret_authority_and_a_valid_password_before_secrets_are_read(): void {
		$_POST['packages']                                    = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']                             = 'json';
		$_POST['credentials']                                 = array( 'gh' => array( 'valid-profile' ) );
		$_POST['password']                                    = 'too-short-password';
		$_POST['password_confirmation']                       = 'too-short-password';
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );

		$result = $this->export_controller()->handle_export();
		self::assertSame( 403, $result['status'] );
		self::assertSame( 'You do not have permission to export repository credentials.', $result['data']['message'] );
		self::assertSame( array(), $this->export_activity?->inserted );

		// With authority, a weak password is refused before the exporter reads unavailable secret storage (409).
		unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		$result = $this->export_controller()->handle_export();
		self::assertSame( 400, $result['status'] );
		self::assertSame( 'Password is too short or too simple.', $result['data']['message'] );

		// Package-only export keeps working without that authority; it fails later, at the stubbed archive read.
		unset( $_POST['credentials'], $_POST['password'], $_POST['password_confirmation'] );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$GLOBALS['ran_booster_repository_admin_file_read']    = false;
		self::assertSame( 500, $this->export_controller()->handle_export()['status'] );
	}

	public function test_missing_sodium_refuses_selected_credentials_before_reading_the_store(): void {
		$_POST['packages']              = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']       = 'json';
		$_POST['credentials']           = array( 'gh' => array( 'valid-profile' ) );
		$_POST['password']              = 'correct-horse-battery-staple';
		$_POST['password_confirmation'] = 'correct-horse-battery-staple';
		$secrets                        = new PortabilityReadinessSpySecretsFile( false );
		$controller                     = $this->export_controller( $secrets );

		$this->start_log_capture();
		$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		try {
			$result = $controller->handle_export();
			self::assertSame( 503, $result['status'] );
			self::assertSame( 'Enable the PHP Sodium extension to use Blueprints that include credentials.', $result['data']['message'] );
			self::assertSame( array( '[ran-booster] Blueprint archive refused. {"operation":"portability_archive","outcome_code":"sealing_unavailable"}' ), $this->captured_log_lines() );
			self::assertSame( 0, $secrets->readiness_checks );
			self::assertSame( array(), $secrets->material_reads );
		} finally {
			unset( $GLOBALS['ran_booster_test_without_blueprint_sodium'] );
			$this->stop_log_capture();
		}
		self::assertSame( 409, $controller->handle_export()['status'] );
		self::assertSame( 1, $secrets->readiness_checks );
	}

	#[DataProvider( 'actionable_archive_refusals' )]
	public function test_preview_and_apply_explain_actionable_archive_refusals( bool $legacy, string $message ): void {
		$file = $this->blueprint_archive( $this->credential_blueprint(), 'correct-horse-battery-staple' );
		try {
			if ( $legacy ) {
				if ( ! \ZipArchive::isEncryptionMethodSupported( \ZipArchive::EM_AES_256, true ) ) {
					self::markTestSkipped( 'This libzip cannot write an AES-256 fixture.' );
				}
				$zip = new \ZipArchive();
				self::assertTrue( $zip->open( $file, \ZipArchive::OVERWRITE ) );
				self::assertTrue( $zip->addFromString( BlueprintArchive::ENTRY, '{}' ) );
				self::assertTrue( $zip->setEncryptionName( BlueprintArchive::ENTRY, \ZipArchive::EM_AES_256, 'archive-test-password' ) );
				self::assertTrue( $zip->close() );
			} else {
				$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
			}
			$this->set_uploaded_blueprint( $file );
			$_POST['row'] = '0';
			$controller   = $this->export_controller();
			$preview      = $controller->handle_preview();
			$apply        = $controller->handle_apply();
			self::assertSame(
				array(
					'success' => false,
					'data'    => array( 'message' => $message ),
					'status'  => 400,
				),
				$preview
			);
			self::assertSame(
				array(
					'success' => true,
					'data'    => array(
						'status'  => 'failed',
						'message' => $message,
					),
				),
				$apply
			);
		} finally {
			unset( $GLOBALS['ran_booster_test_without_blueprint_sodium'] );
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the generated upload fixture.
		}
	}

	/** @return array<string,array{bool,string}> */
	public static function actionable_archive_refusals(): array {
		return array(
			'missing sodium' => array( false, 'Enable the PHP Sodium extension to use Blueprints that include credentials.' ),
			'old format'     => array( true, 'This Blueprint uses an older format and must be exported again.' ),
		);
	}

	public function test_credential_import_needs_secret_authority_and_allowed_file_changes(): void {
		$controller = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			( new ReflectionClass( PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
		);
		$file       = $this->blueprint_archive( $this->credential_blueprint(), 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$_POST['row']                  = '0';
		$_POST['review_action']        = 'install';
		$_POST['password']             = 'correct-horse-battery-staple';
		$_POST['credential_decisions'] = array( array( 'action' => 'import' ) );

		$cases = array(
			'credential_authority_missing'          => array( false, true, array( 'action' => 'import' ) ),
			'file_mods_disallowed'                  => array( true, false, array( 'action' => 'import' ) ),
			'saved target without secret authority' => array(
				false,
				true,
				array(
					'action'    => 'target',
					'target_id' => 'saved-profile',
				),
			),
		);
		$this->start_log_capture();
		try {
			foreach ( $cases as list( $authority, $file_mods, $decision ) ) {
				$GLOBALS['ran_booster_repository_admin_capabilities']    = array( 'activate_plugins' => $authority );
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods;
				$_POST['credential_decisions']                           = array( $decision );
				$result = $controller->handle_apply();
				self::assertSame( 403, $result['status'] );
				self::assertSame( 'You cannot use or import repository credentials on this site. Choose another credential decision.', $result['data']['message'] );
			}
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}
		foreach ( array( 'credential_authority_missing', 'file_mods_disallowed', 'credential_authority_missing' ) as $index => $code ) {
			self::assertSame( '[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"' . $code . '"}', $lines[ $index ] ?? null );
		}
	}

	public function test_preview_choices_that_use_a_credential_need_secret_authority(): void {
		$file = $this->blueprint_archive( $this->credential_blueprint(), 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$_POST['password']                                    = 'correct-horse-battery-staple';
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		// File changes stay off throughout: Preview writes nothing, so only the secret authority applies.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );
		$this->start_log_capture();
		try {
			$outcomes = array();
			foreach ( array(
				array(),
				array( array( 'action' => 'leave' ) ),
				array( array( 'action' => 'import' ) ),
				array(
					array(
						'action'    => 'target',
						'target_id' => 'saved-profile',
					),
				),
			) as $decisions ) {
				$_POST['credential_decisions'] = $decisions;
				$result                        = $controller->handle_preview();
				$outcomes[]                    = $result['success'] ? 200 : $result['status'];
			}
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		self::assertSame( array( 200, 200, 403, 403 ), $outcomes );
		self::assertSame( array_fill( 0, 2, '[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"credential_authority_missing"}' ), $lines );
	}

	public function test_native_preview_lookup_decisions_require_credential_authority(): void {
		$package   = $this->blueprint_package();
		$blueprint = new PackageBlueprint(
			array( $package ),
			array(
				new BlueprintCredential(
					'gh',
					'Dual-use lookup credential',
					'classic',
					array(),
					'sentinel-portability-token',
					array(
						array(
							'type'       => $package->type,
							'identifier' => $package->identifier,
						),
					),
					true
				),
			)
		);
		$file      = $this->blueprint_archive( $blueprint, 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$previous_method           = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) );

		$this->start_log_capture();
		try {
			$preview = static function ( array $lookup_decision ) use ( $controller ): array {
				$_POST = array(
					'action'               => PortabilityController::PREVIEW_ACTION,
					'preview_nonce'        => 'preview-nonce',
					'password'             => 'correct-horse-battery-staple',
					// A LEAVE package decision at ordinal 0 must not shadow a non-LEAVE lookup decision at ordinal 0.
					'credential_decisions' => array(
						0 => array(
							'action'    => 'leave',
							'target_id' => '',
						),
					),
					'lookup_decisions'     => array( 0 => $lookup_decision ),
				);

				return $controller->handle_native_request();
			};

			$cases = array(
				'leave'  => array(
					'action'    => 'leave',
					'target_id' => '',
					'expected'  => '',
				),
				'import' => array(
					'action'    => 'import',
					'target_id' => '',
					'expected'  => '',
				),
				'target' => array(
					'action'    => 'target',
					'target_id' => 'saved-profile',
					'expected'  => '',
				),
			);

			$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
			$without = array_map( $preview, $cases );
			$lines   = $this->captured_log_lines();

			// With CredentialAuthority, both import and saved-target lookup review decisions succeed even when file mods are disabled.
			$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => true );
			$with = array(
				'import' => $preview( $cases['import'] ),
				'target' => $preview( $cases['target'] ),
			);
		} finally {
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			if ( null === $previous_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $previous_method;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		self::assertSame( 'Blueprint reviewed.', $without['leave']['portability_native_preview_message'] ?? null );
		self::assertArrayNotHasKey( 'portability_native_preview_error', $without['leave'] );
		self::assertSame( 'You cannot use or import repository credentials on this site. Choose another credential decision.', $without['import']['portability_native_preview_error'] ?? null );
		self::assertSame( 'You cannot use or import repository credentials on this site. Choose another credential decision.', $without['target']['portability_native_preview_error'] ?? null );
		self::assertSame( array_fill( 0, 2, '[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"credential_authority_missing"}' ), $lines );

		foreach ( array( 'import', 'target' ) as $name ) {
			self::assertSame( 'Blueprint reviewed.', $with[ $name ]['portability_native_preview_message'] ?? null );
			self::assertArrayNotHasKey( 'portability_native_preview_error', $with[ $name ] );
		}
	}

	public function test_package_only_row_applies_without_touching_another_rows_credential_choice(): void {
		// Each Apply submits every row's choices; a saved target on the credential row neither blocks nor is read for a package-only row.
		$credential = $this->credential_blueprint();
		$blueprint  = new PackageBlueprint( array( $credential->packages[0], $this->blueprint_package( 'theme' ) ), $credential->credentials );
		$file       = $this->blueprint_archive( $blueprint, 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$_POST['row']                  = '1';
		$_POST['review_action']        = 'adopt';
		$_POST['password']             = 'correct-horse-battery-staple';
		$_POST['credential_decisions'] = array(
			array(
				'action'    => 'target',
				'target_id' => 'saved-profile',
			),
		);
		$secrets                       = new PortabilityReadinessSpySecretsFile( true );
		try {
			$controller = $this->preview_controller( $secrets, true, 'theme', provider: $provider );
			$this->sign_row_review( $controller, $blueprint );
			$result = $controller->handle_apply();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
		self::assertSame( 'skipped', $result['data']['status'] );
		self::assertSame( array(), $secrets->material_reads );
		self::assertSame( 0, $secrets->temporary_credential_uses );
		self::assertSame( 0, $secrets->import_calls );
	}

	public function test_export_refuses_an_unavailable_temporary_root_without_staging_elsewhere(): void {
		$_POST['packages']                                 = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']                          = 'json';
		$GLOBALS['ran_booster_repository_admin_file_read'] = false;
		unset( $GLOBALS['ran_booster_repository_admin_temporary_files'] );
		$roots      = array( sys_get_temp_dir() . '/ran-booster-missing-' . bin2hex( random_bytes( 4 ) ) . '/' );
		$restricted = array();
		foreach ( array( 0500, 0600 ) as $mode ) {
			$directory = sys_get_temp_dir() . '/ran-booster-restricted-' . bin2hex( random_bytes( 4 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native restricted fixture directory; no WordPress filesystem is loaded.
			self::assertTrue( mkdir( $directory, $mode ) );
			$restricted[] = $directory;
		}
		// A root user ignores these modes, so the restricted cases apply only where they really restrict: read-only, then writable but not searchable.
		if ( ! is_writable( $restricted[0] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Native fixture probe.
			$roots[] = $restricted[0] . '/';
		}
		if ( ! is_readable( $restricted[1] . '/.' ) ) {
			$roots[] = $restricted[1] . '/';
		}
		$missing_target = sys_get_temp_dir() . '/blueprint-missing-target-' . bin2hex( random_bytes( 4 ) );
		$link           = sys_get_temp_dir() . '/blueprint-broken-root-link-' . bin2hex( random_bytes( 4 ) );
		self::assertTrue( symlink( $missing_target, $link ) );
		$roots[] = $link . '/';
		$shared  = sys_get_temp_dir() . '/blueprint-unsafe-root';
		self::assertTrue( mkdir( $shared, 0700 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a root with controlled permissions.
		self::assertTrue( chmod( $shared, 0777 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Models a shared root without the sticky bit.
		$roots[] = $shared;
		$notices = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Checks that staging failures do not leak native paths in PHP warnings.
		set_error_handler(
			static function ( int $level, string $message ) use ( &$notices ): bool {
				$notices[] = $level . ':' . $message;
				return true;
			},
			E_NOTICE | E_WARNING
		);
		$this->start_log_capture();
		try {
			foreach ( $roots as $root ) {
				$GLOBALS['ran_booster_repository_admin_temp_dir'] = $root;
				$result = $this->export_controller()->handle_export();
				self::assertSame( array( 500, 'Booster could not create the Blueprint ZIP. Try again.' ), array( $result['status'], $result['data']['message'] ) );
			}
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			restore_error_handler();
			unset( $GLOBALS['ran_booster_repository_admin_temp_dir'] );
			unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes only the fixture symlink.
			rmdir( $shared ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only the fixture directory.
			foreach ( $restricted as $directory ) {
				rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes this test's own directory.
			}
		}

		self::assertSame( array_fill( 0, count( $roots ), '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"temp_dir","http_status":"500"}' ), $lines );
		self::assertSame( array(), $notices );
	}

	public function test_export_stages_under_canonical_target_for_symlinked_temp_root(): void {
		$target = sys_get_temp_dir() . '/ran-booster-canonical-root-' . bin2hex( random_bytes( 4 ) );
		$alias  = sys_get_temp_dir() . '/ran-booster-alias-root-' . bin2hex( random_bytes( 4 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a private canonical staging root fixture.
		self::assertTrue( mkdir( $target, 0700 ) );
		self::assertTrue( symlink( $target, $alias ) );
		$canonical = realpath( $target );
		self::assertIsString( $canonical );
		$staged_dir = '';
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package() ) );
		$controller = $this->export_controller();
		$method     = ( new ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
		$step       = 'temp_dir';
		$GLOBALS['ran_booster_repository_admin_temp_dir']  = $alias . '/';
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir = dirname( $path );
			return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only this test's temporary ZIP fixture.
		};
		try {
			$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
			self::assertIsString( $bytes );
			self::assertStringStartsWith( 'PK', $bytes );
			self::assertSame( $canonical, dirname( $staged_dir ) );
			self::assertDirectoryDoesNotExist( $staged_dir );
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_temp_dir'], $GLOBALS['ran_booster_repository_admin_file_read'] );
			unlink( $alias ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes only this test's fixture symlink.
			rmdir( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's fixture directory.
		}
	}

	public function test_export_succeeds_under_site_scoped_open_basedir(): void {
		$outer = sys_get_temp_dir() . '/ran-booster-open-basedir-' . bin2hex( random_bytes( 4 ) );
		$root  = $outer . '/site-tmp';
		$space = $outer . '/site-tmp ';
		$bad   = $root . '/unsafe-777';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates isolated open_basedir fixture roots.
		self::assertTrue( mkdir( $root, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates an open_basedir root whose name ends in a space.
		self::assertTrue( mkdir( $space, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates an unsafe child root inside open_basedir.
		self::assertTrue( mkdir( $bad, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Models a world-writable non-sticky root inside open_basedir.
		self::assertTrue( chmod( $bad, 0777 ) );
		$canonical_root  = realpath( $root );
		$canonical_space = realpath( $space );
		$repo_root       = realpath( dirname( __DIR__, 2 ) );
		self::assertIsString( $canonical_root );
		self::assertIsString( $canonical_space );
		self::assertIsString( $repo_root );
		$probe = <<<'PHP'
namespace RAN\Admin {
	function get_temp_dir(): string {
		return $GLOBALS['probe_temp_dir'];
	}
}
namespace {
	$warnings = array();
	set_error_handler(
		static function ( int $level, string $message ) use ( &$warnings ): bool {
			$warnings[] = $level . ':' . $message;
			return true;
		},
		E_WARNING | E_NOTICE
	);
	require $argv[1] . '/vendor/autoload.php';
	$blueprint = new \RAN\Portability\PackageBlueprint(
		array(
			new \RAN\Portability\BlueprintPackage(
				'plugin',
				'example/example.php',
				'Example',
				'gh',
				'R_example',
				'owner/example',
				'main',
				null
			),
		)
	);
	$controller = new \RAN\Admin\PortabilityController(
		( new \ReflectionClass( \RAN\Portability\ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
		new \RAN\Portability\BlueprintArchive(),
		( new \ReflectionClass( \RAN\Portability\PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
		( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
	);
	$method = ( new \ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
	$GLOBALS['probe_temp_dir'] = $argv[2] . '/';
	$step = 'temp_dir';
	$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
	$ok = is_string( $bytes ) && str_starts_with( $bytes, 'PK' ) && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	$GLOBALS['probe_temp_dir'] = $argv[4] . '/';
	$space_step = 'temp_dir';
	$space_bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$space_step ) );
	$space_ok = is_string( $space_bytes ) && str_starts_with( $space_bytes, 'PK' ) && array() === glob( $argv[4] . '/ran-booster-blueprint-*' );
	$GLOBALS['probe_temp_dir'] = $argv[3] . '/';
	$bad_step = 'temp_dir';
	$bad_refused = false;
	try {
		$method->invokeArgs( $controller, array( $blueprint, null, &$bad_step ) );
	} catch ( \InvalidArgumentException ) {
		$bad_refused = 'temp_dir' === $bad_step;
	}
	echo json_encode(
		array(
			'ok'          => $ok,
			'space_ok'    => $space_ok,
			'bad_refused' => $bad_refused,
			'warnings'    => $warnings,
		)
	);
}
PHP;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Real PHP open_basedir enforcement must run in a child process so PHPUnit's own temp directory stays writable.
			$process = proc_open(
				array(
					PHP_BINARY,
					'-d',
					'open_basedir=' . $canonical_root . PATH_SEPARATOR . $canonical_space . PATH_SEPARATOR . $repo_root,
					'-r',
					$probe,
					'--',
					$repo_root,
					$canonical_root,
					$bad,
					$canonical_space,
				),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes,
				$repo_root
			);
			self::assertIsResource( $process );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[2] );
			$exit = proc_close( $process );
			self::assertSame( 0, $exit, (string) $stderr );
			self::assertSame( '', (string) $stderr );
			self::assertSame(
				array(
					'ok'          => true,
					'space_ok'    => true,
					'bad_refused' => true,
					'warnings'    => array(),
				),
				json_decode( (string) $stdout, true, 4, JSON_THROW_ON_ERROR )
			);
		} finally {
			rmdir( $bad ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's unsafe child directory.
			rmdir( $canonical_space ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's trailing-space temp root.
			rmdir( $canonical_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's allowed temp root.
			rmdir( $outer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's outer fixture directory.
		}
	}

	public function test_export_evaluates_configured_posix_root_instead_of_discarding_slash(): void {
		$repo_root = realpath( dirname( __DIR__, 2 ) );
		self::assertIsString( $repo_root );
		$probe = <<<'PHP'
namespace RAN\Admin {
	function get_temp_dir(): string {
		return '/';
	}

	/** @return array<int|string, int>|false */
	function lstat( string $path ): array|false {
		$GLOBALS['probe_lstats'][] = $path;
		return \lstat( $path );
	}

	function mkdir( string $directory, int $permissions = 0777, bool $recursive = false ): bool {
		unset( $permissions, $recursive );
		$GLOBALS['probe_mkdirs'][] = $directory;
		return false;
	}
}
namespace {
	require $argv[1] . '/vendor/autoload.php';
	$GLOBALS['probe_lstats'] = array();
	$GLOBALS['probe_mkdirs'] = array();
	$blueprint = new \RAN\Portability\PackageBlueprint(
		array(
			new \RAN\Portability\BlueprintPackage(
				'plugin',
				'example/example.php',
				'Example',
				'gh',
				'R_example',
				'owner/example',
				'main',
				null
			),
		)
	);
	$controller = new \RAN\Admin\PortabilityController(
		( new \ReflectionClass( \RAN\Portability\ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
		new \RAN\Portability\BlueprintArchive(),
		( new \ReflectionClass( \RAN\Portability\PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
		( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
	);
	$method = ( new \ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
	$step   = 'temp_dir';
	$failed = false;
	try {
		$method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
	} catch ( \InvalidArgumentException ) {
		$failed = 'temp_dir' === $step;
	}
	echo json_encode(
		array(
			'failed'            => $failed,
			'lstats'            => $GLOBALS['probe_lstats'],
			'mkdir_single_root' => 1 === count( $GLOBALS['probe_mkdirs'] )
				&& 1 === preg_match( '/^\/ran-booster-blueprint-[0-9a-f]{32}$/D', $GLOBALS['probe_mkdirs'][0] ),
		)
	);
}
PHP;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Verifies configured POSIX root handling in an isolated child process without touching /.
		$process = proc_open(
			array(
				PHP_BINARY,
				'-r',
				$probe,
				'--',
				$repo_root,
			),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$repo_root
		);
		self::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[2] );
		$exit = proc_close( $process );
		self::assertSame( 0, $exit, (string) $stderr );
		self::assertSame( '', (string) $stderr );
		self::assertSame(
			array(
				'failed'            => true,
				'lstats'            => array( '/' ),
				'mkdir_single_root' => true,
			),
			json_decode( (string) $stdout, true, 4, JSON_THROW_ON_ERROR )
		);
	}

	public function test_export_preserves_literal_posix_backslash_in_root_and_open_basedir(): void {
		if ( 'Windows' === PHP_OS_FAMILY || '\\' === DIRECTORY_SEPARATOR ) {
			self::markTestSkipped( 'Backslash is a path separator on Windows.' );
		}
		$outer     = sys_get_temp_dir() . '/ran-booster-backslash-' . bin2hex( random_bytes( 4 ) );
		$sibling   = $outer . '/ending';
		$backslash = $outer . '/ending\\';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates isolated sibling and trailing-backslash fixture roots.
		self::assertTrue( mkdir( $sibling, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a POSIX root whose name literally ends in a backslash.
		self::assertTrue( mkdir( $backslash, 0700 ) );
		$canonical_backslash = realpath( $backslash );
		$canonical_sibling   = realpath( $sibling );
		$repo_root           = realpath( dirname( __DIR__, 2 ) );
		self::assertIsString( $canonical_backslash );
		self::assertIsString( $canonical_sibling );
		self::assertIsString( $repo_root );
		$staged_dir = '';
		$blueprint  = new PackageBlueprint( array( $this->blueprint_package() ) );
		$controller = $this->export_controller();
		$method     = ( new ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
		$step       = 'temp_dir';
		$GLOBALS['ran_booster_repository_admin_temp_dir']  = $backslash . '/';
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir = dirname( $path );
			return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only this test's temporary ZIP fixture.
		};
		$probe            = <<<'PHP'
namespace RAN\Admin {
	function get_temp_dir(): string {
		// Mirror WordPress Core's trailingslashit( WP_TEMP_DIR ) behavior, which strips a literal trailing backslash.
		return rtrim( (string) constant( 'WP_TEMP_DIR' ), '/\\' ) . '/';
	}

	function file_get_contents( string $filename ): string|false {
		$GLOBALS['probe_observed_archive'] = array(
			'exists' => is_file( $filename ),
			'file'   => $filename,
			'dir'    => dirname( $filename ),
			'parent' => dirname( dirname( $filename ) ),
		);
		return \file_get_contents( $filename );
	}
}
namespace {
	define( 'WP_TEMP_DIR', $argv[2] );
	require $argv[1] . '/vendor/autoload.php';
	$blueprint = new \RAN\Portability\PackageBlueprint(
		array(
			new \RAN\Portability\BlueprintPackage(
				'plugin',
				'example/example.php',
				'Example',
				'gh',
				'R_example',
				'owner/example',
				'main',
				null
			),
		)
	);
	$controller = new \RAN\Admin\PortabilityController(
		( new \ReflectionClass( \RAN\Portability\ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
		new \RAN\Portability\BlueprintArchive(),
		( new \ReflectionClass( \RAN\Portability\PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
		( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
	);
	$method = ( new \ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
	$wp_temp_stripped = ( $argv[3] . '/' ) === \RAN\Admin\get_temp_dir();
	$step  = 'temp_dir';
	$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
	$observed     = $GLOBALS['probe_observed_archive'] ?? array();
	$root_entries = array_values( array_diff( (array) scandir( $argv[2] ), array( '.', '..' ) ) );
	echo json_encode(
		array(
			'wp_temp_stripped' => $wp_temp_stripped,
			'archive_existed'  => true === ( $observed['exists'] ?? false ),
			'archive_parent'   => $observed['parent'] ?? '',
			'observed_removed' => '' !== ( $observed['file'] ?? '' ) && ! file_exists( $observed['file'] ) && ! is_dir( $observed['dir'] ),
			'ok'               => is_string( $bytes ) && str_starts_with( $bytes, 'PK' ),
			'root_clean'       => array() === $root_entries,
		)
	);
}
PHP;
		$precedence_probe = <<<'PHP'
namespace RAN\Admin {
	function get_temp_dir(): string {
		if ( function_exists( 'sys_get_temp_dir' ) ) {
			$temp = sys_get_temp_dir();
			if ( is_dir( $temp ) && is_writable( $temp ) ) {
				return rtrim( $temp, '/\\' ) . '/';
			}
		}
		$temp = ini_get( 'upload_tmp_dir' );
		if ( is_string( $temp ) && is_dir( $temp ) && is_writable( $temp ) ) {
			return rtrim( $temp, '/\\' ) . '/';
		}
		return '/tmp/';
	}

	function file_get_contents( string $filename ): string|false {
		$GLOBALS['probe_observed_archive'] = array(
			'exists' => is_file( $filename ),
			'file'   => $filename,
			'dir'    => dirname( $filename ),
			'parent' => dirname( dirname( $filename ) ),
		);
		return \file_get_contents( $filename );
	}
}
namespace {
	require $argv[1] . '/vendor/autoload.php';
	$blueprint = new \RAN\Portability\PackageBlueprint(
		array(
			new \RAN\Portability\BlueprintPackage(
				'plugin',
				'example/example.php',
				'Example',
				'gh',
				'R_example',
				'owner/example',
				'main',
				null
			),
		)
	);
	$controller = new \RAN\Admin\PortabilityController(
		( new \ReflectionClass( \RAN\Portability\ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
		new \RAN\Portability\BlueprintArchive(),
		( new \ReflectionClass( \RAN\Portability\PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
		( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
	);
	$method   = ( new \ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
	$step     = 'temp_dir';
	$bytes    = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
	$observed = $GLOBALS['probe_observed_archive'] ?? array();
	echo json_encode(
		array(
			'ok'               => is_string( $bytes ) && str_starts_with( $bytes, 'PK' ),
			'archive_existed'  => true === ( $observed['exists'] ?? false ),
			'archive_parent'   => $observed['parent'] ?? '',
			'observed_removed' => '' !== ( $observed['file'] ?? '' ) && ! file_exists( $observed['file'] ) && ! is_dir( $observed['dir'] ),
			'backslash_clean'  => array() === array_values( array_diff( (array) scandir( $argv[2] ), array( '.', '..' ) ) ),
			'sibling_clean'    => array() === array_values( array_diff( (array) scandir( $argv[3] ), array( '.', '..' ) ) ),
		)
	);
}
PHP;
		try {
			$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
			self::assertIsString( $bytes );
			self::assertStringStartsWith( 'PK', $bytes );
			self::assertSame( $canonical_backslash, dirname( $staged_dir ) );
			self::assertDirectoryDoesNotExist( $staged_dir );
			self::assertSame( array(), array_values( array_diff( (array) scandir( $canonical_backslash ), array( '.', '..' ) ) ) );
			self::assertSame( array(), array_values( array_diff( (array) scandir( $canonical_sibling ), array( '.', '..' ) ) ) );

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Verifies WP_TEMP_DIR trailing-backslash preservation under open_basedir in an isolated child process.
			$process = proc_open(
				array(
					PHP_BINARY,
					'-d',
					'open_basedir=' . $canonical_backslash . PATH_SEPARATOR . $repo_root,
					'-r',
					$probe,
					'--',
					$repo_root,
					$canonical_backslash,
					$canonical_sibling,
				),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes,
				$repo_root
			);
			self::assertIsResource( $process );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[2] );
			$exit = proc_close( $process );
			self::assertSame( 0, $exit, (string) $stderr );
			self::assertSame( '', (string) $stderr );
			self::assertSame(
				array(
					'wp_temp_stripped' => true,
					'archive_existed'  => true,
					'archive_parent'   => $canonical_backslash,
					'observed_removed' => true,
					'ok'               => true,
					'root_clean'       => true,
				),
				json_decode( (string) $stdout, true, 4, JSON_THROW_ON_ERROR )
			);
			self::assertSame( array(), array_values( array_diff( (array) scandir( $canonical_sibling ), array( '.', '..' ) ) ) );

			// Higher-priority sys_temp_dir (ending) must win over lower-priority upload_tmp_dir (ending\).
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Verifies get_temp_dir() candidate precedence in an isolated child process.
			$precedence = proc_open(
				array(
					PHP_BINARY,
					'-d',
					'sys_temp_dir=' . $canonical_sibling,
					'-d',
					'upload_tmp_dir=' . $canonical_backslash,
					'-r',
					$precedence_probe,
					'--',
					$repo_root,
					$canonical_backslash,
					$canonical_sibling,
				),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes,
				$repo_root
			);
			self::assertIsResource( $precedence );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[2] );
			$exit = proc_close( $precedence );
			self::assertSame( 0, $exit, (string) $stderr );
			self::assertSame( '', (string) $stderr );
			self::assertSame(
				array(
					'ok'               => true,
					'archive_existed'  => true,
					'archive_parent'   => $canonical_sibling,
					'observed_removed' => true,
					'backslash_clean'  => true,
					'sibling_clean'    => true,
				),
				json_decode( (string) $stdout, true, 4, JSON_THROW_ON_ERROR )
			);

			// Disabled sys_get_temp_dir must fall through cleanly to upload_tmp_dir (ending\) without undefined-function errors.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Verifies disabled sys_get_temp_dir fallback in an isolated child process.
			$disabled = proc_open(
				array(
					PHP_BINARY,
					'-d',
					'disable_functions=sys_get_temp_dir',
					'-d',
					'upload_tmp_dir=' . $canonical_backslash,
					'-r',
					$precedence_probe,
					'--',
					$repo_root,
					$canonical_backslash,
					$canonical_sibling,
				),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes,
				$repo_root
			);
			self::assertIsResource( $disabled );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[2] );
			$exit = proc_close( $disabled );
			self::assertSame( 0, $exit, (string) $stderr );
			self::assertSame( '', (string) $stderr );
			self::assertSame(
				array(
					'ok'               => true,
					'archive_existed'  => true,
					'archive_parent'   => $canonical_backslash,
					'observed_removed' => true,
					'backslash_clean'  => true,
					'sibling_clean'    => true,
				),
				json_decode( (string) $stdout, true, 4, JSON_THROW_ON_ERROR )
			);
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_temp_dir'], $GLOBALS['ran_booster_repository_admin_file_read'] );
			rmdir( $canonical_backslash ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's trailing-backslash root.
			rmdir( $canonical_sibling ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's sibling root.
			rmdir( $outer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's outer fixture directory.
		}
	}

	public function test_export_refuses_delivery_when_staging_cleanup_fails(): void {
		$_POST['packages']        = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format'] = 'json';
		$staged_dir               = '';
		$blocker                  = '';
		$warnings                 = array();
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$staged_dir, &$blocker ): string|false {
			$staged_dir = dirname( $path );
			$blocker    = $staged_dir . '/blocker';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Forces deterministic rmdir failure even when running as root.
			mkdir( $blocker, 0700 );
			return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only this test's temporary ZIP fixture.
		};
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Verifies staging cleanup warnings remain contained.
		set_error_handler(
			static function ( int $level, string $message ) use ( &$warnings ): bool {
				$warnings[] = $level . ':' . $message;
				return true;
			},
			E_NOTICE | E_WARNING
		);
		$this->start_log_capture();
		try {
			$result = $this->export_controller()->handle_export();
			self::assertSame( 500, $result['status'] );
			self::assertSame( 'Booster could not create the Blueprint ZIP. Try again.', $result['data']['message'] );
			self::assertSame( array(), $warnings );
			self::assertNotSame( '', $staged_dir );
			self::assertDirectoryExists( $staged_dir );
			self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"archive_cleanup","http_status":"500","exception_class":"InvalidArgumentException","exception_code":"0"}' ), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
			restore_error_handler();
			unset( $GLOBALS['ran_booster_repository_admin_file_read'] );
			if ( '' !== $blocker && is_dir( $blocker ) ) {
				rmdir( $blocker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes blocker so cleanup can finish.
			}
			if ( '' !== $staged_dir && is_dir( $staged_dir ) ) {
				rmdir( $staged_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleans up this test's staging directory.
			}
		}
	}

	public function test_export_reports_archive_cleanup_when_read_and_cleanup_both_fail(): void {
		$_POST['packages']        = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format'] = 'json';
		$staged_dir               = '';
		$blocker                  = '';
		$warnings                 = array();
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$staged_dir, &$blocker ): false {
			$staged_dir = dirname( $path );
			$blocker    = $staged_dir . '/blocker';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Forces deterministic cleanup failure alongside an archive read failure.
			mkdir( $blocker, 0700 );
			return false;
		};
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Verifies compound failure warnings remain contained.
		set_error_handler(
			static function ( int $level, string $message ) use ( &$warnings ): bool {
				$warnings[] = $level . ':' . $message;
				return true;
			},
			E_NOTICE | E_WARNING
		);
		$this->start_log_capture();
		try {
			$result = $this->export_controller()->handle_export();
			self::assertSame( 500, $result['status'] );
			self::assertSame( array(), $warnings );
			self::assertNotSame( '', $staged_dir );
			self::assertDirectoryExists( $staged_dir );
			self::assertSame( array( '[ran-booster] Blueprint export failed. {"operation":"portability_export","step":"archive_cleanup","http_status":"500","exception_class":"InvalidArgumentException","exception_code":"0"}' ), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
			restore_error_handler();
			unset( $GLOBALS['ran_booster_repository_admin_file_read'] );
			if ( '' !== $blocker && is_dir( $blocker ) ) {
				rmdir( $blocker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes blocker so cleanup can finish.
			}
			if ( '' !== $staged_dir && is_dir( $staged_dir ) ) {
				rmdir( $staged_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleans up this test's staging directory.
			}
		}
	}

	public function test_export_refuses_delivery_when_staging_directory_loses_private_mode_or_vanishes(): void {
		$identity = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'directory_identity_state' );
		$probe    = sys_get_temp_dir() . '/ran-booster-identity-probe-' . bin2hex( random_bytes( 4 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a real private staging directory probe.
		self::assertTrue( mkdir( $probe, 0700 ) );
		$expected = lstat( $probe );
		self::assertIsArray( $expected );
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Verifies missing-directory identity checks emit no escaping warnings.
		set_error_handler(
			static function ( int $level, string $message ) use ( &$warnings ): bool {
				$warnings[] = $level . ':' . $message;
				return true;
			},
			E_NOTICE | E_WARNING
		);
		try {
			self::assertSame( 'private', $identity->invoke( null, $probe, $expected ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Models a directory whose mode widened after creation.
			self::assertTrue( chmod( $probe, 0750 ) );
			self::assertSame( 'widened', $identity->invoke( null, $probe, $expected ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Models a vanished staging directory.
			self::assertTrue( rmdir( $probe ) );
			self::assertSame( 'mismatch', $identity->invoke( null, $probe, $expected ) );
			self::assertSame( array(), $warnings );
		} finally {
			restore_error_handler();
			if ( is_dir( $probe ) ) {
				rmdir( $probe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes probe directory on early assertion failure.
			}
		}

		$_POST['packages']                                 = array( 'plugin' => array( 'example/example.php' ) );
		$_POST['response_format']                          = 'json';
		$staged_dir                                        = '';
		$GLOBALS['ran_booster_repository_admin_file_read'] = static function ( string $path ) use ( &$staged_dir ): string|false {
			$staged_dir = dirname( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Widens permissions before delivery to confirm best-effort removal still refuses delivery.
			chmod( $staged_dir, 0750 );
			return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads only this test's temporary ZIP fixture.
		};
		try {
			$result = $this->export_controller()->handle_export();
			self::assertSame( 500, $result['status'] );
			self::assertNotSame( '', $staged_dir );
			self::assertDirectoryDoesNotExist( $staged_dir );
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_file_read'] );
			if ( '' !== $staged_dir && is_dir( $staged_dir ) ) {
				rmdir( $staged_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes staging directory on assertion failure.
			}
		}
	}

	public function test_export_enforces_root_ownership_when_posix_geteuid_is_disabled(): void {
		$root = sys_get_temp_dir() . '/ran-booster-no-posix-' . bin2hex( random_bytes( 4 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a private staging root fixture for the no-posix child process.
		self::assertTrue( mkdir( $root, 0700 ) );
		$canonical_root = realpath( $root );
		$repo_root      = realpath( dirname( __DIR__, 2 ) );
		self::assertIsString( $canonical_root );
		self::assertIsString( $repo_root );
		$probe = <<<'PHP'
namespace RAN\Admin {
	function get_temp_dir(): string {
		return $GLOBALS['probe_temp_dir'];
	}

	/** @return array<int|string, int>|false */
	function lstat( string $path ): array|false {
		$stat = \lstat( $path );
		if ( is_array( $stat ) && ( $GLOBALS['probe_foreign_root'] ?? '' ) === $path ) {
			$stat['uid'] = $stat['uid'] + 1;
		}
		return $stat;
	}
}
namespace {
	require $argv[1] . '/vendor/autoload.php';
	$blueprint = new \RAN\Portability\PackageBlueprint(
		array(
			new \RAN\Portability\BlueprintPackage(
				'plugin',
				'example/example.php',
				'Example',
				'gh',
				'R_example',
				'owner/example',
				'main',
				null
			),
		)
	);
	$controller = new \RAN\Admin\PortabilityController(
		( new \ReflectionClass( \RAN\Portability\ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
		new \RAN\Portability\BlueprintArchive(),
		( new \ReflectionClass( \RAN\Portability\PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
		( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
	);
	$method = ( new \ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
	$GLOBALS['probe_temp_dir'] = $argv[2] . '/';
	$posix_disabled = ! function_exists( 'posix_geteuid' );
	$step = 'temp_dir';
	$bytes = $method->invokeArgs( $controller, array( $blueprint, null, &$step ) );
	$owned_ok = is_string( $bytes ) && str_starts_with( $bytes, 'PK' ) && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	$GLOBALS['probe_foreign_root'] = $argv[2];
	$foreign_step = 'temp_dir';
	$foreign_refused = false;
	try {
		$method->invokeArgs( $controller, array( $blueprint, null, &$foreign_step ) );
	} catch ( \InvalidArgumentException ) {
		$foreign_refused = 'temp_dir' === $foreign_step && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	}
	echo json_encode(
		array(
			'posix_disabled'  => $posix_disabled,
			'owned_ok'        => $owned_ok,
			'foreign_refused' => $foreign_refused,
		)
	);
}
PHP;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Disabling posix_geteuid requires a child PHP process.
			$process = proc_open(
				array(
					PHP_BINARY,
					'-d',
					'disable_functions=posix_geteuid',
					'-r',
					$probe,
					'--',
					$repo_root,
					$canonical_root,
				),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes,
				$repo_root
			);
			self::assertIsResource( $process );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[2] );
			$exit = proc_close( $process );
			self::assertSame( 0, $exit, (string) $stderr );
			self::assertSame( '', (string) $stderr );
			self::assertSame(
				array(
					'posix_disabled'  => true,
					'owned_ok'        => true,
					'foreign_refused' => true,
				),
				json_decode( (string) $stdout, true, 4, JSON_THROW_ON_ERROR )
			);
		} finally {
			rmdir( $canonical_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's fixture directory.
		}
	}

	public function test_export_preserves_package_only_exports_on_windows_without_relaxing_credential_custody(): void {
		$root = sys_get_temp_dir() . '/ran-booster-win-model-' . bin2hex( random_bytes( 4 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates a fixture staging root for modeled Windows stat attributes.
		self::assertTrue( mkdir( $root, 0700 ) );
		$canonical_root = realpath( $root );
		$repo_root      = realpath( dirname( __DIR__, 2 ) );
		self::assertIsString( $canonical_root );
		self::assertIsString( $repo_root );
		$probe = <<<'PHP'
namespace RAN\Admin {
	function get_temp_dir(): string {
		return $GLOBALS['probe_temp_dir'];
	}

	/** @return array<int|string, int>|false */
	function lstat( string $path ): array|false {
		if ( ( $GLOBALS['probe_unstatable_parent'] ?? '' ) === $path ) {
			return false;
		}
		$stat = \lstat( $path );
		if ( is_array( $stat ) && 0040000 === ( $stat['mode'] & 0170000 ) ) {
			// Model PHP 8.5 Win32 ioutil.c stat output: writable directories always report 0040777 and uid 0.
			$stat['mode'] = 0040777;
			$stat['uid']  = 0;
			if ( ! empty( $GLOBALS['probe_zero_identity'] ) && str_contains( basename( $path ), 'ran-booster-blueprint-' ) ) {
				$stat['dev'] = 0;
				$stat['ino'] = 0;
			}
		}
		return $stat;
	}
}
namespace {
	require $argv[1] . '/vendor/autoload.php';
	$package = new \RAN\Portability\BlueprintPackage(
		'plugin',
		'example/example.php',
		'Example',
		'gh',
		'R_example',
		'owner/example',
		'main',
		null
	);
	$credential = new \RAN\Portability\BlueprintCredential(
		'gh',
		'Token',
		'token',
		array(),
		'secret-value-for-test',
		array(
			array(
				'type'       => 'plugin',
				'identifier' => 'example/example.php',
			),
		)
	);
	$package_only   = new \RAN\Portability\PackageBlueprint( array( $package ) );
	$with_creds     = new \RAN\Portability\PackageBlueprint( array( $package ), array( $credential ) );
	$controller     = new \RAN\Admin\PortabilityController(
		( new \ReflectionClass( \RAN\Portability\ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
		new \RAN\Portability\BlueprintArchive(),
		( new \ReflectionClass( \RAN\Portability\PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
		( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
	);
	$method = ( new \ReflectionClass( $controller ) )->getMethod( 'staged_export_bytes' );
	$GLOBALS['probe_temp_dir'] = $argv[2] . '/';

	$win_pkg_step = 'temp_dir';
	$GLOBALS['probe_unstatable_parent'] = dirname( $argv[2] );
	$bytes = $method->invokeArgs( $controller, array( $package_only, null, &$win_pkg_step, true ) );
	$win_package_only_ok = is_string( $bytes ) && str_starts_with( $bytes, 'PK' ) && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	unset( $GLOBALS['probe_unstatable_parent'] );

	$GLOBALS['probe_zero_identity'] = true;
	$win_zero_step = 'temp_dir';
	$win_zero_refused = false;
	try {
		$method->invokeArgs( $controller, array( $package_only, null, &$win_zero_step, true ) );
	} catch ( \InvalidArgumentException ) {
		$win_zero_refused = 'temp_dir' === $win_zero_step && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	}
	$identity = ( new \ReflectionClass( \RAN\Admin\PortabilityController::class ) )->getMethod( 'directory_identity_state' );
	$win_zero_state_mismatch = 'mismatch' === $identity->invoke(
		null,
		$argv[2],
		array(
			'dev'  => 0,
			'ino'  => 0,
			'uid'  => 0,
			'mode' => 0040777,
		),
		false
	);
	unset( $GLOBALS['probe_zero_identity'] );

	$win_cred_step = 'temp_dir';
	$win_creds_refused = false;
	try {
		$method->invokeArgs( $controller, array( $with_creds, 'correct-horse-battery-staple', &$win_cred_step, true ) );
	} catch ( \InvalidArgumentException ) {
		$win_creds_refused = 'temp_dir' === $win_cred_step && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	}

	$posix_step = 'temp_dir';
	$posix_777_refused = false;
	try {
		$method->invokeArgs( $controller, array( $package_only, null, &$posix_step, false ) );
	} catch ( \InvalidArgumentException ) {
		$posix_777_refused = 'temp_dir' === $posix_step && array() === glob( $argv[2] . '/ran-booster-blueprint-*' );
	}

	echo json_encode(
		array(
			'win_package_only_ok'     => $win_package_only_ok,
			'win_zero_refused'        => $win_zero_refused,
			'win_zero_state_mismatch' => $win_zero_state_mismatch,
			'win_creds_refused'       => $win_creds_refused,
			'posix_777_refused'       => $posix_777_refused,
		)
	);
}
PHP;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Modeled Windows stat attributes run in an isolated child PHP process.
			$process = proc_open(
				array(
					PHP_BINARY,
					'-r',
					$probe,
					'--',
					$repo_root,
					$canonical_root,
				),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes,
				$repo_root
			);
			self::assertIsResource( $process );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
			fclose( $pipes[2] );
			$exit = proc_close( $process );
			self::assertSame( 0, $exit, (string) $stderr );
			self::assertSame( '', (string) $stderr );
			self::assertSame(
				array(
					'win_package_only_ok'     => true,
					'win_zero_refused'        => true,
					'win_zero_state_mismatch' => true,
					'win_creds_refused'       => true,
					'posix_777_refused'       => true,
				),
				json_decode( (string) $stdout, true, 4, JSON_THROW_ON_ERROR )
			);
		} finally {
			rmdir( $canonical_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only this test's fixture directory.
		}
	}

	public function test_malformed_sealed_entry_without_sodium_returns_generic_refusal(): void {
		$file = sys_get_temp_dir() . '/ran-booster-malformed-sealed-' . bin2hex( random_bytes( 4 ) ) . '.zip';
		$zip  = new \ZipArchive();
		self::assertTrue( $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( BlueprintArchive::SEALED_ENTRY, '{}' ) );
		self::assertTrue( $zip->close() );
		$GLOBALS['ran_booster_test_without_blueprint_sodium'] = true;
		try {
			$this->set_uploaded_blueprint( $file );
			$_POST['row'] = '0';
			$controller   = $this->export_controller();
			self::assertSame( 'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.', $controller->handle_preview()['data']['message'] );
			self::assertSame( 'Booster could not apply this package. Review the Blueprint again and check repository access.', $controller->handle_apply()['data']['message'] );
		} finally {
			unset( $GLOBALS['ran_booster_test_without_blueprint_sodium'] );
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes this test's temporary ZIP fixture.
		}
	}

	#[DataProvider( 'invalid_credential_selections' )]
	public function test_export_rejects_malformed_credential_selections( mixed $selection ): void {
		$_POST['credentials'] = $selection;
		$this->expectException( InvalidArgumentException::class );
		$this->selected_credentials();
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalid_credential_selections(): iterable {
		yield 'scalar root' => array( 'gh' );
		yield 'invalid provider' => array( array( 'GitHub' => array( 'valid-profile' ) ) );
		yield 'scalar provider selection' => array( array( 'gh' => 'valid-profile' ) );
		yield 'empty provider selection' => array( array( 'gh' => array() ) );
		yield 'associative provider selection' => array( array( 'gh' => array( 'profile' => 'valid-profile' ) ) );
		yield 'constant profile' => array( array( 'gh' => array( SecretsFile::CONSTANT_PROFILE ) ) );
		yield 'malformed profile' => array( array( 'gh' => array( 'invalid profile' ) ) );
		yield 'duplicate profile' => array( array( 'gh' => array( 'valid-profile', 'valid-profile' ) ) );
		yield 'over bound' => array( array( 'gh' => array_map( static fn ( int $index ): string => 'profile_' . $index, range( 0, PackageBlueprint::MAX_CREDENTIALS ) ) ) );
	}

	/** @return array<string, array{\Throwable, string, ?string, ?string}> */
	public static function apply_failure_cases(): array {
		try {
			PackageMutationResult::conflict(
				operation: PackageStorageOperation::INSERT,
				diagnostic_id: 'ran_booster_storage_adoption_conflict',
				message: 'Booster found existing package management data. No package changes were made.'
			)->require_success();
			throw new \LogicException( 'Expected PackageStorageFailure.' );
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
	public function test_apply_failure_maps_safe_messages_and_categories_without_exposing_raw_errors(
		\Throwable $failure,
		string $expected_message_fragment,
		?string $expected_category,
		?string $forbidden_fragment
	): void {
		$result = $this->apply_failure( $failure );

		self::assertSame( 'failed', $result['status'] );
		self::assertStringContainsString( $expected_message_fragment, $result['message'] );
		if ( null !== $expected_category ) {
			self::assertSame( $expected_category, $result['category'] ?? null );
		}
		if ( null !== $forbidden_fragment ) {
			self::assertStringNotContainsString( $forbidden_fragment, $result['message'] );
		}
	}

	public function test_portability_apply_canary_never_enters_the_json_result_or_debug_capture(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-portability-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Focused temporary-file tests exercise the native archive and debug-capture boundaries.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture(
			$directory . '/secrets.json',
			static fn(): int => strtotime( '2026-08-08T12:00:00Z' )
		);
		$capture->start();
		BoosterLogger::configure_capture( $capture );

		try {
			$result = $this->apply_failure( new RuntimeException( 'portability-apply-secret-canary', 73 ) );
			$json   = (string) wp_json_encode( $result );
			$line   = $capture->snapshot()['entries'][0]['line'];

			self::assertStringNotContainsString( 'portability-apply-secret-canary', $json );
			self::assertStringNotContainsString( 'portability-apply-secret-canary', $line );
			self::assertStringContainsString( '"operation":"portability_apply"', $line );
			self::assertStringContainsString( '"exception_code":"73"', $line );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Focused temporary-file tests exercise the native archive and debug-capture boundaries.
					unlink( $path );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Focused temporary-file tests exercise the native archive and debug-capture boundaries.
				rmdir( $directory );
			}
		}
	}

	public function test_package_only_preview_does_not_preflight_encrypted_storage(): void {
		$secrets   = new PortabilityReadinessSpySecretsFile( false );
		$blueprint = new PackageBlueprint( array( $this->blueprint_package() ) );
		$file      = $this->blueprint_archive( $blueprint );
		$this->set_uploaded_blueprint( $file );

		try {
			$result = $this->preview_controller( $secrets )->handle_preview();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertSame( 0, $secrets->readiness_checks );
		self::assertTrue( $result['success'] );
		self::assertStringContainsString( 'Ready to migrate; all checks passed.', $result['data']['html'] );
	}

	public function test_preview_needs_secret_authority_only_for_a_saved_target_profile(): void {
		$file = $this->blueprint_archive( new PackageBlueprint( array( $this->blueprint_package() ) ) );
		$this->set_uploaded_blueprint( $file );
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );

		try {
			$public                      = $this->preview_controller( new PortabilityReadinessSpySecretsFile( false ) )->handle_preview();
			$_POST['target_credentials'] = array( 0 => 'saved-profile' );
			$saved                       = $this->preview_controller( new PortabilityReadinessSpySecretsFile( false ) )->handle_preview();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $public['success'] );
		self::assertSame( 403, $saved['status'] );
	}

	public function test_credential_preview_reports_unavailable_target_storage_without_persistence(): void {
		$secrets   = new PortabilityReadinessSpySecretsFile( false );
		$package   = $this->blueprint_package();
		$blueprint = new PackageBlueprint(
			array( $package ),
			array(
				new BlueprintCredential(
					'gh',
					'Imported credential',
					'classic',
					array(),
					'sentinel-portability-token',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => $package->identifier,
						),
					)
				),
			)
		);
		$file      = $this->blueprint_archive( $blueprint, 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$_POST['password'] = 'correct-horse-battery-staple';

		try {
			$result = $this->preview_controller( $secrets )->handle_preview();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertSame( 0, $secrets->readiness_checks );
		self::assertTrue( $result['success'] );
		$html = $result['data']['html'];
		self::assertSame( 0, $secrets->import_calls );
		self::assertStringContainsString( 'Repository credentials', $html );
		self::assertStringContainsString( 'name="credential_decisions[0][action]" value="import"', $html );
		self::assertStringNotContainsString( 'value="import" data-portability-credential-action aria-describedby="ran-booster-portability-credential-description-0" checked', $html );
		self::assertStringNotContainsString( 'sentinel-portability-token', $html );
	}

	public function test_credential_upload_with_wrong_password_does_not_disclose_or_persist_secrets(): void {
		$secrets = new PortabilityReadinessSpySecretsFile( false );
		$file    = $this->blueprint_archive( $this->credential_blueprint(), 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$_POST['password'] = 'wrong-password-value';

		try {
			$result = $this->preview_controller( $secrets )->handle_preview();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertFalse( $result['success'] );
		self::assertSame( 400, $result['status'] );
		self::assertSame( 0, $secrets->readiness_checks );
		self::assertSame( 0, $secrets->import_calls );
		self::assertStringNotContainsString( 'sentinel-portability-token', (string) wp_json_encode( $result ) );
		self::assertStringNotContainsString( 'wrong-password-value', (string) wp_json_encode( $result ) );
	}

	public function test_credential_projection_offers_recovery_for_associated_managed_packages(): void {
		$managed   = new BlueprintPackage( 'plugin', 'managed/managed.php', 'Managed <Plugin>', 'gh', 'managed-source-id-canary', 'owner/managed', 'main', null );
		$protected = new BlueprintPackage( 'theme', 'protected-theme', 'Protected Theme', 'gh', 'protected-source-id-canary', 'owner/protected', 'main', null );
		$blueprint = new PackageBlueprint(
			array( $managed, $protected ),
			array(
				new BlueprintCredential(
					'gh',
					'Imported credential',
					'classic',
					array( 'configuration' => 'configuration-canary' ),
					'secret-canary',
					array(
						array(
							'type'       => $managed->type,
							'identifier' => $managed->identifier,
						),
						array(
							'type'       => $protected->type,
							'identifier' => $protected->identifier,
						),
					)
				),
			)
		);
		$items     = array(
			new BlueprintPlanItem( $managed, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED ),
			new BlueprintPlanItem( $protected, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT ),
		);
		$method    = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'credential_rows' );

		$rows = $method->invoke( $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) ), $blueprint, array(), $items );

		self::assertCount( 1, $rows );
		self::assertTrue( $rows[0]['decision_required'] );
		self::assertSame( 0, $rows[0]['proposed_count'] );
		self::assertSame( 1, $rows[0]['recovery_count'] );
		self::assertSame(
			array(
				array(
					'name' => 'Managed <Plugin>',
					'type' => 'Plugin',
				),
				array(
					'name' => 'Protected Theme',
					'type' => 'Theme',
				),
			),
			$rows[0]['packages']
		);
		self::assertArrayNotHasKey( 'secret', $rows[0] );
		self::assertArrayNotHasKey( 'configuration', $rows[0] );
		$projection = (string) wp_json_encode( $rows );
		self::assertStringNotContainsString( 'secret-canary', $projection );
		self::assertStringNotContainsString( 'configuration-canary', $projection );
		self::assertStringNotContainsString( 'managed-source-id-canary', $projection );
		self::assertStringNotContainsString( 'protected-source-id-canary', $projection );
		$render = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'render_review' );
		$html   = $render->invoke( $this->controller(), array(), $rows );
		self::assertStringContainsString( 'Used by 2 packages; credential recovery is available for 1 managed package', $html );
		self::assertStringContainsString( 'Managed &lt;Plugin&gt;', $html );
		self::assertStringContainsString( 'Protected Theme', $html );

		$items[0] = new BlueprintPlanItem( $managed, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT );
		$rows     = $method->invoke( $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) ), $blueprint, array(), $items );
		self::assertFalse( $rows[0]['decision_required'] );
		self::assertSame( 0, $rows[0]['proposed_count'] );
		self::assertSame( 0, $rows[0]['recovery_count'] );
		$html = $render->invoke( $this->controller(), array(), $rows );
		self::assertStringContainsString( 'Used by 2 packages; all unchanged', $html );
		self::assertStringNotContainsString( 'name="credential_decisions[0][action]"', $html );
	}

	#[DataProvider( 'credential_card_count_cases' )]
	public function test_credential_card_counts_only_actionable_or_credential_resolvable_rows(
		TargetPackageAction $action,
		TargetPackageReason $reason,
		int $expected_proposed,
		bool $expected_decision_required
	): void {
		$package    = $this->blueprint_package();
		$credential = new BlueprintCredential(
			'gh',
			'Team Token',
			'classic',
			array(),
			'secret-canary',
			array(
				array(
					'type'       => $package->type,
					'identifier' => $package->identifier,
				),
			)
		);
		$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );
		$rows       = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'credential_rows' )->invoke(
			$this->preview_controller( new PortabilityReadinessSpySecretsFile( true ) ),
			$blueprint,
			array(),
			array( new BlueprintPlanItem( $package, $action, $reason ) )
		);

		self::assertSame( $expected_proposed, $rows[0]['proposed_count'] );
		self::assertSame( $expected_decision_required, $rows[0]['decision_required'] );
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

	#[DataProvider( 'adopt_local_identity_cases' )]
	public function test_adopt_review_displays_local_installed_name_and_warns_on_mismatched_update_uri(
		string $type,
		string $identifier,
		string $installed_name,
		string $update_uri,
		bool $expect_warning
	): void {
		$previous_plugins = $GLOBALS['ran_booster_plugin_repository_test_plugins'] ?? null;
		$previous_themes  = $GLOBALS['ran_booster_theme_repository_test_themes'] ?? null;
		if ( 'plugin' === $type ) {
			$GLOBALS['ran_booster_plugin_repository_test_plugins'] = array(
				$identifier => array(
					'Name'      => $installed_name,
					'UpdateURI' => $update_uri,
				),
			);
		} else {
			$GLOBALS['ran_booster_theme_repository_test_themes'] = array(
				$identifier => new class( $installed_name, $update_uri ) {
					public function __construct( private string $name, private string $uri ) {}
					public function exists(): bool {
						return true;
					}
					public function errors(): false {
						return false;
					}
					public function get( string $header ): string {
						return 'Name' === $header ? $this->name : ( 'UpdateURI' === $header ? $this->uri : '' );
					}
				},
			);
		}
		try {
			$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), true, $type );
			$blueprint  = new PackageBlueprint( array( new BlueprintPackage( $type, $identifier, 'Blueprint Label', 'gh', 'repository-id', 'owner/repository', 'main', null ) ) );
			$html       = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' )->invoke( $controller, $blueprint, array(), array() );

			self::assertStringContainsString( 'Installed on this site: ' . htmlspecialchars( $installed_name, ENT_QUOTES, 'UTF-8' ), $html );
			self::assertStringContainsString( 'Connect with Booster<span class="screen-reader-text">: Blueprint Label</span>', $html );
			self::assertStringNotContainsString( '<script>', $html );
			if ( $expect_warning ) {
				self::assertStringContainsString( 'id="ran-booster-portability-review-update-uri-warning-0"', $html );
				self::assertStringContainsString( 'aria-describedby="ran-booster-portability-review-update-uri-warning-0" data-portability-select value="0">', $html );
				self::assertStringContainsString( 'Warning: the installed package’s Update URI (', $html );
				self::assertStringContainsString( 'points to a different source than owner/repository.', $html );
			} else {
				self::assertStringNotContainsString( 'ran-booster-portability-review-update-uri-warning-0', $html );
				self::assertStringNotContainsString( 'aria-describedby=', $html );
				self::assertStringNotContainsString( 'Warning: the installed package’s Update URI', $html );
			}
		} finally {
			$GLOBALS['ran_booster_plugin_repository_test_plugins'] = $previous_plugins;
			$GLOBALS['ran_booster_theme_repository_test_themes']   = $previous_themes;
		}
	}

	/** @return iterable<string, array{string, string, string, string, bool}> */
	public static function adopt_local_identity_cases(): iterable {
		yield 'plugin matching Update URI' => array( 'plugin', 'example/example.php', 'Local <Plugin>', 'https://provider.example.test/owner/repository', false );
		yield 'plugin Update URI false' => array( 'plugin', 'example/example.php', 'Local Plugin', 'false', false );
		yield 'plugin empty Update URI' => array( 'plugin', 'example/example.php', 'Local Plugin', '', false );
		yield 'plugin mismatched repo Update URI' => array( 'plugin', 'example/example.php', 'Local <script>Plugin</script>', 'https://provider.example.test/other/repo', true );
		yield 'plugin long multibyte Update URI' => array( 'plugin', 'example/example.php', 'Local Plugin', 'https://updates.example.test/' . str_repeat( 'é', 140 ), true );
		yield 'theme mismatched host Update URI' => array( 'theme', 'example', 'Local Theme', 'https://wordpress.org/themes/example', true );
	}

	public function test_apply_recognises_amanaged_package_without_mutation(): void {
		$package     = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null );
		$blueprint   = new PackageBlueprint( array( $package ) );
		$secrets     = new PortabilityReadinessSpySecretsFile( false );
		$registry    = new ProviderRegistry( array( new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 0, 'repository-id' ) ) );
		$item        = new BlueprintPlanItem( $package, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED );
		$application = new PortabilityApplicationService(
			( new ReflectionClass( BlueprintReviewer::class ) )->newInstanceWithoutConstructor(),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
			$secrets
		);
		$method      = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'apply_item' );

		$result = $method->invoke( $application, $blueprint, $item, null, null, null, null );

		self::assertSame(
			array(
				'status'           => 'unchanged',
				'message'          => 'This package is already managed.',
				'credential_state' => 'none',
			),
			$result
		);
	}

	#[DataProvider( 'non_actionable_credential_rows' )]
	public function test_non_actionable_credential_row_cannot_import_astandalone_credential(
		TargetPackageAction $action,
		TargetPackageReason $reason
	): void {
		$secrets     = new PortabilityReadinessSpySecretsFile( false );
		$package     = $this->blueprint_package();
		$credential  = $this->credential_blueprint()->credentials[0];
		$blueprint   = new PackageBlueprint( array( $package ), array( $credential ) );
		$registry    = new ProviderRegistry( array( new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 0, 'repository-id' ) ) );
		$item        = new BlueprintPlanItem( $package, $action, $reason );
		$application = new PortabilityApplicationService(
			( new ReflectionClass( BlueprintReviewer::class ) )->newInstanceWithoutConstructor(),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
			$secrets
		);
		$method      = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'apply_item' );

		$result = $method->invoke( $application, $blueprint, $item, $credential, 'import', null, null );

		self::assertSame( 'skipped', $result['status'] );
		self::assertSame( 'none', $result['credential_state'] );
		self::assertSame( 0, $secrets->readiness_checks );
	}

	/** @return iterable<string, array{TargetPackageAction,TargetPackageReason}> */
	public static function non_actionable_credential_rows(): iterable {
		yield 'forged blocked row' => array( TargetPackageAction::BLOCKED, TargetPackageReason::DESTINATION_CONFLICT );
		yield 'stale protected row' => array( TargetPackageAction::PROTECTED, TargetPackageReason::STALE_MANAGEMENT );
	}

	public function test_adopt_requires_explicit_approval_before_mutation(): void {
		$blueprint              = new PackageBlueprint( array( $this->blueprint_package() ) );
		$file                   = $this->blueprint_archive( $blueprint );
		$_POST['row']           = '0';
		$_POST['review_action'] = 'adopt';
		$this->set_uploaded_blueprint( $file );

		try {
			$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), true, provider: $provider );
			// A review always binds adoption to its adopt action; signing the request as sent reaches the service's own guard.
			$this->sign_row_review( $controller, $blueprint );
			$result = $controller->handle_apply();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
		self::assertSame( 'skipped', $result['data']['status'] );
		self::assertStringContainsString( 'not selected to connect', $result['data']['message'] );
	}

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'package_type_provider' )]
	public function test_package_type_capability_is_required_before_mutation( string $type, string $identifier, bool $installed, string $action, array $capabilities, bool $allowed ): void {
		$blueprint              = new PackageBlueprint( array( $this->blueprint_package( $type, $identifier ) ) );
		$file                   = $this->blueprint_archive( $blueprint );
		$_POST['row']           = '0';
		$_POST['review_action'] = $action;
		if ( 'adopt' === $action ) {
			$_POST['adopt'] = '1';
		}
		$GLOBALS['ran_booster_repository_admin_capabilities'] = $capabilities;
		$this->set_uploaded_blueprint( $file );

		try {
			$controller = $this->preview_controller( new PortabilityReadinessSpySecretsFile( true ), $installed, $type, $provider );
			$this->sign_row_review( $controller, $blueprint );
			$result = $controller->handle_apply();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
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
		foreach ( array(
			array( 'plugin', 'example/example.php', 'install_plugins', 'update_plugins', 'install_themes', 'update_themes' ),
			array( 'theme', 'example-theme', 'install_themes', 'update_themes', 'install_plugins', 'update_plugins' ),
		) as [ $type, $identifier, $install_cap, $update_cap, $other_install_cap, $other_update_cap ] ) {
			yield $type . ' install without install capability' => array(
				$type,
				$identifier,
				false,
				'install',
				array(
					'manage_options'   => true,
					$install_cap       => false,
					$update_cap        => true,
					$other_install_cap => true,
					$other_update_cap  => true,
				),
				false,
			);
			yield $type . ' install with install capability only' => array(
				$type,
				$identifier,
				false,
				'install',
				array(
					'manage_options' => true,
					$install_cap     => true,
					$update_cap      => false,
				),
				true,
			);
			yield $type . ' adopt with install capability without update capability' => array(
				$type,
				$identifier,
				true,
				'adopt',
				array(
					'manage_options' => true,
					$install_cap     => true,
					$update_cap      => false,
				),
				false,
			);
			yield $type . ' adopt with update capability without install capability' => array(
				$type,
				$identifier,
				true,
				'adopt',
				array(
					'manage_options' => true,
					$install_cap     => false,
					$update_cap      => true,
				),
				false,
			);
			yield $type . ' adopt with both install and update capabilities' => array(
				$type,
				$identifier,
				true,
				'adopt',
				array(
					'manage_options' => true,
					$install_cap     => true,
					$update_cap      => true,
				),
				true,
			);
		}
	}

	/** @param array<string, bool> $capabilities */
	#[DataProvider( 'adopt_review_capability_cases' )]
	public function test_review_gates_adopt_controls_on_install_and_update_capabilities_per_package_type(
		array $capabilities,
		bool $plugin_adopt_selectable,
		bool $theme_adopt_selectable
	): void {
		$secrets = new PortabilityReadinessSpySecretsFile( true );
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => 'adopt-plugin/plugin.php' === $id );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'is_installed' )->willReturnCallback( static fn ( string $id ): bool => 'adopt-theme' === $id );
		$themes->method( 'has_management_record' )->willReturn( false );
		$catalog = new ProviderSecretPolicyCatalog();
		$store   = $this->createStub( \RAN\RepositoryProvider\ProviderCredentialStore::class );
		$store->method( 'credential_material' )->willReturn( array( 'secret' => 'sentinel-portability-token' ) );
		$provider   = new TemporaryCredentialProvider( $store, 0, 'repository-id' );
		$registry   = new ProviderRegistry( array( $provider ), $catalog );
		$lock       = new WordPressUpdaterLock();
		$operations = new PackageOperationService(
			$plugins,
			$themes,
			$this->createStub( \RAN\Deployment\DeploymentCoordinator::class ),
			new \RAN\PackageRemoval\PackageRemovalService(
				$plugins,
				$themes,
				$this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ),
				null,
				$lock
			),
			$lock
		);
		$controller = new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				$operations,
				$secrets
			),
			new ProviderSettingsPresenter( $registry, $secrets, new \RAN\Storage\CredentialUsageReader() )
		);
		$blueprint  = new PackageBlueprint(
			array(
				new BlueprintPackage( 'plugin', 'adopt-plugin/plugin.php', 'Adopt Plugin', 'gh', 'repository-id', 'owner/repository', 'main', 'plugins/adopt-plugin' ),
				new BlueprintPackage( 'plugin', 'install-plugin/plugin.php', 'Install Plugin', 'gh', 'repository-id', 'owner/repository', 'main', 'plugins/install-plugin' ),
				new BlueprintPackage( 'theme', 'adopt-theme', 'Adopt Theme', 'gh', 'repository-id', 'owner/repository', 'main', 'themes/adopt-theme' ),
				new BlueprintPackage( 'theme', 'install-theme', 'Install Theme', 'gh', 'repository-id', 'owner/repository', 'main', 'themes/install-theme' ),
			),
			array(
				new BlueprintCredential(
					'gh',
					'Adopt Plugin Credential',
					'classic',
					array(),
					'sentinel-portability-token',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'adopt-plugin/plugin.php',
						),
					)
				),
			)
		);
		$password   = 'adopt-capability-test-password-0123456789';
		$file       = $this->blueprint_archive( $blueprint, $password );
		$_POST      = array(
			'password'             => $password,
			'credential_decisions' => array(
				0 => array( 'action' => 'import' ),
			),
		);
		$GLOBALS['ran_booster_repository_admin_capabilities'] = $capabilities;
		$this->set_uploaded_blueprint( $file );

		try {
			$result = $controller->handle_preview();
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
		}

		self::assertTrue( $result['success'] );
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $result['data']['html'], LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		// Install rows (1 and 3 after canonical sort) stay selectable regardless of update_* capabilities.
		foreach ( array( 1, 3 ) as $install_row ) {
			self::assertSame( 1.0, $xpath->evaluate( sprintf( 'count(//tr[@data-portability-row="%d"]//input[@data-portability-select and @name="selected_rows[]" and @checked and not(@disabled)])', $install_row ) ) );
		}

		foreach ( array(
			array( 0, $plugin_adopt_selectable, 'Connecting an existing plugin requires permission to install and update plugins on this site.' ),
			array( 2, $theme_adopt_selectable, 'Connecting an existing theme requires permission to install and update themes on this site.' ),
		) as [ $row_index, $selectable, $expected_reason ] ) {
			$reason_id  = 'ran-booster-portability-review-adopt-unavailable-' . $row_index;
			$state_cell = trim( (string) $xpath->evaluate( sprintf( 'string(//tr[@data-portability-row="%d"]/td[3])', $row_index ) ) );
			if ( $selectable ) {
				self::assertSame( 1.0, $xpath->evaluate( sprintf( 'count(//tr[@data-portability-row="%d"]//input[@data-portability-select and @name="selected_rows[]" and not(@checked) and not(@disabled)])', $row_index ) ) );
				self::assertSame( 0.0, $xpath->evaluate( sprintf( 'count(//*[@id="%s"])', $reason_id ) ) );
				self::assertStringContainsString( 'Available to connect', $state_cell );
				self::assertStringContainsString( 'ready to connect', $state_cell );
			} else {
				self::assertSame( 0.0, $xpath->evaluate( sprintf( 'count(//tr[@data-portability-row="%d"]//input[@data-portability-select or @name="selected_rows[]"])', $row_index ) ) );
				self::assertSame( 1.0, $xpath->evaluate( sprintf( 'count(//tr[@data-portability-row="%d"]//input[@type="checkbox" and @disabled and not(@checked) and contains(concat(" ", @aria-describedby, " "), " %s ")])', $row_index, $reason_id ) ) );
				self::assertSame( $expected_reason, trim( (string) $xpath->evaluate( sprintf( 'string(//p[@id="%s"])', $reason_id ) ) ) );
				self::assertStringContainsString( 'Cannot connect', $state_cell );
				self::assertStringContainsString( 'Repository owner/repository verified; existing files and activation remain unchanged.', $state_cell );
				self::assertStringNotContainsString( 'Available to connect', $state_cell );
				self::assertStringNotContainsString( 'ready to connect', $state_cell );
			}
		}

		// Credential card attached only to Adopt Plugin must not count it as "may change" when adoption is unavailable.
		$credential_card = trim( (string) $xpath->evaluate( 'string(//fieldset[@data-portability-credential-ordinal="0"])' ) );
		if ( $plugin_adopt_selectable ) {
			self::assertStringContainsString( '1 package may change', $credential_card );
		} else {
			self::assertStringContainsString( 'all unchanged', $credential_card );
			self::assertStringNotContainsString( 'may change', $credential_card );
		}
	}

	/** @return iterable<string, array{array<string, bool>, bool, bool}> */
	public static function adopt_review_capability_cases(): iterable {
		yield 'plugin install without update, full theme capabilities' => array(
			array(
				'manage_options'  => true,
				'install_plugins' => true,
				'update_plugins'  => false,
				'install_themes'  => true,
				'update_themes'   => true,
			),
			false,
			true,
		);
		yield 'theme install without update, full plugin capabilities' => array(
			array(
				'manage_options'  => true,
				'install_plugins' => true,
				'update_plugins'  => true,
				'install_themes'  => true,
				'update_themes'   => false,
			),
			true,
			false,
		);
		yield 'update without install for both types' => array(
			array(
				'manage_options'  => true,
				'install_plugins' => false,
				'update_plugins'  => true,
				'install_themes'  => false,
				'update_themes'   => true,
			),
			false,
			false,
		);
		yield 'install and update for both types' => array(
			array(
				'manage_options'  => true,
				'install_plugins' => true,
				'update_plugins'  => true,
				'install_themes'  => true,
				'update_themes'   => true,
			),
			true,
			true,
		);
	}

	#[DataProvider( 'repository_privacy_and_presence' )]
	public function test_package_only_saved_choice_survives_preview_and_public_apply( bool $is_private, bool $installed ): void {
		$profiles                                  = array(
			'saved-profile' => array(
				'id'            => 'saved-profile',
				'provider'      => 'gh',
				'label'         => 'Saved <PAT>',
				'kind'          => 'classic',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'self_destruct' => false,
				'destroy_on'    => null,
			),
		);
		$profiles[ SecretsFile::CONSTANT_PROFILE ] = array_replace(
			$profiles['saved-profile'],
			array(
				'id'        => SecretsFile::CONSTANT_PROFILE,
				'source'    => 'constant',
				'immutable' => true,
			)
		);
		$provider_credential_ids                   = array();
		$reported_credential_id                    = 'saved-profile';
		$secrets                                   = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_material' )->willReturnCallback(
			static fn ( \RAN\RepositoryProvider\ProviderCode|string $provider, string $id ): array => array(
				'id'       => $id,
				'provider' => (string) $provider,
				'kind'     => 'classic',
				'secret'   => 'synthetic-preview-material',
			)
		);
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$profiles ): array {
				return $profiles;
			}
		);
		$provider = $this->createStubForIntersectionOfInterfaces( array( \RAN\RepositoryProvider\RepositoryProvider::class, \RAN\RepositoryProvider\ProviderCredentialPolicySupplier::class ) );
		self::assertInstanceOf( \RAN\RepositoryProvider\RepositoryProvider::class, $provider );
		$policy = $this->createStub( \RAN\RepositoryProvider\ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturn( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ) );
		$provider->method( 'get_credential_policy' )->willReturn( $policy );
		$provider->method( 'get_metadata' )->willReturn( new \RAN\RepositoryProvider\ProviderMetadata( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner', new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata( array( new \RAN\RepositoryProvider\Admin\CredentialKindMetadata( 'classic', 'Classic PAT', 'Token' ) ), array() ) ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( \RAN\RepositoryProvider\RepositoryLookupRequest $request ) use ( $is_private, &$reported_credential_id, &$provider_credential_ids ): \RAN\RepositoryProvider\RepositoryDescriptor {
				$provider_credential_ids[] = $request->credential_id;
				if ( null === $request->credential_id ) {
					throw new RuntimeException( 'Repository access failed.', 404 );
				}
				return new \RAN\RepositoryProvider\RepositoryDescriptor( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ), 'owner/example', 'example', 'repository-id', $is_private, 'main', $reported_credential_id );
			}
		);
		$registry = new ProviderRegistry( array( $provider ) );
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( $installed );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes = $this->createStub( ThemeRepository::class );
		$target = $this->managed_plugin( DeploymentPolicy::DISABLED, is_private: $is_private, credential_id: 'saved-profile' );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $target );
		$plugins->method( 'from_slug' )->willReturn( $target );
		$plugins->method( 'installed_plugin_from_file' )->willReturn( $target );
		$plugins->method( 'adopt' )->willReturnCallback(
			static function ( Plugin $package ) use ( $is_private ): PackageMutationResult {
				self::assertSame( 'saved-profile', $package->get_credential_id() );
				self::assertSame( $is_private, $package->is_private() );
				self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$coordinator = $this->createMock( \RAN\Deployment\DeploymentCoordinator::class );
		$coordinator->expects( $installed ? self::never() : self::once() )->method( 'execute_manual' )->willReturnCallback(
			static function ( \RAN\PackageOperation $operation ) use ( $is_private ): array {
				self::assertSame( 'saved-profile', $operation->credential_id );
				self::assertSame( $is_private, $operation->is_private );
				self::assertSame( DeploymentPolicy::DISABLED, $operation->deployment_policy );
				self::assertFalse( $operation->connect_existing );
				self::assertSame( 'gh', $operation->provider_code );
				self::assertSame( 'repository-id', $operation->provider_repository_id );
				self::assertSame( 'owner/example', $operation->repository );
				self::assertSame( 'main', $operation->branch );
				self::assertNull( $operation->subdirectory );
				return array(
					'status'         => 'succeeded',
					'correlation_id' => str_repeat( 'a', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_DEPLOYED,
				);
			}
		);
		$lock = $this->createStub( \RAN\WordPress\WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'test-lock' );
		$lock->method( 'release' )->willReturn( true );
		$operations = new PackageOperationService( $plugins, $themes, $coordinator, ( new ReflectionClass( \RAN\PackageRemoval\PackageRemovalService::class ) )->newInstanceWithoutConstructor(), $lock, new \RAN\Storage\RepositorySourceGuard( new \RAN\Tests\Support\RepositorySourceGuardDatabase(), $this->createStub( \RAN\Storage\Database::class ) ) );

		$application = new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), new BlueprintRepositoryVerifier( $registry, $secrets ), $operations, $secrets );
		$controller  = new PortabilityController( ( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(), new BlueprintArchive(), $application, new ProviderSettingsPresenter( $registry, $secrets, new \RAN\Storage\CredentialUsageReader(), new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(), new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore() ) );
		$blueprint   = new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null ) ) );
		$file        = $this->blueprint_archive( $blueprint );
		$this->set_uploaded_blueprint( $file );
		try {
			$_POST['row']                = '0';
			$_POST['review_action']      = $installed ? 'adopt' : 'install';
			$_POST['adopt']              = $installed ? '1' : '0';
			$_POST['target_credentials'] = array( 0 => SecretsFile::CONSTANT_PROFILE );
			$constant_preview            = $controller->handle_preview();
			self::assertFalse( $constant_preview['success'] );
			self::assertSame( 400, $constant_preview['status'] );
			$constant_apply = $controller->handle_apply();
			self::assertFalse( $constant_apply['success'] );
			self::assertSame( 400, $constant_apply['status'] );
			self::assertSame( array(), $provider_credential_ids );
			unset( $_POST['target_credentials'] );
			$initial = $controller->handle_preview();
			self::assertTrue( $initial['success'] );
			self::assertStringContainsString( 'data-portability-action="blocked"', $initial['data']['html'] );
			self::assertStringContainsString( 'data-portability-target-credential', $initial['data']['html'] );
			self::assertStringNotContainsString( 'selected="selected"', $initial['data']['html'] );
			$_POST['target_credentials'] = array( 0 => 'saved-profile' );
			$html                        = $controller->handle_preview();
			self::assertTrue( $html['success'] );
			self::assertStringContainsString( '<option value="saved-profile" selected="selected">Saved &lt;PAT&gt;</option>', $html['data']['html'] );
			$_POST['review_nonce'] = $this->rendered_review_nonce( $html['data']['html'], 0 );
			foreach ( array( 'other-profile', null ) as $reported_credential_id ) {
				$mismatch_preview = $controller->handle_preview();
				self::assertTrue( $mismatch_preview['success'] );
				self::assertStringContainsString( 'data-portability-action="blocked"', $mismatch_preview['data']['html'] );
				$mismatch_apply = $controller->handle_apply();
				self::assertSame( 'skipped', $mismatch_apply['data']['status'] );
				self::assertSame( array( 'saved-profile', 'saved-profile' ), array_slice( $provider_credential_ids, -2 ) );
			}
			$reported_credential_id = 'saved-profile';
			$result                 = $controller->handle_apply();
			self::assertTrue( $result['success'] );
			self::assertSame( $installed ? 'adopted' : 'installed', $result['data']['status'] );
			self::assertSame( 'target_selected', $result['data']['credential_state'] );
			$profiles = array();
			$stale    = $controller->handle_apply();
			self::assertTrue( $stale['success'] );
			self::assertSame( 'skipped', $stale['data']['status'] );
			$stale_html = $controller->handle_preview();
			self::assertTrue( $stale_html['success'] );
			self::assertStringContainsString( 'value="saved-profile" selected>Previously selected credential is unavailable.', $stale_html['data']['html'] );
			self::assertStringContainsString( 'data-portability-action="blocked"', $stale_html['data']['html'] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes only this test's generated Blueprint upload.
			unlink( $file );
		}
	}

	/** @return iterable<string, array{bool,bool}> */
	public static function repository_privacy_and_presence(): iterable {
		yield 'public installation' => array( false, false );
		yield 'private installation' => array( true, false );
		yield 'public adoption' => array( false, true );
		yield 'private adoption' => array( true, true );
	}

	public function test_public_repository_input_keeps_its_credential_association(): void {
		$package = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null );
		$item    = new BlueprintPlanItem( $package, TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		$method  = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'package_operation' );

		$operation = $method->invoke( $this->application(), $item, 'imported-pat', false );
		self::assertInstanceOf( \RAN\PackageOperation::class, $operation );
		self::assertSame( 'imported-pat', $operation->credential_id );
		self::assertFalse( $operation->is_private );
		self::assertSame( DeploymentPolicy::DISABLED, $operation->deployment_policy );
		$private_operation = $method->invoke( $this->application(), $item, 'imported-pat', true );
		self::assertInstanceOf( \RAN\PackageOperation::class, $private_operation );
		self::assertTrue( $private_operation->is_private );
	}

	public function test_blueprint_success_requires_an_exact_disabled_read_back(): void {
		$blueprint = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null );
		$method    = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'assert_disabled_result' );

		$method->invoke( $this->application(), array( 'package' => $this->managed_plugin( DeploymentPolicy::DISABLED ) ), $blueprint, null, false );
		$method->invoke(
			$this->application(),
			array( 'package' => $this->managed_plugin( DeploymentPolicy::DISABLED, is_private: true, credential_id: 'target-profile' ) ),
			$blueprint,
			'target-profile',
			true
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_exact_target_predicate_supports_only_verified_managed_retry(): void {
		$blueprint = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null );
		$method    = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'target_verified' );

		self::assertTrue( $method->invoke( $this->application(), $this->managed_plugin( DeploymentPolicy::DISABLED ), $blueprint, null, false ) );
		self::assertFalse( $method->invoke( $this->application(), $this->managed_plugin( DeploymentPolicy::MANUAL ), $blueprint, null, false ) );
		self::assertFalse( $method->invoke( $this->application(), $this->managed_plugin( DeploymentPolicy::DISABLED, source: PackageSource::RELEASE_ASSET ), $blueprint, null, false ) );
	}

	public function test_blueprint_success_rejects_amanual_read_back(): void {
		$blueprint = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null );
		$method    = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'assert_disabled_result' );

		$this->expectException( RuntimeException::class );
		$method->invoke( $this->application(), array( 'package' => $this->managed_plugin( DeploymentPolicy::MANUAL ) ), $blueprint, null, false );
	}

	public function test_blueprint_success_rejects_any_mismatched_management_field(): void {
		$blueprint  = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repository-id', 'owner/example', 'main', null );
		$method     = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'assert_disabled_result' );
		$mismatches = array(
			'provider'     => $this->managed_plugin( DeploymentPolicy::DISABLED, is_private: true, credential_id: 'target-profile', provider: 'gitlab' ),
			'type'         => $this->managed_theme_with_plugin_identifier(),
			'source'       => $this->managed_plugin( DeploymentPolicy::DISABLED, is_private: true, credential_id: 'target-profile', source: PackageSource::RELEASE_ASSET ),
			'locator'      => $this->managed_plugin( DeploymentPolicy::DISABLED, locator: 'owner/other', is_private: true, credential_id: 'target-profile' ),
			'stable id'    => $this->managed_plugin( DeploymentPolicy::DISABLED, provider_repository_id: 'other-id', is_private: true, credential_id: 'target-profile' ),
			'branch'       => $this->managed_plugin( DeploymentPolicy::DISABLED, branch: 'develop', is_private: true, credential_id: 'target-profile' ),
			'credential'   => $this->managed_plugin( DeploymentPolicy::DISABLED, is_private: true, credential_id: 'other-profile' ),
			'privacy'      => $this->managed_plugin( DeploymentPolicy::DISABLED, credential_id: 'target-profile' ),
			'subdirectory' => $this->managed_plugin( DeploymentPolicy::DISABLED, is_private: true, credential_id: 'target-profile', subdirectory: 'plugin' ),
		);

		foreach ( $mismatches as $label => $package ) {
			try {
				$method->invoke( $this->application(), array( 'package' => $package ), $blueprint, 'target-profile', true );
				self::fail( $label . ' mismatch must fail exact target verification.' );
			} catch ( \ReflectionException $failure ) {
				throw $failure;
			} catch ( \Throwable $failure ) {
				self::assertInstanceOf( RuntimeException::class, $failure, $label );
			}
		}
	}

	/**
	 * @param array{code:string,field:string,message:string}|null $expected
	 */
	#[DataProvider( 'export_password_error_provider' )]
	public function test_protected_export_password_validation_matches_the_client_contract(
		bool $include_credentials,
		?string $password,
		?string $confirmation,
		?array $expected
	): void {
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'export_password_error' );

		self::assertSame( $expected, $method->invoke( $this->controller(), $include_credentials, $password, $confirmation ) );
	}


	public function test_inline_export_failure_returns_the_specific_message_as_json(): void {
		$_POST['response_format'] = 'json';
		$method                   = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'export_failure' );

		self::assertSame(
			array(
				'success' => false,
				'data'    => array( 'message' => 'The selected package configuration is invalid.' ),
				'status'  => 400,
			),
			$method->invoke( $this->controller(), 'The selected package configuration is invalid.', 400 )
		);
	}

	/** @return iterable<string, array{bool, ?string, ?string, array{code:string,field:string,message:string}|null}> */
	public static function export_password_error_provider(): iterable {
		yield 'unprotected' => array( false, null, null, null );
		yield 'missing' => array(
			true,
			null,
			null,
			array(
				'code'    => 'password_required',
				'field'   => 'password',
				'message' => 'Choose a Blueprint password before exporting credentials.',
			),
		);
		yield 'mismatch' => array(
			true,
			'correct-horse-battery-staple',
			'different-password-value',
			array(
				'code'    => 'password_mismatch',
				'field'   => 'password_confirmation',
				'message' => 'The passwords do not match. Nothing was exported.',
			),
		);
		yield 'nine distinct characters at a valid length' => array(
			true,
			'12345678912345678912',
			'12345678912345678912',
			array(
				'code'    => 'password_weak',
				'field'   => 'password',
				'message' => 'Password is too short or too simple.',
			),
		);
		yield 'minimum length and variety' => array( true, '01234567890123456789', '01234567890123456789', null );
		yield 'matching' => array( true, 'correct-horse-battery-staple', 'correct-horse-battery-staple', null );
	}

	/** @return array<string, array{array<string, mixed>, string, list<string>, list<string>}> */
	public static function deployment_result_cases(): array {
		return array(
			'success explains disabled gate'            => array(
				array( 'status' => 'succeeded' ),
				'installed',
				array( 'deployment disabled', 'Re-enable deployment deliberately' ),
				array(),
			),
			'specific outcome with reference'           => array(
				array(
					'status'         => 'failed',
					'outcome_code'   => DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE,
					'correlation_id' => str_repeat( 'a', 32 ),
				),
				'failed',
				array( 'configured archive download limit', 'Activity ID: ' . str_repeat( 'a', 32 ) ),
				array( 'check repository access' ),
			),
			'specific outcome without reference'        => array(
				array(
					'status'       => 'failed',
					'outcome_code' => DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE,
				),
				'failed',
				array( 'configured archive download limit' ),
				array(),
			),
			'unsafe outcome and reference are redacted' => array(
				array(
					'status'         => 'failed',
					'outcome_code'   => 'Authorization: Bearer secret-canary',
					'correlation_id' => 'secret-canary',
				),
				'failed',
				array( 'Booster recorded an unavailable deployment outcome.' ),
				array( 'secret-canary' ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @param list<string>         $contains
	 * @param list<string>         $excludes
	 */
	#[DataProvider( 'deployment_result_cases' )]
	public function test_deployment_result_maps_outcomes_and_redacts_unsafe_evidence(
		array $input,
		string $expected_status,
		array $contains,
		array $excludes
	): void {
		$result = $this->deployment_result( $input );

		self::assertSame( $expected_status, $result['status'] );
		foreach ( $contains as $expected ) {
			self::assertStringContainsString( $expected, $result['message'] );
		}
		foreach ( $excludes as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $result['message'] );
		}
	}

	public function test_it_reads_only_bounded_plugin_and_theme_selections(): void {
		$_POST['packages'] = array(
			'plugin' => array( 'example/example.php' ),
			'theme'  => array( 'example-theme' ),
		);

		self::assertSame(
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
				),
				array(
					'type'       => 'theme',
					'identifier' => 'example-theme',
				),
			),
			$this->selected_packages()
		);
	}

	/** @param mixed $input */
	#[DataProvider( 'invalid_package_selections' )]
	public function test_it_rejects_malformed_package_selections( mixed $input ): void {
		$_POST['packages'] = $input;

		$this->expectException( InvalidArgumentException::class );
		$this->selected_packages();
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalid_package_selections(): iterable {
		yield 'not an array' => array( 'example/example.php' );
		yield 'empty' => array( array() );
		yield 'unknown group' => array( array( 'vendor' => array( 'example/example.php' ) ) );
		yield 'non-list group' => array( array( 'plugin' => array( 'chosen' => 'example/example.php' ) ) );
		yield 'non-string identity' => array( array( 'plugin' => array( 7 ) ) );
		yield 'duplicate identity' => array( array( 'plugin' => array( 'example/example.php', 'example/example.php' ) ) );
		yield 'too many' => array(
			array(
				'plugin' => array_map(
					static fn( int $index ): string => 'example-' . $index . '/example.php',
					range( 0, PackageBlueprint::MAX_PACKAGES )
				),
			),
		);
	}

	public function test_lookup_cards_offer_option_a_choices_for_each_target_lookup_state(): void {
		$package   = $this->blueprint_package( 'plugin', null, 'fixture' );
		$blueprint = new PackageBlueprint(
			array( $package ),
			array(
				new BlueprintCredential(
					'fixture',
					'Dual token',
					'api-key',
					array(),
					'dual-secret-canary',
					array(
						array(
							'type'       => 'plugin',
							'identifier' => 'example/example.php',
						),
					),
					true
				),
				new BlueprintCredential( 'missing', 'Orphan token', 'api-key', array(), 'orphan-secret-canary', array(), true ),
			)
		);
		$profiles  = array(
			array(
				'id'         => 'saved_one',
				'label'      => 'Saved one',
				'source'     => 'file',
				'configured' => true,
			),
			array(
				'id'         => SecretsFile::CONSTANT_PROFILE,
				'label'      => 'From wp-config',
				'source'     => 'constant',
				'configured' => true,
			),
			array(
				'id'         => 'unconfigured',
				'label'      => 'Unconfigured',
				'source'     => 'file',
				'configured' => false,
			),
			array(
				'id'         => 'wrong_kind',
				'label'      => 'Retained wrong kind',
				'source'     => 'file',
				'configured' => true,
			),
		);
		$secrets   = $this->createStub( SecretsFile::class );
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The callback keeps the stubbed method's signature; only the profile matters.
		$secrets->method( 'has_available_credential' )->willReturnCallback( static fn ( ProviderCode|string $provider, ?string $id = null ): bool => 'wrong_kind' !== $id );
		$reflection = new ReflectionClass( PortabilityController::class );
		$controller = $this->controller();
		$reflection->getProperty( 'links' )->setValue( $controller, null );
		$reflection->getProperty( 'application' )->setValue(
			$controller,
			new PortabilityApplicationService(
				new BlueprintReviewer( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
				new BlueprintRepositoryVerifier( new ProviderRegistry( array(), new ProviderSecretPolicyCatalog() ), $secrets ),
				( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
				$secrets
			)
		);
		$render = function ( string $current, string $label ) use ( $reflection, $controller, $blueprint, $profiles ): string {
			$provider_list = array(
				array(
					'code'                => 'fixture',
					'label'               => 'Fixture',
					'provider_default_public_lookup_profile' => true,
					'credential_profiles' => $profiles,
					'public_lookup'       => array(
						'supports_default' => true,
						'configured_id'    => $current,
						'configured_label' => $label,
						'stale'            => '' !== $current && '' === $label,
					),
				),
			);
			$rows          = $reflection->getMethod( 'credential_rows' )->invoke( $controller, $blueprint, array(), array(), $provider_list );
			return $reflection->getMethod( 'render_review' )->invoke( $controller, array(), $rows );
		};

		$unset = $render( '', '' );
		self::assertStringContainsString( 'name="credential_decisions[0][action]"', $unset );
		self::assertSame( 2, substr_count( $unset, 'data-portability-lookup ' ) );
		foreach ( array( 'Import this credential', 'Use a saved credential', 'Leave unset', 'value="saved_one"', 'value="constant"', 'From wp-config' ) as $expected ) {
			self::assertStringContainsString( $expected, $unset );
		}
		self::assertMatchesRegularExpression( '/name="lookup_decisions\[0\]\[action\]" value="leave" data-portability-lookup-action\s+checked/', $unset );
		// Only the package card lists these; lookup choices are configured profiles the current policy accepts.
		self::assertSame( 1, substr_count( $unset, 'value="unconfigured"' ) );
		self::assertSame( 1, substr_count( $unset, 'value="wrong_kind"' ) );
		self::assertSame( 1, substr_count( $unset, 'Public repository lookup is unavailable for this Git provider on this site.' ) );
		self::assertStringNotContainsString( 'lookup_decisions[1]', $unset );
		// A narrow credential refresh swaps both lookup cards out of band, keyed by provider for the saved-credential count.
		self::assertSame( 3, substr_count( $unset, 'hx-select-oob="#ran-booster-portability-credentials-lookup-0,#ran-booster-portability-credentials-lookup-1"' ) );
		self::assertStringContainsString( 'id="ran-booster-portability-credentials-lookup-0"', $unset );
		self::assertStringContainsString( 'data-portability-lookup-current="" data-portability-credential-provider="fixture"', $unset );

		$set = $render( 'saved_one', 'Saved one' );
		foreach ( array( 'Keep current: Saved one', 'Replace with this credential', 'Replace with a saved credential', 'data-portability-lookup-current="saved_one"', 'value="constant"' ) as $expected ) {
			self::assertStringContainsString( $expected, $set );
		}
		self::assertSame( 1, substr_count( $set, 'value="saved_one"' ) );
		self::assertMatchesRegularExpression( '/value="leave" data-portability-lookup-action\s+checked/', $set );

		self::assertStringContainsString( 'Keep current: Unavailable saved credential', $render( 'gone-profile', '' ) );
		$constant = $render( SecretsFile::CONSTANT_PROFILE, 'From wp-config' );
		self::assertStringContainsString( 'Keep current: From wp-config', $constant );
		self::assertSame( 2, substr_count( $constant, 'value="saved_one"' ) );
		self::assertStringNotContainsString( 'value="constant"', $constant );
		foreach ( array( $unset, $set, $constant ) as $html ) {
			self::assertStringNotContainsString( 'secret-canary', $html );
		}
	}

	public function test_lookup_apply_runs_without_package_rows_and_refuses_unauthorised_or_changed_decisions(): void {
		$credential = new BlueprintCredential( 'gh', 'Lookup token', 'classic', array( 'owner' => '' ), 'ghp_' . str_repeat( 'a', 36 ), array(), true );
		$blueprint  = new PackageBlueprint(
			array( $this->blueprint_package() ),
			array( $credential )
		);
		$file       = $this->blueprint_archive( $blueprint, 'correct-horse-battery-staple' );
		$this->set_uploaded_blueprint( $file );
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'has_available_credential' )->willReturn( true );
		$lookups             = new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore();
		$evidence            = new class() extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
			public int $bumps = 0;

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture keeps the production contract and only counts calls.
			public function bump_provider_generation( string $provider ): void {
				++$this->bumps;
				// The committed save must still be reported when invalidation fails.
				throw new \RuntimeException( 'Fixture evidence store unavailable.' );
			}
		};
		$provider            = new class() implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture keeps the production browse contract; its inputs do not affect this result.
			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				return new \RAN\RepositoryProvider\RepositoryBrowseResult( array() );
			}
		};
		$registry            = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$controller          = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
				$secrets,
				providers: $registry,
				public_lookup_profiles: $lookups,
				branch_check_evidence: $evidence
			),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
		);
		$review_nonce_method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'ajax_lookup_review_nonce_action' );
		$_POST['password']   = 'correct-horse-battery-staple';
		$_POST['lookup']     = '0';
		$outcomes            = array();
		$this->start_log_capture();
		try {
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
				$nonce_action = $review_nonce_method->invoke( $controller, $blueprint, 0, $credential, $expected );
				self::assertIsString( $nonce_action );
				$_POST['lookup_review_nonce'] = \wp_create_nonce( $nonce_action );
				unset( $_POST['lookup_target_id'] );
				if ( null !== $target ) {
					$_POST['lookup_target_id'] = $target;
				}
				$result     = $controller->handle_apply();
				$outcomes[] = $result['success'] ? $result['data']['status'] : $result['status'];
				$message    = $result['data']['message'] ?? null;
			}
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
			unlink( $file );
		}

		self::assertSame( array( 403, 403, 400, 'changed', 'lookup_set', 'failed' ), $outcomes );
		self::assertSame( 'Public repository lookup was not changed. Review the Blueprint again.', $message ?? null );
		self::assertSame( array( 'gh' => 'saved-profile' ), $lookups->profiles );
		self::assertSame( 1, $evidence->bumps );
		self::assertSame(
			array(
				'[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"credential_authority_missing"}',
				'[ran-booster] Blueprint credential use refused. {"operation":"portability_credentials","outcome_code":"file_mods_disallowed"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"changed","provider":"gh"}',
				'[ran-booster] Blueprint lookup check invalidation failed. {"operation":"portability_apply","step":"public_lookup","provider":"gh","exception_class":"RuntimeException","exception_code":"0"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"lookup_set","provider":"gh"}',
				'[ran-booster] Blueprint lookup credential apply finished. {"operation":"portability_apply","step":"public_lookup","outcome_code":"failed","provider":"gh"}',
			),
			$lines
		);
	}

	public function test_ajax_lookup_review_nonce_admits_reviewed_apply_and_refuses_missing_tampered_or_cross_scope_nonces(): void {
		$password     = 'correct-horse-battery-staple';
		$credential_0 = new BlueprintCredential( 'gh', 'GitHub lookup', 'classic', array( 'owner' => '' ), 'ghp_' . str_repeat( 'a', 36 ), array(), true );
		$credential_1 = new BlueprintCredential( 'bb', 'Bitbucket lookup', 'token', array( 'workspace' => 'acme' ), 'bb_' . str_repeat( 'b', 36 ), array(), true );
		$blueprint    = new PackageBlueprint( array( $this->blueprint_package() ), array( $credential_0, $credential_1 ) );
		$file         = $this->blueprint_archive( $blueprint, $password );

		$variants = array(
			'changed package'             => $this->blueprint_archive(
				new PackageBlueprint( array( $this->blueprint_package( 'plugin', 'other/other.php' ) ), array( $credential_0, $credential_1 ) ),
				$password
			),
			'secret-only credential swap' => $this->blueprint_archive(
				new PackageBlueprint(
					array( $this->blueprint_package() ),
					array(
						new BlueprintCredential( 'gh', 'GitHub lookup', 'classic', array( 'owner' => '' ), 'ghp_' . str_repeat( 'z', 36 ), array(), true ),
						$credential_1,
					)
				),
				$password
			),
			'changed provider'            => $this->blueprint_archive(
				new PackageBlueprint(
					array( $this->blueprint_package() ),
					array(
						new BlueprintCredential( 'bb', 'GitHub lookup', 'classic', array( 'owner' => '' ), 'ghp_' . str_repeat( 'a', 36 ), array(), true ),
					)
				),
				$password
			),
		);

		$catalog       = new ProviderSecretPolicyCatalog();
		$secrets       = new class( $catalog ) extends SecretsFile {
			public int $import_calls = 0;

			public function __construct( ProviderSecretPolicyCatalog $catalog ) {
				parent::__construct( null, array(), $catalog );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- Fixture reports saved lookup profiles available.
			public function has_available_credential( ProviderCode|string $provider, ?string $id = null ): bool {
				return is_string( $id ) && in_array( $id, array( 'saved-profile', 'saved-bb' ), true );
			}

			/** @return list<string> */
			public function import_credentials_if_absent( #[\SensitiveParameter] PackageBlueprint $blueprint, #[\SensitiveParameter] BlueprintCredential ...$credentials ): array {
				++$this->import_calls;

				return parent::import_credentials_if_absent( $blueprint, ...$credentials );
			}
		};
		$make_provider = static function ( string $code, string $label ) use ( $secrets ): \RAN\RepositoryProvider\RepositoryProvider&\RAN\RepositoryProvider\RepositoryBrowser {
			$policy = ( new TemporaryCredentialProvider( $secrets->credentials_for( $code ), 0, 'repo-public', provider_code: $code ) )->get_credential_policy();
			return new class( $code, $label, $policy ) implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\RepositoryBrowser {

				use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

				public function __construct(
					private readonly string $code,
					private readonly string $label,
					private readonly \RAN\RepositoryProvider\ProviderCredentialPolicy $policy
				) {}

				public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
					return new \RAN\RepositoryProvider\ProviderMetadata(
						ProviderCode::parse( $this->code ),
						$this->label,
						'https://example.test/',
						'Owner',
						new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata(
							array(
								new \RAN\RepositoryProvider\Admin\CredentialKindMetadata(
									'classic',
									'Classic token',
									'Classic',
									'',
									array()
								),
							),
							array()
						)
					);
				}

				public function get_credential_policy(): \RAN\RepositoryProvider\ProviderCredentialPolicy {
					return $this->policy;
				}

				public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
					return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture retains production browse contract.
				public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
					return new \RAN\RepositoryProvider\RepositoryBrowseResult( array() );
				}
			};
		};
		$registry      = new ProviderRegistry( array( $make_provider( 'gh', 'GitHub' ), $make_provider( 'bb', 'Bitbucket' ) ), $catalog );
		$lookups       = new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore();
		$evidence      = new class() extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
			public int $bumps = 0;

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture counts invalidations only.
			public function bump_provider_generation( string $provider ): void {
				++$this->bumps;
			}
		};
		$presenter     = new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			$lookups,
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);
		$controller    = new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
				$secrets,
				providers: $registry,
				public_lookup_profiles: $lookups,
				branch_check_evidence: $evidence
			),
			$presenter
		);

		$html = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'review_blueprint' )->invoke( $controller, $blueprint, array(), array() );
		self::assertIsString( $html );
		self::assertSame(
			1,
			preg_match( '/id="ran-booster-portability-credentials-lookup-0"[^>]*\sdata-portability-lookup-review-nonce="([^"]+)"/', $html, $card_nonce_match )
		);
		self::assertSame(
			1,
			preg_match( '/name="lookup_decisions\[0\]\[review_nonce\]" value="([^"]+)"/', $html, $native_nonce_match )
		);
		$card_nonce_0 = html_entity_decode( $card_nonce_match[1] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$native_nonce = html_entity_decode( $native_nonce_match[1] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		self::assertNotSame( '', $card_nonce_0 );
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

		try {
			// 1. Fail-closed rejections: missing, non-string, forged, native-nonce replay, cross-expected, cross-ordinal, and cross-blueprint variants.
			$changes = array(
				'missing nonce'              => static function ( array $post ): array {
					unset( $post['lookup_review_nonce'] );
					return $post;
				},
				'non-string nonce'           => static fn ( array $post ): array => array( 'lookup_review_nonce' => array( $post['lookup_review_nonce'] ) ) + $post,
				'forged nonce'               => static fn ( array $post ): array => array( 'lookup_review_nonce' => 'forged-lookup-review-nonce' ) + $post,
				'native lookup review nonce' => static fn ( array $post ): array => array( 'lookup_review_nonce' => $native_nonce ) + $post,
				'cross-expected setting'     => static fn ( array $post ): array => array( 'lookup_expected' => 'other-profile' ) + $post,
				'missing expected setting'   => static function ( array $post ): array {
					unset( $post['lookup_expected'] );
					return $post;
				},
				'cross-ordinal replay'       => static fn ( array $post ): array => array(
					'lookup'           => '1',
					'lookup_target_id' => 'saved-bb',
				) + $post,
			);
			foreach ( $changes as $label => $change ) {
				$refused = $apply( $change( $reviewed() ) );
				self::assertTrue( $refused['success'], $label );
				self::assertSame( 'skipped', $refused['data']['status'] ?? null, $label );
				self::assertSame( 'The reviewed selection changed or expired. Review the Blueprint again.', $refused['data']['message'] ?? null, $label );
				self::assertSame( 'none', $refused['data']['credential_state'] ?? null, $label );
				self::assertSame( array(), $lookups->profiles, $label );
				self::assertSame( 0, $secrets->import_calls, $label );
				self::assertSame( 0, $evidence->bumps, $label );
			}
			foreach ( $variants as $label => $variant_file ) {
				$refused = $apply( $reviewed(), $variant_file );
				self::assertTrue( $refused['success'], $label );
				self::assertSame( 'skipped', $refused['data']['status'] ?? null, $label );
				self::assertSame( 'The reviewed selection changed or expired. Review the Blueprint again.', $refused['data']['message'] ?? null, $label );
				self::assertSame( 'none', $refused['data']['credential_state'] ?? null, $label );
				self::assertSame( array(), $lookups->profiles, $label );
				self::assertSame( 0, $secrets->import_calls, $label );
				self::assertSame( 0, $evidence->bumps, $label );
			}

			// 2. Valid rendered review nonce succeeds on tick 1, tick 2, and the real nonce double.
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
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
			foreach ( array( $file, ...array_values( $variants ) ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test archive is outside WordPress media handling.
				unlink( $path );
			}
		}
	}

	#[DataProvider( 'non_provisionable_storage_review_cases' )]
	public function test_import_review_blocks_package_rows_and_public_lookup_cards_with_settings_link_when_storage_cannot_auto_provision(
		bool $file_mods_allowed,
		?string $provisioner_outcome,
		?string $provisioner_code,
		?string $storage_exception_reason
	): void {
		$previous_file_mods                                      = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;

		try {
			$package    = $this->blueprint_package();
			$credential = new BlueprintCredential(
				'gh',
				'Dual-use token',
				'classic',
				array( 'owner' => '' ),
				'ghp_' . str_repeat( 'a', 36 ),
				array(
					array(
						'type'       => $package->type,
						'identifier' => $package->identifier,
					),
				),
				true
			);
			$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );
			$catalog    = new ProviderSecretPolicyCatalog();

			$constant_available = false;
			$secrets            = new class( $catalog, $storage_exception_reason, $constant_available ) extends SecretsFile {
				private bool $constant_available_ref;

				public function __construct(
					ProviderSecretPolicyCatalog $catalog,
					private readonly ?string $failure_reason,
					bool &$constant_available
				) {
					$this->constant_available_ref = &$constant_available;
					parent::__construct( null, array(), $catalog );
				}

				public function assert_managed_storage_ready(): void {
					if ( null !== $this->failure_reason ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixture exception mirrors SecretsFile typed failure.
						throw new SecretsStorageUnavailable( 'Configured storage needs attention.', $this->failure_reason );
					}
					parent::assert_managed_storage_ready();
				}

				/** @return array<string, array<string, mixed>> */
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture returns optional constant profile for lookup fallback testing.
				public function credential_profiles( ProviderCode|string $provider ): array {
					if ( ! $this->constant_available_ref ) {
						return array();
					}
					return array(
						SecretsFile::CONSTANT_PROFILE => array(
							'id'            => SecretsFile::CONSTANT_PROFILE,
							'provider'      => 'gh',
							'label'         => 'From wp-config',
							'kind'          => 'classic',
							'configuration' => array(),
							'source'        => 'constant',
							'immutable'     => true,
							'configured'    => true,
							'self_destruct' => false,
							'destroy_on'    => null,
						),
					);
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- Fixture accepts only the constant profile when enabled.
				public function has_available_credential( ProviderCode|string $provider, ?string $id = null ): bool {
					return $this->constant_available_ref && SecretsFile::CONSTANT_PROFILE === $id;
				}
			};

			$provisioner = $this->createMock( SecretsStorageProvisioner::class );
			if ( ! $file_mods_allowed || null !== $storage_exception_reason ) {
				$provisioner->expects( self::never() )->method( 'status' );
			} else {
				$provisioner_status = match ( $provisioner_outcome ) {
					'manual_required' => SecretsStorageProvisioningResult::manual_required( (string) $provisioner_code, 'Manual storage setup required.' ),
					'storage_needs_attention' => SecretsStorageProvisioningResult::storage_needs_attention( '/tmp/existing/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, (string) $provisioner_code ),
					default => self::fail( 'Unexpected provisioner outcome fixture.' ),
				};
				$provisioner->method( 'status' )->willReturn( $provisioner_status );
			}
			$provisioner->expects( self::never() )->method( 'provision' );

			$controller = $this->storage_guidance_review_controller( $secrets, $provisioner, $catalog );
			$build      = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'build_review_data' );
			$expected   = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';

			// 1. Initial review (no decisions yet): public-lookup import is already disabled with Settings link and no dead native lookup apply.
			$initial = $build->invoke( $controller, $blueprint, array(), array() );
			self::assertIsArray( $initial );
			self::assertSame( array(), $initial['lookups'] );
			$initial_xpath = $this->xpath_for_html( (string) $initial['html'] );
			self::assertSame( 1.0, $initial_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//input[@name="lookup_decisions[0][action]" and @value="import" and @disabled and not(@checked) and @aria-describedby="ran-booster-portability-credential-lookup-storage-0"])' ) );
			self::assertSame( 1.0, $initial_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//p[@id="ran-booster-portability-credential-lookup-storage-0"]/a[@href="' . $expected . '" and .="secure storage"])' ) );
			self::assertStringNotContainsString( 'Review Secure credential storage in Settings', (string) $initial['html'] );
			self::assertSame( 1.0, $initial_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//input[@name="lookup_decisions[0][action]" and @value="leave" and @checked])' ) );

			// 2. Review choosing IMPORT on package and lookup: package row is blocked with Settings link, and lookup stays disabled/defaulted to leave.
			$with_import = $build->invoke(
				$controller,
				$blueprint,
				array(
					0 => array(
						'action'    => BlueprintCredentialAction::IMPORT,
						'target_id' => null,
					),
				),
				array(),
				array(
					0 => array(
						'action'    => BlueprintCredentialAction::IMPORT,
						'target_id' => null,
						'expected'  => '',
					),
				)
			);
			self::assertIsArray( $with_import );
			self::assertSame( array(), $with_import['lookups'] );
			$import_xpath = $this->xpath_for_html( (string) $with_import['html'] );
			self::assertSame( 1.0, $import_xpath->evaluate( 'count(//tr[@data-portability-row="0" and @data-portability-action="blocked"])' ) );
			self::assertSame( 0.0, $import_xpath->evaluate( 'count(//tr[@data-portability-row="0"]//input[@data-portability-select])' ) );
			self::assertSame( 'Target credential storage is unavailable. Configure secure storage, then review and apply this row again.', trim( (string) $import_xpath->evaluate( 'string(//tr[@data-portability-row="0"]//td[contains(@class,"ran-booster-portability__review-state")]/span[@class="ran-booster-portability__status-detail"])' ) ) );
			self::assertSame( 1.0, $import_xpath->evaluate( 'count(//tr[@data-portability-row="0"]//td[contains(@class,"ran-booster-portability__review-state")]/span[@class="ran-booster-portability__status-detail"]/a[@href="' . $expected . '" and .="secure storage"])' ) );
			self::assertSame( 0.0, $import_xpath->evaluate( 'count(//tr[@data-portability-row="0"]//td[contains(@class,"ran-booster-portability__review-state")]/p[@class="description"]/a)' ) );
			self::assertStringNotContainsString( 'Review Secure credential storage in Settings', (string) $with_import['html'] );
			self::assertSame( 1.0, $import_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//input[@name="lookup_decisions[0][action]" and @value="import" and @disabled and not(@checked)])' ) );
			self::assertSame( 1.0, $import_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//input[@name="lookup_decisions[0][action]" and @value="leave" and @checked])' ) );

			// 3. When a constant-backed saved credential exists, lookup import stays disabled with the Settings link while target remains selectable.
			$constant_available = true;
			$with_constant      = $build->invoke( $controller, $blueprint, array(), array() );
			self::assertIsArray( $with_constant );
			self::assertSame( array( 0 => '' ), $with_constant['lookups'] );
			$constant_xpath = $this->xpath_for_html( (string) $with_constant['html'] );
			self::assertSame( 1.0, $constant_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//input[@name="lookup_decisions[0][action]" and @value="import" and @disabled])' ) );
			self::assertSame( 1.0, $constant_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//input[@name="lookup_decisions[0][action]" and @value="target" and not(@disabled)])' ) );
			self::assertSame( 1.0, $constant_xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//select[@name="lookup_decisions[0][target_id]"]/option[@value="constant" and .="From wp-config"])' ) );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
		}
	}

	/** @return iterable<string, array{bool, ?string, ?string, ?string}> */
	public static function non_provisionable_storage_review_cases(): iterable {
		yield 'DISALLOW_FILE_MODS' => array( false, null, null, null );
		yield 'unwritable parent (location_unavailable)' => array( true, 'manual_required', 'location_unavailable', null );
		yield 'wp-config not writable' => array( true, 'manual_required', 'wp_config_not_writable', null );
		yield 'invalid configured path' => array( true, 'manual_required', 'configured_path_invalid', null );
		yield 'storage needs attention (provisioner status)' => array( true, 'storage_needs_attention', 'storage_key_missing', null );
		yield 'storage needs attention (configured store broken)' => array( true, null, null, SecretsStorageUnavailable::REASON_KEY_MISSING );
	}

	public function test_import_review_keeps_package_and_public_lookup_import_enabled_when_auto_provisioning_is_available(): void {
		$previous_file_mods                                      = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		try {
			$package    = $this->blueprint_package();
			$credential = new BlueprintCredential(
				'gh',
				'Fresh-site dual-use token',
				'classic',
				array( 'owner' => '' ),
				'ghp_' . str_repeat( 'a', 36 ),
				array(
					array(
						'type'       => $package->type,
						'identifier' => $package->identifier,
					),
				),
				true
			);
			$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );
			$catalog    = new ProviderSecretPolicyCatalog();
			$secrets    = new SecretsFile( null, array(), $catalog );

			$provisioner = $this->createMock( SecretsStorageProvisioner::class );
			$provisioner->expects( self::atLeastOnce() )
				->method( 'status' )
				->willReturn( SecretsStorageProvisioningResult::setup_available( '/tmp/ran-booster-fresh/secrets.json' ) );
			$provisioner->expects( self::never() )->method( 'provision' );

			$controller = $this->storage_guidance_review_controller( $secrets, $provisioner, $catalog );
			$build      = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'build_review_data' );
			$built      = $build->invoke(
				$controller,
				$blueprint,
				array(
					0 => array(
						'action'    => BlueprintCredentialAction::IMPORT,
						'target_id' => null,
					),
				),
				array()
			);

			self::assertIsArray( $built );
			self::assertSame( array( 0 => '' ), $built['lookups'] );
			$xpath = $this->xpath_for_html( (string) $built['html'] );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//tr[@data-portability-row="0" and @data-portability-action="install"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//fieldset[@id="ran-booster-portability-credentials-lookup-0"]//input[@name="lookup_decisions[0][action]" and @value="import" and not(@disabled) and not(@aria-describedby)])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//a[contains(@href,"ran-booster-settings#ran-booster-storage")])' ) );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
		}
	}

	private function storage_guidance_review_controller( SecretsFile $secrets, SecretsStorageProvisioner $provisioner, ?ProviderSecretPolicyCatalog $catalog = null ): PortabilityController {
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'is_installed' )->willReturn( false );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'is_installed' )->willReturn( false );
		$themes->method( 'has_management_record' )->willReturn( false );

		$catalog ??= new ProviderSecretPolicyCatalog();
		$inner     = new TemporaryCredentialProvider( $secrets->credentials_for( 'gh' ), 404, 'repository-id', true, 'gh', 'GitHub', 'ghp_' . str_repeat( 'a', 36 ) );
		$provider  = new class( $inner ) implements RepositoryProvider, \RAN\RepositoryProvider\ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private readonly TemporaryCredentialProvider $inner ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'gh' ),
					'GitHub',
					'https://example.test/',
					'Owner',
					new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata(
						array(
							new \RAN\RepositoryProvider\Admin\CredentialKindMetadata( 'classic', 'Classic token', 'Classic', '', array() ),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): \RAN\RepositoryProvider\ProviderCredentialPolicy {
				return $this->inner->get_credential_policy();
			}

			public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): RepositoryDescriptor {
				return $this->inner->resolve_repository( $request );
			}

			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the production browse contract.
			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				return new \RAN\RepositoryProvider\RepositoryBrowseResult( array() );
			}
		};
		$registry  = new ProviderRegistry( array( $provider ), $catalog );
		$lookups   = new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore();
		$presenter = new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			$lookups,
			new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore()
		);

		return new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
				$secrets,
				providers: $registry,
				public_lookup_profiles: $lookups,
				secrets_storage: $provisioner
			),
			$presenter
		);
	}

	private function xpath_for_html( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new \DOMXPath( $document );
	}

	private function controller(): PortabilityController {
		return ( new ReflectionClass( PortabilityController::class ) )->newInstanceWithoutConstructor();
	}

	private function export_controller( ?SecretsFile $secrets = null ): PortabilityController {
		$package = $this->createStub( \RAN\Package::class );
		$package->method( 'get_identifier' )->willReturn( 'example/example.php' );
		$package->method( 'get_display_name' )->willReturn( 'Example' );
		$package->method( 'get_slug' )->willReturn( 'example' );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_provider_repository_id' )->willReturn( 'repository-id' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repository', 'repository-id', 'main', false, '' ) );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'is_private' )->willReturn( false );
		$package->method( 'get_subdirectory' )->willReturn( null );
		$package->method( 'get_credential_id' )->willReturn( 'valid-profile' );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $package ) );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$this->export_activity                   = new \RAN\Tests\Activity\ActivityConnection();

		return new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ?? new SecretsFile( null, array() ), public_lookup_profiles: new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore() ),
			new BlueprintArchive(),
			( new ReflectionClass( PortabilityApplicationService::class ) )->newInstanceWithoutConstructor(),
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			activity: new \RAN\Activity\ActivityStore( $this->export_activity, 'test_activity' )
		);
	}

	private function native_prospective_facade( RepositoryProvider $provider, ?\RAN\WordPress\ManagedReleaseSourceBridge $release_bridge = null ): NativeProspectiveReleaseFacade {
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$this->createStub( WordPressCorePackageExecutor::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			$this->createStub( WordPressUpdaterLock::class ),
			$registry,
			can_manage: static fn ( string $type ): bool => \current_user_can( 'manage_options' )
				&& \current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' ),
			current_user_id: static fn (): int => 7,
			source_guard: new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			release_bridge: $release_bridge ?? ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge() )->bridge()
		);
	}

	/** @param-out TemporaryCredentialProvider $provider */
	private function preview_controller( SecretsFile $secrets, bool $installed = false, string $type = 'plugin', ?TemporaryCredentialProvider &$provider = null, ?NativeProspectiveReleaseFacade $prospective = null, ?\RAN\RepositoryProvider\ProviderCredentialStore $provider_credentials = null ): PortabilityController {
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'is_installed' )->willReturn( $installed && 'plugin' === $type );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'is_installed' )->willReturn( $installed && 'theme' === $type );
		$themes->method( 'has_management_record' )->willReturn( false );
		$catalog  = new ProviderSecretPolicyCatalog();
		$provider = new TemporaryCredentialProvider( $provider_credentials ?? $secrets->credentials_for( 'gh' ), 0, 'repository-id' );
		$registry = new ProviderRegistry( array( $provider ), $catalog );

		$application = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			( new ReflectionClass( PackageOperationService::class ) )->newInstanceWithoutConstructor(),
			$secrets,
			prospective_releases: $prospective
		);

		return new PortabilityController(
			( new ReflectionClass( ManagedPackageBlueprintExporter::class ) )->newInstanceWithoutConstructor(),
			new BlueprintArchive(),
			$application,
			( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor()
		);
	}

	private function blueprint_archive( PackageBlueprint $blueprint, ?string $password = null ): string {
		$file = tempnam( sys_get_temp_dir(), 'ran-booster-portability-controller-' );
		self::assertIsString( $file );
		( new BlueprintArchive() )->write_to( $file, $blueprint, $password );

		return $file;
	}

	private function blueprint_package( string $type = 'plugin', ?string $identifier = null, string $provider = 'gh' ): BlueprintPackage {
		return new BlueprintPackage(
			$type,
			$identifier ?? ( 'plugin' === $type ? 'example/example.php' : 'example-theme' ),
			'Example',
			$provider,
			'repository-id',
			'owner/repository',
			'main',
			null
		);
	}

	private function credential_blueprint(): PackageBlueprint {
		$package = $this->blueprint_package();

		return new PackageBlueprint(
			array( $package ),
			array(
				new BlueprintCredential(
					'gh',
					'Imported credential',
					'classic',
					array(),
					'sentinel-portability-token',
					array(
						array(
							'type'       => $package->type,
							'identifier' => $package->identifier,
						),
					)
				),
			)
		);
	}

	private function managed_plugin(
		DeploymentPolicy $policy,
		string $locator = 'owner/example',
		string $provider_repository_id = 'repository-id',
		string $branch = 'main',
		bool $is_private = false,
		?string $credential_id = null,
		?string $subdirectory = null,
		string $provider = 'gh',
		PackageSource $source = PackageSource::BRANCH
	): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new ManagedRepository( $provider, $locator, $provider_repository_id, $branch, $is_private, $credential_id ) );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_subdirectory( $subdirectory );
		$plugin->set_source( $source, 1 );

		return $plugin;
	}

	private function managed_theme_with_plugin_identifier(): Theme {
		$theme = new class() extends Theme {
			public function __construct() {
				$this->stylesheet = 'example/example.php';
				$this->name       = 'Example';
			}
		};
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main', true, 'target-profile' ) );
		$theme->set_deployment_policy( DeploymentPolicy::DISABLED );

		return $theme;
	}

	/** @return list<array{type:string,identifier:string}> */
	private function selected_packages(): array {
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'selected_packages' );

		return $method->invoke( $this->controller() );
	}

	/** @return array<string, list<string>> */
	private function selected_credentials(): array {
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'selected_credentials' );

		return $method->invoke( $this->controller() );
	}

	/** @return array{status:string,message:string,category?:string} */
	private function apply_failure( \Throwable $failure ): array {
		$method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'apply_failure' );

		return $method->invoke( $this->controller(), $failure );
	}

	/**
	 * @param array<string, mixed> $result
	 * @return array{status:string,message:string}
	 */
	private function deployment_result( array $result ): array {
		$method = ( new ReflectionClass( PortabilityApplicationService::class ) )->getMethod( 'deployment_result' );

		return $method->invoke( $this->application(), $result );
	}

	private function application(): PortabilityApplicationService {
		return ( new ReflectionClass( PortabilityApplicationService::class ) )->newInstanceWithoutConstructor();
	}

	/** Signs the request as sent, as a review that agreed with it would have; the Blueprint must match the upload. */
	private function sign_row_review( PortabilityController $controller, PackageBlueprint $blueprint ): void {
		$reflection = new ReflectionClass( PortabilityController::class );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request fixture is signed as the review nonce the controller would issue.
		$row    = (int) $_POST['row'];
		$action = $reflection->getMethod( 'row_review_nonce_action' )->invoke(
			$controller,
			$blueprint,
			$row,
			$reflection->getMethod( 'requested_action' )->invoke( $controller ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test-owned request fixture is signed as the review nonce the controller would issue.
			'1' === (string) ( $_POST['adopt'] ?? '' ),
			$reflection->getMethod( 'target_credential_ids' )->invoke( $controller )[ $row ] ?? null,
			$reflection->getMethod( 'credential_decisions' )->invoke( $controller, $blueprint )
		);
		self::assertIsString( $action );
		$_POST['review_nonce'] = \wp_create_nonce( $action );
	}

	private function rendered_review_nonce( string $html, int $row ): string {
		self::assertSame( 1, preg_match( '/<tr data-portability-row="' . $row . '"[^>]*\sdata-portability-review-nonce="([^"]+)"/', $html, $match ) );
		$nonce = html_entity_decode( $match[1] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		self::assertNotSame( '', $nonce );

		return $nonce;
	}

	private function set_uploaded_blueprint( string $file ): void {
		$GLOBALS['ran_booster_repository_admin_uploaded_files'] = array( $file );
		$_FILES['blueprint']                                    = array(
			'error'    => UPLOAD_ERR_OK,
			'tmp_name' => $file,
			'name'     => 'ran-booster-blueprint.zip',
		);
	}

	public function test_review_rows_render_inline_destination_links_with_capability_and_sanitization_guards(): void {
		$previous_multisite    = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		$previous_capabilities = $GLOBALS['ran_booster_repository_admin_capabilities'] ?? null;

		try {
			$controller = $this->controller();
			$reflection = new ReflectionClass( PortabilityController::class );
			$row_method = $reflection->getMethod( 'row' );
			$render     = $reflection->getMethod( 'render_review' );
			$package    = $this->blueprint_package();

			$cases = array(
				array( TargetPackageReason::BRANCH_SOURCES_PAUSED, 'admin.php?page=ran-booster-settings#ran-booster-general-branch_sources', 'Settings' ),
				array( TargetPackageReason::LOCK_UNAVAILABLE, 'admin.php?page=ran-booster&tab=troubleshooting&panel=activity', 'Activity' ),
				array( TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE, 'plugins.php', 'conflicting deployment plugins' ),
				array( TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE, 'admin.php?page=ran-booster-settings#ran-booster-storage', 'secure storage' ),
			);

			foreach ( array( false, true ) as $multisite ) {
				$GLOBALS['ran_booster_package_view_multisite']        = $multisite;
				$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
					'manage_options'         => true,
					'activate_plugins'       => true,
					'manage_network_plugins' => true,
				);

				$base = $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/';

				$rows = array();
				foreach ( $cases as $reason_case ) {
					$row = $row_method->invoke( $controller, new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, $reason_case[0] ) );
					self::assertIsArray( $row );
					self::assertStringNotContainsString( '<a', (string) ( $row['reason'] ?? '' ) );
					self::assertSame(
						(string) ( $row['reason'] ?? '' ),
						html_entity_decode( wp_strip_all_tags( (string) ( $row['reason_html'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
					);
					self::assertArrayNotHasKey( 'storage_settings_url', $row );
					$rows[] = $row;
				}
				// Unlinked reason stays plain text even when all capabilities are granted.
				$unlinked_row = $row_method->invoke( $controller, new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_ACCESS_FAILED ) );
				self::assertIsArray( $unlinked_row );
				self::assertStringNotContainsString( '<a', (string) ( $unlinked_row['reason_html'] ?? '' ) );

				$html  = (string) $render->invoke( $controller, $rows );
				$xpath = $this->xpath_for_html( $html );
				self::assertStringNotContainsString( 'Review Secure credential storage in Settings', $html );

				foreach ( $cases as $index => $reason_case ) {
					$cell = '//tr[@data-portability-row="' . $index . '"]//td[contains(@class,"ran-booster-portability__review-state")]/span[@class="ran-booster-portability__status-detail"]';
					self::assertSame( 1.0, $xpath->evaluate( 'count(' . $cell . '/a)' ) );
					self::assertSame( $base . $reason_case[1], $xpath->evaluate( 'string(' . $cell . '/a[1]/@href)' ) );
					self::assertSame( $reason_case[2], $xpath->evaluate( 'string(' . $cell . '/a[1])' ) );
				}
			}

			// Single-site without activate_plugins and multisite without manage_network_plugins omit the Plugins link.
			foreach (
				array(
					array(
						false,
						array(
							'manage_options'   => true,
							'activate_plugins' => false,
						),
					),
					array(
						true,
						array(
							'manage_options'         => true,
							'activate_plugins'       => true,
							'manage_network_plugins' => false,
						),
					),
				) as $plugin_cap_case
			) {
				$GLOBALS['ran_booster_package_view_multisite']        = $plugin_cap_case[0];
				$GLOBALS['ran_booster_repository_admin_capabilities'] = $plugin_cap_case[1];

				$conflict_row = $row_method->invoke( $controller, new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE ) );
				self::assertIsArray( $conflict_row );
				self::assertStringNotContainsString( '<a', (string) ( $conflict_row['reason_html'] ?? '' ) );
			}

			// Single-site with activate_plugins only links Plugins and keeps manage_options rows and lookup card plain text.
			$GLOBALS['ran_booster_package_view_multisite']        = false;
			$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
				'manage_options'   => false,
				'activate_plugins' => true,
			);

			$partial_rows   = array_map(
				static fn ( array $reason_case ): array => $row_method->invoke( $controller, new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, $reason_case[0] ) ),
				$cases
			);
			$partial_lookup = array(
				array(
					'ordinal'              => 0,
					'role'                 => 'lookup',
					'provider'             => 'gh',
					'provider_label'       => 'GitHub',
					'label'                => 'Lookup token',
					'decision_required'    => true,
					'import_unavailable'   => true,
					'storage_settings_url' => null,
					'current_id'           => '',
					'current_label'        => '',
					'target_choices'       => array(),
				),
			);
			$partial_html   = (string) $render->invoke( $controller, $partial_rows, $partial_lookup );
			$partial_xpath  = $this->xpath_for_html( $partial_html );
			self::assertSame( 0.0, $partial_xpath->evaluate( 'count(//tr[@data-portability-row="0"]//span[@class="ran-booster-portability__status-detail"]//a)' ) );
			self::assertSame( 0.0, $partial_xpath->evaluate( 'count(//tr[@data-portability-row="1"]//span[@class="ran-booster-portability__status-detail"]//a)' ) );
			self::assertSame( 1.0, $partial_xpath->evaluate( 'count(//tr[@data-portability-row="2"]//span[@class="ran-booster-portability__status-detail"]/a[@href="https://example.test/wp-admin/plugins.php"])' ) );
			self::assertSame( 0.0, $partial_xpath->evaluate( 'count(//tr[@data-portability-row="3"]//span[@class="ran-booster-portability__status-detail"]//a)' ) );
			self::assertSame( 0.0, $partial_xpath->evaluate( 'count(//p[@id="ran-booster-portability-credential-lookup-storage-0"]//a)' ) );
			self::assertStringContainsString( 'Configure or recover secure storage, then review the Blueprint again.', $partial_html );

			// View strips disallowed tags from reason_html while keeping safe <a href>.
			$untrusted_html = (string) $render->invoke(
				$controller,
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
			self::assertStringNotContainsString( '<script>', $untrusted_html );
			self::assertSame( 1.0, $this->xpath_for_html( $untrusted_html )->evaluate( 'count(//span[@class="ran-booster-portability__status-detail"]/a[@href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage" and .="secure storage"])' ) );
		} finally {
			if ( null === $previous_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous_multisite;
			}
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
			} else {
				$GLOBALS['ran_booster_repository_admin_capabilities'] = $previous_capabilities;
			}
		}
	}

	public function test_export_storage_unavailable_links_storage_setting_with_network_and_capability_guards(): void {
		$previous_multisite    = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		$previous_capabilities = $GLOBALS['ran_booster_repository_admin_capabilities'] ?? null;

		try {
			$_POST['packages']              = array( 'plugin' => array( 'example/example.php' ) );
			$_POST['credentials']           = array( 'gh' => array( 'valid-profile' ) );
			$_POST['password']              = 'correct-horse-battery-staple';
			$_POST['password_confirmation'] = 'correct-horse-battery-staple';

			foreach ( array( false, true ) as $multisite ) {
				$GLOBALS['ran_booster_package_view_multisite']        = $multisite;
				$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
					'manage_options'   => true,
					'activate_plugins' => true,
					'install_plugins'  => true,
				);

				$expected_url = ( $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/' ) . 'admin.php?page=ran-booster-settings#ran-booster-storage';

				// 1. Inline JSON export keeps plain-text message and supplies structured link metadata (no message_html).
				$_POST['response_format'] = 'json';
				$json_result              = $this->export_controller( new PortabilityReadinessSpySecretsFile( false ) )->handle_export();
				self::assertIsArray( $json_result );
				self::assertSame( 409, $json_result['status'] );
				self::assertSame( 'Encrypted credential storage is unavailable, so Booster did not export credentials.', $json_result['data']['message'] );
				self::assertArrayNotHasKey( 'message_html', $json_result['data'] );
				self::assertSame(
					array(
						'url'   => $expected_url,
						'label' => 'Encrypted credential storage',
					),
					$json_result['data']['link'] ?? null
				);

				// 2. Non-JS wp_die export renders the linked HTML message directly.
				unset( $_POST['response_format'] );
				$die_html = null;
				try {
					$this->export_controller( new PortabilityReadinessSpySecretsFile( false ) )->handle_export();
					self::fail( 'Expected non-JS export failure to invoke wp_die().' );
				} catch ( RuntimeException $die ) {
					$die_html = $die->getMessage();
				}
				$die_xpath = $this->xpath_for_html( $die_html );
				self::assertSame( 1.0, $die_xpath->evaluate( 'count(//a[@href="' . $expected_url . '" and .="Encrypted credential storage"])' ) );
				self::assertSame( 'Encrypted credential storage is unavailable, so Booster did not export credentials.', trim( html_entity_decode( wp_strip_all_tags( $die_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			}

			// 3. Omitting link_url (e.g. unauthorized user) keeps both JSON and wp_die plain text without a link.
			$failure_method = ( new ReflectionClass( PortabilityController::class ) )->getMethod( 'export_failure' );
			$controller     = $this->export_controller( new PortabilityReadinessSpySecretsFile( false ) );
			$template       = '%1$sEncrypted credential storage%2$s is unavailable, so Booster did not export credentials.';
			$plain          = 'Encrypted credential storage is unavailable, so Booster did not export credentials.';

			$_POST['response_format'] = 'json';
			$unlinked_json            = $failure_method->invoke( $controller, $plain, 409, null, null, null, null, $template, null );
			self::assertIsArray( $unlinked_json );
			self::assertSame( $plain, $unlinked_json['data']['message'] );
			self::assertArrayNotHasKey( 'link', $unlinked_json['data'] );
			self::assertArrayNotHasKey( 'message_html', $unlinked_json['data'] );

			unset( $_POST['response_format'] );
			try {
				$failure_method->invoke( $controller, $plain, 409, null, null, null, null, $template, null );
				self::fail( 'Expected unlinked non-JS export failure to invoke wp_die().' );
			} catch ( RuntimeException $die ) {
				self::assertSame( $plain, $die->getMessage() );
				self::assertStringNotContainsString( '<a', $die->getMessage() );
			}
		} finally {
			if ( null === $previous_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous_multisite;
			}
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
			} else {
				$GLOBALS['ran_booster_repository_admin_capabilities'] = $previous_capabilities;
			}
		}
	}

	public function test_native_review_advances_timed_out_cursor_and_applies_parent_theme_before_child(): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$now             = 0.0;
		$executed        = array();
		/** @var array<string, \RAN\Theme> $installed */
		$installed = array();
		$blueprint = new PackageBlueprint(
			array(
				new BlueprintPackage(
					'theme',
					'acme-child',
					'Acme Child',
					'gh',
					'repo-acme-child',
					'owner/acme-child',
					'main',
					null,
					requirements: array(
						'basis'             => 'installed_headers',
						'observed_identity' => array(),
						'declarations'      => array( 'parent_theme' => 'storefront' ),
					)
				),
				new BlueprintPackage( 'theme', 'storefront', 'Storefront', 'gh', 'repo-storefront', 'owner/storefront', 'main', null ),
				new BlueprintPackage( 'plugin', 'zeta/zeta.php', 'Zeta', 'gh', 'repo-zeta', 'owner/zeta', 'main', null ),
			)
		);
		$file      = $this->blueprint_archive( $blueprint );
		$secrets   = new PortabilityReadinessSpySecretsFile( true );
		$provider  = $this->createStub( \RAN\RepositoryProvider\RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new \RAN\RepositoryProvider\ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static function ( \RAN\RepositoryProvider\RepositoryLookupRequest $request ) use ( &$now ): \RAN\RepositoryProvider\RepositoryDescriptor {
				$now += 9.0;
				$slug = substr( $request->locator, 6 );
				return new \RAN\RepositoryProvider\RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, $slug, 'repo-' . $slug, false, 'main', null );
			}
		);
		$registry = new ProviderRegistry( array( $provider ), new ProviderSecretPolicyCatalog() );
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$has      = static function ( string $slug ) use ( &$installed ): bool {
			return isset( $installed[ $slug ] );
		};
		$find     = static function ( string $slug ) use ( &$installed ): \RAN\Theme {
			return $installed[ $slug ] ?? throw new \RAN\Storage\ThemeNotFound();
		};
		$themes->method( 'is_installed' )->willReturnCallback( $has );
		$themes->method( 'has_management_record' )->willReturnCallback( $has );
		$themes->method( 'from_slug' )->willReturnCallback( $find );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( $find );
		$coordinator = $this->createStub( \RAN\Deployment\DeploymentCoordinator::class );
		$coordinator->method( 'execute_manual' )->willReturnCallback(
			static function ( \RAN\PackageOperation $operation ) use ( &$executed, &$installed ): array {
				$id         = substr( (string) $operation->repository, 6 );
				$executed[] = $id;
				if ( 'acme-child' === $id && ! isset( $installed['storefront'] ) ) {
					return array(
						'status'         => 'failed',
						'correlation_id' => str_repeat( 'f', 32 ),
						'outcome_code'   => \RAN\Deployment\DeploymentOutcome::CODE_UPGRADER_FAILED,
					);
				}
				$theme = new class( $id ) extends \RAN\Theme {
					public function __construct( string $slug = '' ) {
						$this->stylesheet = $slug;
						$this->name       = $slug;
					}
				};
				$theme->set_repository( new ManagedRepository( 'gh', 'owner/' . $id, 'repo-' . $id, 'main', false ) );
				$theme->set_deployment_policy( DeploymentPolicy::DISABLED );
				$installed[ $id ] = $theme;
				return array(
					'status'         => 'succeeded',
					'correlation_id' => str_repeat( 'a', 32 ),
					'outcome_code'   => \RAN\Deployment\DeploymentOutcome::CODE_DEPLOYED,
				);
			}
		);
		$lock       = $this->createStub( WordPressUpdaterLock::class );
		$operations = new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, $this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ), null, $lock ),
			$lock,
			new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) )
		);
		$controller = new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier(
					$registry,
					$secrets,
					static function () use ( &$now ): float {
						return $now;
					}
				),
				$operations,
				$secrets,
				providers: $registry
			),
			new ProviderSettingsPresenter( $registry, $secrets, new \RAN\Storage\CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ), null, new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore() )
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->set_uploaded_blueprint( $file );
		try {
			// Canonical archive order: row 0 = plugin zeta/zeta.php, row 1 = theme acme-child, row 2 = theme storefront.
			$_POST['action'] = PortabilityController::PREVIEW_ACTION;
			$review_one      = $controller->handle_native_request();
			$xpath_one       = $this->xpath_for_html( (string) ( $review_one['portability_native_review_html'] ?? '' ) );
			self::assertSame( 'install', $review_one['portability_native_review_rows'][0]['action'] ?? null );
			self::assertSame( 'blocked', $review_one['portability_native_review_rows'][2]['action'] ?? null );
			self::assertSame( '1', (string) $xpath_one->evaluate( 'string(//input[@name="review_start"][@data-portability-review-start]/@value)' ) );
			self::assertSame( '0', (string) $xpath_one->evaluate( 'string(//tr[@data-portability-row="0"]/@data-portability-apply-order)' ) );
			self::assertSame( '2', (string) $xpath_one->evaluate( 'string(//tr[@data-portability-row="1"]/@data-portability-apply-order)' ) );
			self::assertSame( '1', (string) $xpath_one->evaluate( 'string(//tr[@data-portability-row="2"]/@data-portability-apply-order)' ) );

			$_POST['review_start'] = '1';
			$review_two            = $controller->handle_native_request();
			$xpath_two             = $this->xpath_for_html( (string) ( $review_two['portability_native_review_html'] ?? '' ) );
			$digest_two            = (string) $xpath_two->evaluate( 'string(//input[@name="review_credentials_digest"]/@value)' );
			self::assertSame( 'install', $review_two['portability_native_review_rows'][1]['action'] ?? null );
			self::assertSame( '2', (string) $xpath_two->evaluate( 'string(//input[@name="review_start"][@data-portability-review-start]/@value)' ) );
			self::assertSame( '1', (string) $xpath_two->evaluate( 'string(//input[@name="review_current_start"][@data-portability-review-current-start]/@value)' ) );

			// Changed credential choices during no-JS Update review repeat the current window (row 1) instead of skipping to row 2.
			$_POST['review_start']              = '2';
			$_POST['review_current_start']      = '1';
			$_POST['review_credentials_digest'] = str_repeat( '0', 64 );
			$review_repeat                      = $controller->handle_native_request();
			self::assertSame( 'install', $review_repeat['portability_native_review_rows'][1]['action'] ?? null );
			self::assertSame( 'blocked', $review_repeat['portability_native_review_rows'][2]['action'] ?? null );

			// Unchanged credential choices advance to the next window (row 2).
			$_POST['review_credentials_digest'] = $digest_two;
			$review_three                       = $controller->handle_native_request();
			self::assertSame( 'install', $review_three['portability_native_review_rows'][2]['action'] ?? null );

			unset( $_POST['review_start'], $_POST['review_current_start'], $_POST['review_credentials_digest'] );
			$_POST['action']            = PortabilityController::APPLY_ACTION;
			$_POST['selected_rows']     = array( '1', '2' );
			$_POST['row_actions']       = array(
				1 => 'install',
				2 => 'install',
			);
			$_POST['row_review_nonces'] = array(
				1 => $review_two['portability_native_review_rows'][1]['review_nonce'],
				2 => $review_three['portability_native_review_rows'][2]['review_nonce'],
			);
			$applied                    = $controller->handle_native_request();
			self::assertSame( array( 'storefront', 'acme-child' ), $executed );
			self::assertSame( 'installed', $applied['portability_native_apply_results'][0]['status'] ?? null );
			self::assertSame( 'installed', $applied['portability_native_apply_results'][1]['status'] ?? null );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temporary file is outside WordPress media handling.
			unlink( $file );
			if ( null === $original_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_method;
			}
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

	public function __construct( private readonly bool $ready ) {
		parent::__construct( null, array(), new ProviderSecretPolicyCatalog() );
	}

	public function assert_managed_storage_ready(): void {
		++$this->readiness_checks;
		if ( ! $this->ready ) {
			throw new RuntimeException( 'Test target storage is unavailable.' );
		}
	}

	/** @return list<string> */
	public function import_credentials_if_absent( #[\SensitiveParameter] PackageBlueprint $blueprint, #[\SensitiveParameter] BlueprintCredential ...$credentials ): array {
		++$this->import_calls;

		return parent::import_credentials_if_absent( $blueprint, ...$credentials );
	}

	public function credential_material( ProviderCode|string $provider, ?string $id = null ): ?array {
		$this->material_reads[] = $id;

		return parent::credential_material( $provider, $id );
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
	// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Test double preserves the WordPress signature when WordPress is absent.
	function wp_salt( string $scheme = 'auth' ): string {
		if ( function_exists( '\\wp_salt' ) ) {
			return \wp_salt( $scheme );
		}

		return is_string( $GLOBALS['ran_booster_test_wp_salt'] ?? null ) ? $GLOBALS['ran_booster_test_wp_salt'] : 'fixture-nonce-salt';
	}
}
