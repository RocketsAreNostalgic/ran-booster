<?php
/**
 * Unit tests for InstallationFacts environment, configuration, and component observations.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Extension\ExtensionMetadata;
use RAN\RepositoryProvider\{CredentialValidationResult, CredentialValidator, ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderDiagnostics, ProviderMetadata, ProviderRegistry, RepositoryProvider};
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Support\{StubRepositoryProvider, TempDirectoryTrait};
use RAN\Troubleshooting\{InstallationFacts, SupportReport};

/** Contracts for passive local installation observations and closed support-report boundaries. */
final class InstallationFactsTest extends TestCase {
	use TempDirectoryTrait;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_configuration_saved_preference_webhook_limit_and_enabled_email_disabled_advisories_constants(): void {
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = array( 'security_advisories' => false );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );

		self::assertFalse( defined( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' ) );
		$facts = new InstallationFacts( new ProviderRegistry() );
		$rows  = $facts->core_configuration();
		self::assertSame(
			array( 'Disabled; source=saved', 'Enabled; source=default', '16; source=default' ),
			array( $rows['RAN_BOOSTER_ADVISORIES'], $rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'], $rows['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] )
		);

		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 32 );
		self::assertSame( '32; source=code; locked', $facts->core_configuration()['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] );
		self::assert_staged_boolean_preference_constants( true, 'Enabled; source=code; locked', false, 'Disabled; source=code; locked', true );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_catalogue_joins_version_precedence_and_disabled_email_enabled_advisories_constants(): void {
		self::assert_staged_boolean_preference_constants( false, 'Disabled; source=code; locked', true, 'Enabled; source=code; locked', true );

		self::assertFalse( defined( 'WP_PLUGIN_DIR' ) );
		foreach ( array( 'SupportReportWordPressFunctions', 'ExtensionDeclarationFunctions', 'InactivePluginFunction', 'OfficialBitbucketProviderFixture', 'CustomBitbucketProviderFixture' ) as $fixture ) {
			require_once __DIR__ . '/' . $fixture . '.php';
		}

		$root = $this->make_temp_dir( 'booster-components-' );
		TroubleshootingTestFixtures::write_file( $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php', '<?php throw new Exception("must not execute");' );
		define( 'WP_PLUGIN_DIR', $root );

		$addons = TroubleshootingTestFixtures::addon_registry( TroubleshootingTestFixtures::addon_tab( 'ran-booster-bitbucket', 'bitbucket', 'Bitbucket' ) );
		foreach ( array( false, true ) as $active ) {
			$GLOBALS['ran_booster_test_plugin_active'] = $active;
			$rows                                      = ( new InstallationFacts( new ProviderRegistry( array( new \RAN\Booster\Bitbucket\CustomBitbucketProvider() ) ), add_ons: $addons ) )->components();
			self::assertCount( 3, $rows );
			self::assertSame( 'Custom provider', $rows[0]['Name'] );
			self::assertStringContainsString( 'CredentialValidator', $rows[0]['Capabilities'] );
			self::assertArrayNotHasKey( 'Installed', $rows[0] );
			self::assertSame( array( 'bitbucket', 'Admitted' ), array( $rows[1]['Tab'], $rows[1]['Admission'] ) );
			self::assertArrayNotHasKey( 'Installed', $rows[1] );
			self::assertSame( array( 'Bitbucket Cloud', $active ? 'Yes' : 'No', '1.0.0-beta.41' ), array( $rows[2]['Name'], $rows[2]['Active'], $rows[2]['Version'] ) );
			self::assertArrayNotHasKey( 'Admission', $rows[2] );
			self::assertNotContains( 'WP Pusher Migrator', array_column( $rows, 'Name' ) );
		}

		$official = new ProviderRegistry( array( new \RAN\Booster\Bitbucket\BitbucketProvider() ) );
		$rows     = ( new InstallationFacts( $official, add_ons: $addons ) )->components();
		self::assertCount( 1, $rows );
		self::assertSame( array( 'bb', 'Yes', 'ran-booster-bitbucket' ), array( $rows[0]['Provider'], $rows[0]['Active'], $rows[0]['Add-on'] ) );

		$GLOBALS['ran_booster_test_plugin_active'] = false;
		$rows                                      = ( new InstallationFacts( new ProviderRegistry() ) )->components();
		self::assertCount( 1, $rows );
		self::assertSame( array( 'No', 'Bitbucket Cloud' ), array( $rows[0]['Active'], $rows[0]['Plugin Name'] ) );

		$GLOBALS['ran_booster_test_plugin_active'] = true;
		$declared_addon                            = TroubleshootingTestFixtures::addon_registry( TroubleshootingTestFixtures::addon_tab( 'ran-booster-bitbucket', 'bitbucket', 'Bitbucket', new ExtensionMetadata( version: 'dev-main' ) ) );
		foreach ( array( array( '1.4.2', $declared_addon, '1.4.2' ), array( '1.4.2-preview.1', $declared_addon, '1.4.2-preview.1' ), array( '', $declared_addon, 'dev-main' ), array( '', $addons, 'Unknown' ) ) as list( $header_version, $addon_set, $expected_version ) ) {
			$GLOBALS['ran_booster_support_version'] = $header_version;
			$facts                                  = new InstallationFacts( $official, add_ons: $addon_set );
			$rows                                   = $facts->components();
			self::assertCount( 1, $rows );
			self::assertSame( $expected_version, $rows[0]['Version'] );
			if ( '1.4.2-preview.1' === $header_version ) {
				TroubleshootingTestFixtures::assert_assoc( TroubleshootingTestFixtures::decode_json( ( new SupportReport( $facts ) )->generate( array() )['text'] )['sections']['installation']['data']['components'][0], name: 'Bitbucket Cloud', version: 'Unknown' );
			}
		}

		// Plugin Name header resolves for active and inactive extensions (provider + migrator) and never leaks to SupportReport.
		TroubleshootingTestFixtures::write_file( $root . '/ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php', '<?php throw new Exception("must not execute");' );
		$GLOBALS['ran_booster_support_version']      = '1.0.0-beta.41';
		$GLOBALS['ran_booster_support_plugin_names'] = array(
			'ran-booster-bitbucket.php'          => '  RAN Booster for Bitbucket Cloud  ',
			'ran-booster-wp-pusher-migrator.php' => 'RAN Booster Migrator for WP Pusher',
		);
		foreach ( array( true, false ) as $is_active ) {
			$GLOBALS['ran_booster_test_plugin_active'] = $is_active;
			$facts_with_headers                        = new InstallationFacts( $is_active ? $official : new ProviderRegistry() );
			$header_rows                               = array_column( $facts_with_headers->components(), null, 'Name' );
			self::assertSame( 'RAN Booster for Bitbucket Cloud', $header_rows['Bitbucket Cloud']['Plugin Name'] ?? null );
			self::assertSame( 'RAN Booster Migrator for WP Pusher', $header_rows['WP Pusher Migrator']['Plugin Name'] ?? null );
			$report_text = ( new SupportReport( $facts_with_headers ) )->generate( array() )['text'];
			foreach ( TroubleshootingTestFixtures::decode_json( $report_text )['sections']['installation']['data']['components'] as $exported_component ) {
				self::assertArrayNotHasKey( 'plugin_name', $exported_component );
				self::assertArrayNotHasKey( 'Plugin Name', $exported_component );
			}
			TroubleshootingTestFixtures::assert_none_contained( array( 'RAN Booster for Bitbucket Cloud', 'RAN Booster Migrator for WP Pusher', 'plugins.php', '<a ' ), $report_text );
		}
		unset( $GLOBALS['ran_booster_support_plugin_names'] );

		$GLOBALS['ran_booster_support_version'] = '1.0.0+private-version-canary';
		self::assertSame( 'Unknown', ( new InstallationFacts( new ProviderRegistry() ) )->core()['installed_version'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_environment_file_mod_policies_and_invalid_string_preference_constants(): void {
		self::assert_staged_boolean_preference_constants( 'yes', 'Invalid; effective default Enabled', 'yes', 'Invalid; effective default Disabled', true );

		self::assertFalse( defined( 'WP_PLUGIN_DIR' ) || defined( 'WPMU_PLUGIN_DIR' ) || defined( 'DISALLOW_FILE_MODS' ) );
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/SupportReportWordPressFunctions.php';

		$root        = $this->make_temp_dir( 'booster-file-mod-env-' );
		$plugin_dir  = $root . '/private-host-path/plugins';
		$mu_dir      = $root . '/private-host-path/mu-plugins';
		$plugin_file = $plugin_dir . '/acme-private-client/acme-private-client.php';
		$canary_file = $plugin_dir . '/ghp_secret_canary_plugin/lock.php';
		$mu_file     = $mu_dir . '/managed-host-lock.php';
		foreach ( array( $plugin_file, $canary_file, $mu_file ) as $path ) {
			TroubleshootingTestFixtures::write_file( $path, "<?php\nreturn static fn (): bool => false;\n" );
		}

		define( 'WP_PLUGIN_DIR', $plugin_dir );
		define( 'WPMU_PLUGIN_DIR', $mu_dir );
		$plugin_closure                                   = require $plugin_file;
		$canary_closure                                   = require $canary_file;
		$mu_closure                                       = require $mu_file;
		$GLOBALS['ran_booster_diagnostic_policy_allowed'] = false;

		self::set_file_mod_filter_callbacks( array( $plugin_closure ) );
		$facts       = new InstallationFacts( new ProviderRegistry() );
		$rows        = $facts->environment();
		$report_json = ( new SupportReport( $facts ) )->generate( array() )['text'];
		self::assertSame( array( 'Default', 'Disabled (file_mod_allowed filter)' ), array( $rows['DISALLOW_FILE_MODS'], $rows['File modifications'] ) );
		self::assertStringContainsString( '"file_modifications": "Disabled (file_mod_allowed filter)"', $report_json );
		TroubleshootingTestFixtures::assert_none_contained( array( 'acme-private-client', 'private-host-path' ), implode( ' ', $rows ), $report_json );

		foreach ( array(
			array( array( $plugin_closure ), array( array( 'plugin', 'acme-private-client' ) ) ),
			array( array( 'strlen', $plugin_closure ), array() ),
			array( array( $mu_closure, $plugin_closure ), array( array( 'mu_plugin', 'managed-host-lock.php' ), array( 'plugin', 'acme-private-client' ) ) ),
			array( array( $canary_closure ), array() ),
		) as list( $callbacks, $expected_sources ) ) {
			self::set_file_mod_filter_callbacks( $callbacks );
			self::assertSame( array( 'filter', $expected_sources ), InstallationFacts::file_mod_restriction_cause() );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress policy constant.
		define( 'DISALLOW_FILE_MODS', true );
		$GLOBALS['ran_booster_diagnostic_policy_allowed'] = true;
		$constant_rows                                    = ( new InstallationFacts( new ProviderRegistry() ) )->environment();
		self::assertSame( array( 'Enabled', 'Disabled (DISALLOW_FILE_MODS)' ), array( $constant_rows['DISALLOW_FILE_MODS'], $constant_rows['File modifications'] ) );
		self::assertSame( array( 'constant', array() ), InstallationFacts::file_mod_restriction_cause() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_configuration_redaction_api_markers_and_invalid_integer_preference_constants(): void {
		require_once __DIR__ . '/SupportReportWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type'] = 'production';

		$gh_canary = 'ghp_SecretTokenCanaryValue1234567890';
		$bb_canary = 'ATBB_StructuredSecretCanary987654321';
		define( 'RAN_BOOSTER_GH_TOKEN', $gh_canary );
		define( 'RAN_BOOSTER_BB_TOKEN', TroubleshootingTestFixtures::assoc( workspace: 'private-workspace-canary', email: 'secret-email-canary@example.test', token: $bb_canary ) );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/path-canary' );
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 1 );
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 65 );
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', ProviderRegistry::API_VERSION );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', AdminAddOnRegistry::API_VERSION );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', AdminInteractionFacade::API_VERSION );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION + 1 );

		self::assert_configuration_rows(
			( new InstallationFacts( new ProviderRegistry() ) )->core_configuration(),
			array(
				'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'   => 'Configured; value withheld',
				'RAN_BOOSTER_PROVIDER_API_VERSION'    => (string) ProviderRegistry::API_VERSION,
				'RAN_BOOSTER_ADDON_API_VERSION'       => (string) AdminAddOnRegistry::API_VERSION,
				'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => (string) AdminInteractionFacade::API_VERSION,
				'RAN_BOOSTER_PORTABILITY_API_VERSION' => 'Invalid',
			),
			array( 'RAN_BOOSTER_GITHUB_TOKEN', 'RAN_BOOSTER_GH_TOKEN' )
		);

		$forbidden_policy_calls = 0;
		$facts                  = new InstallationFacts(
			new ProviderRegistry(
				array(
					self::provider_with_constants( 'gh', 'GitHub', array( 'RAN_BOOSTER_GH_TOKEN', 'DB_PASSWORD', 'invalid name' ), $forbidden_policy_calls ),
					self::provider_with_constants( 'bb', 'Bitbucket', array( 'RAN_BOOSTER_BB_TOKEN' ), $forbidden_policy_calls ),
					self::provider_with_constants( 'gl', 'GitLab', array( 'RAN_BOOSTER_GL_TOKEN' ), $forbidden_policy_calls ),
				)
			)
		);
		$rows                   = $facts->core_configuration();
		self::assertSame( 0, $forbidden_policy_calls );
		self::assert_configuration_rows(
			$rows,
			array(
				'RAN_BOOSTER_ALLOW_BRANCH_SOURCES'      => 'Enabled; source=code; locked',
				'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' => 'Enabled; source=default',
				'RAN_BOOSTER_ADVISORIES'                => 'Enabled; source=default',
				'RAN_BOOSTER_GH_TOKEN'                  => 'Configured; value withheld',
				'RAN_BOOSTER_BB_TOKEN'                  => 'Configured; value withheld',
				'RAN_BOOSTER_GL_TOKEN'                  => 'Undefined',
				'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'     => 'Configured; value withheld',
				'RAN_BOOSTER_MAX_DOWNLOAD_BYTES'        => 'Invalid code value; archive admission refused',
				'RAN_BOOSTER_MAX_WEBHOOK_SECRETS'       => 'Invalid; effective default 16',
			),
			array( 'RAN_BOOSTER_ALLOW_PRERELEASE_SOURCES', 'RAN_BOOSTER_ALLOW_DOWNGRADES', 'RAN_BOOSTER_GITHUB_TOKEN', 'DB_PASSWORD', 'invalid name' )
		);

		$report_text = ( new SupportReport( $facts ) )->generate( array( 'state' => 'configured' ) )['text'];
		TroubleshootingTestFixtures::assert_none_contained( array( 'canary', 'ghp_', 'ATBB_', $gh_canary, $bb_canary, 'private-workspace-canary', 'secret-email-canary' ), implode( ' ', $rows ), $report_text );
		self::assert_staged_boolean_preference_constants( 0, 'Invalid; effective default Enabled', 1, 'Invalid; effective default Disabled', false );
	}

	public function test_environment_uses_selected_technical_fields_and_strips_identity(): void {
		$rows = self::observe_environment( '7.0.1', 'nginx/1.28.0 private-host-canary.test (private account)', TroubleshootingTestFixtures::db_wpdb() );
		self::assertSame( array( '7.0.1', '8.4.6', 'nginx/1.28.0', PHP_SAPI ), array( $rows['WordPress'], $rows['Database'], $rows['Web server'], $rows['PHP SAPI'] ) );
		self::assertStringNotContainsString( 'private', implode( ' ', $rows ) );
		foreach ( array( 'zip', 'sodium', 'curl', 'json', 'openssl', 'mbstring' ) as $extension ) {
			self::assertContains( $rows[ 'PHP extension ' . $extension ], array( 'Present', 'Absent' ) );
		}
	}

	public function test_unknown_environment_and_malformed_versions_do_not_escape_the_boundary(): void {
		$rows = self::observe_environment( "7.0.1\nprivate-version-canary", "private-host-canary\xff", new \stdClass() );
		self::assertSame( array( 'Unknown', 'Unknown', 'Unknown' ), array( $rows['WordPress'], $rows['Database'], $rows['Web server'] ) );
		foreach ( array( 'V1.2.3', 'vv1.2.3', 'v', 'v-beta', '1.2.3+private-customer', '1.2.3-private-client', "1.2.3\0", "1.2.3\xff", str_repeat( '1', 81 ), array(), null ) as $unshareable ) {
			self::assertSame( 'Unknown', InstallationFacts::version( $unshareable ) );
		}
		foreach ( array( '1.2.3', '1.0.0-beta.41', '8.5.0', '1.0.0-rc.2', 'v1.0.0-beta.21' ) as $version ) {
			self::assertSame( $version, InstallationFacts::version( $version ) );
		}
	}

	public function test_components_reuse_registered_local_metadata_and_bound_admitted_rows(): void {
		$providers = array_map( static fn ( int $i ): SupportReportProvider => new SupportReportProvider( 'provider' . $i, 'Component ' . $i ), range( 0, 39 ) );
		$registry  = new ProviderRegistry( $providers );
		foreach ( $providers as $provider ) {
			$provider->registered = true;
		}
		$facts      = new InstallationFacts( $registry, installed_version: '1.0.0+private-version-canary' );
		$components = $facts->components();
		self::assertCount( 32, $components );
		self::assertTrue( $facts->components_truncated() );
		self::assertSame(
			array( 'Component 0', 'Available locally; remote access not checked', $facts->implementation( 'provider0' ), 'provider31', 'Unknown' ),
			array( $components[0]['Name'], $components[0]['Availability'], $components[0]['Implementation'], $components[31]['Provider'], $facts->core()['installed_version'] )
		);
	}

	public function test_the_github_row_names_its_supplier_and_stays_listed_while_a_claim_keeps_it_unregistered(): void {
		$row                 = static function ( ?string $supplier, bool $registered ): ?array {
			$providers = $registered ? array( new SupportReportProvider( 'gh', 'GitHub' ), new SupportReportProvider( 'bb', 'Bitbucket' ) ) : array( new SupportReportProvider( 'bb', 'Bitbucket' ) );
			$registry  = new ProviderRegistry( $providers );
			if ( null !== $supplier ) {
				GitHubSupplierState::apply( $registry, $supplier, array( 'alpha' ) );
			}
			foreach ( $providers as $provider ) {
				$provider->registered = true;
			}
			return array_column( ( new InstallationFacts( $registry ) )->components(), null, 'Provider' )['gh'] ?? null;
		};
		$unregistered_github = array(
			'Name'         => 'GitHub',
			'Provider'     => 'gh',
			'Admission'    => 'Not admitted',
			'Selection'    => 'Not applicable',
			'Availability' => 'Unavailable',
		);

		$bundled = $row( ProviderRegistry::GITHUB_BUNDLED, true );
		self::assertIsArray( $bundled );
		self::assertSame( array( 'Included with Booster', 'Admitted' ), array( $bundled['Supplier'] ?? null, $bundled['Admission'] ?? null ) );
		self::assertSame( 'Add-on', $row( 'alpha', true )['Supplier'] ?? null );
		self::assertSame( array_replace( $unregistered_github, array( 'Supplier' => 'Add-on failed to load' ) ), $row( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, false ) );
		self::assertSame( 'More than one add-on', $row( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, false )['Supplier'] ?? null );
		self::assertArrayNotHasKey( 'Supplier', (array) $row( null, true ) );
		self::assertNull( $row( null, false ) );

		$bundled_failed = new ProviderRegistry( array( new SupportReportProvider( 'bb', 'Bitbucket' ) ) );
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $bundled_failed, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $bundled_failed, true );
		self::assertSame(
			array_replace( $unregistered_github, array( 'Supplier' => 'Included module failed to load' ) ),
			array_column( ( new InstallationFacts( $bundled_failed ) )->components(), null, 'Provider' )['gh'] ?? null
		);
	}

	public function test_future_provider_capabilities_are_observed_without_callbacks(): void {
		$provider = new class(
			new ProviderMetadata( ProviderCode::parse( 'gl' ), 'GitLab', 'https://gitlab.example/', 'Owner' ),
			( new SupportReportProvider() )->get_provider_diagnostics()
		) extends StubRepositoryProvider implements CredentialValidator {
			public function validate_credential( string $credential_id ): CredentialValidationResult {
				throw new \RuntimeException( 'Credential validation must not run: ' . $credential_id );
			}
		};
		$rows     = ( new InstallationFacts( new ProviderRegistry( array( $provider ) ) ) )->components();
		self::assertSame( 'GitLab', $rows[0]['Name'] );
		self::assertStringContainsString( 'CredentialValidator', $rows[0]['Capabilities'] );
	}

	public function test_registered_addons_share_provider_bound_without_running_renderers(): void {
		$tabs       = array_map( static fn ( int $i ) => TroubleshootingTestFixtures::addon_tab( 'addon' . $i, 'addon' . $i, 'Private Addon ' . $i ), range( 0, 34 ) );
		$facts      = new InstallationFacts( new ProviderRegistry(), add_ons: TroubleshootingTestFixtures::addon_registry( ...$tabs ) );
		$components = $facts->components();
		self::assertCount( 32, $components );
		self::assertSame( array( true, 'Private Addon 31', 'Unknown', 'Admitted' ), array( $facts->components_truncated(), $components[31]['Name'], $components[0]['Version'], $components[0]['Admission'] ) );
		self::assertFalse( ( new InstallationFacts( new ProviderRegistry(), add_ons: new AdminAddOnRegistry() ) )->components_truncated() );
	}

	public function test_components_resolve_declared_extension_metadata_versions_without_narrowing_composer_versions(): void {
		$diagnostics = ( new SupportReportProvider() )->get_provider_diagnostics();
		$ext         = static fn ( string $code, string $label, ?ExtensionMetadata $meta ): RepositoryProvider => new StubRepositoryProvider( new ProviderMetadata( ProviderCode::parse( $code ), $label, 'https://example.test/', 'Owner', null, 1, $meta ), $diagnostics );
		$registry    = new ProviderRegistry(
			array(
				$ext( 'gh', 'GitHub', new ExtensionMetadata( version: 'v1.0.0-beta.34' ) ),
				$ext( 'gl', 'GitLab', new ExtensionMetadata( version: 'dev-main' ) ),
				$ext( 'gt', 'Gitea', new ExtensionMetadata( version: '1.2.3+build.42' ) ),
				$ext( 'cb', 'Codeberg', new ExtensionMetadata() ),
				$ext( 'sf', 'SourceForge', null ),
			)
		);
		GitHubSupplierState::apply( $registry, ProviderRegistry::GITHUB_BUNDLED );

		$addons  = TroubleshootingTestFixtures::addon_registry(
			TroubleshootingTestFixtures::addon_tab( 'ran-addon-declared', 'declared', 'Declared Add-on', new ExtensionMetadata( version: 'dev-feature_1' ) ),
			TroubleshootingTestFixtures::addon_tab( 'ran-addon-empty', 'empty', 'Versionless Add-on', new ExtensionMetadata() )
		);
		$by_name = array_column( ( new InstallationFacts( $registry, add_ons: $addons ) )->components(), null, 'Name' );
		self::assertSame( 'Included with Booster', $by_name['GitHub']['Supplier'] ?? null );
		self::assertSame(
			array(
				'GitHub'             => 'v1.0.0-beta.34',
				'GitLab'             => 'dev-main',
				'Gitea'              => '1.2.3+build.42',
				'Codeberg'           => 'Unknown',
				'SourceForge'        => 'Unknown',
				'Declared Add-on'    => 'dev-feature_1',
				'Versionless Add-on' => 'Unknown',
			),
			array_column( $by_name, 'Version', 'Name' )
		);
	}

	/** Defines email before advisories so swapping either constant name fails immediately. */
	private static function assert_staged_boolean_preference_constants( mixed $email_value, string $expected_email, mixed $advisories_value, string $expected_advisories, bool $with_saved_options ): void {
		if ( $with_saved_options ) {
			require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
			unset( $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
		}
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		self::assertFalse( defined( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' ) || defined( 'RAN_BOOSTER_ADVISORIES' ) );

		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $email_value );
		$email_only = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertSame( array( $expected_email, 'Enabled; source=default' ), array( $email_only['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'], $email_only['RAN_BOOSTER_ADVISORIES'] ) );

		define( 'RAN_BOOSTER_ADVISORIES', $advisories_value );
		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertSame( array( $expected_email, $expected_advisories ), array( $rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'], $rows['RAN_BOOSTER_ADVISORIES'] ) );

		if ( $with_saved_options ) {
			$GLOBALS['ran_booster_general_preference_raw'] = 'not-an-array';
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			$malformed = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
			self::assertSame( array( $expected_email, $expected_advisories ), array( $malformed['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'], $malformed['RAN_BOOSTER_ADVISORIES'] ) );
			unset( $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
		}
	}

	/**
	 * @param array<string,string> $rows
	 * @param array<string,string> $expected
	 * @param list<string>         $absent_keys
	 */
	private static function assert_configuration_rows( array $rows, array $expected, array $absent_keys ): void {
		foreach ( $absent_keys as $absent_key ) {
			self::assertArrayNotHasKey( $absent_key, $rows );
		}
		TroubleshootingTestFixtures::assert_fields( $rows, $expected );
	}

	/** @param list<string> $constant_names */
	private static function provider_with_constants( string $code, string $label, array $constant_names, int &$forbidden_calls ): RepositoryProvider {
		return new class(
			new ProviderMetadata( ProviderCode::parse( $code ), $label, 'https://' . $code . '.example/', 'Owner' ),
			( new SupportReportProvider() )->get_provider_diagnostics(),
			$code,
			$constant_names,
			$forbidden_calls
		) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier, ProviderCredentialPolicy {
			/** @param list<string> $constant_names */
			public function __construct( ProviderMetadata $metadata, ProviderDiagnostics $diagnostics, private readonly string $code, private readonly array $constant_names, private int &$forbidden_calls ) {
				parent::__construct( $metadata, $diagnostics );
			}
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this;
			}
			public function get_provider(): ProviderCode {
				return ProviderCode::parse( $this->code );
			}
			public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
				++$this->forbidden_calls;
				unset( $metadata, $secret );
				throw new \RuntimeException( 'Passive inspection must not normalize credentials.' );
			}
			public function get_constant_names(): array {
				return $this->constant_names;
			}
			public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
				++$this->forbidden_calls;
				unset( $constants );
				throw new \RuntimeException( 'Passive inspection must not read constant secrets.' );
			}
			public function validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
				++$this->forbidden_calls;
				unset( $metadata, $secret );
				throw new \RuntimeException( 'Passive inspection must not validate credentials.' );
			}
		};
	}

	/** @return array<string,string> */
	private static function observe_environment( mixed $wp_version, string $server_software, object $wpdb ): array {
		$sentinel = new \stdClass();
		$prev_wp  = array_key_exists( 'wp_version', $GLOBALS ) ? $GLOBALS['wp_version'] : $sentinel;
		$prev_srv = array_key_exists( 'SERVER_SOFTWARE', $_SERVER ) ? $_SERVER['SERVER_SOFTWARE'] : $sentinel;
		$apply    = static function ( mixed $version, mixed $software ) use ( $sentinel ): void {
			unset( $GLOBALS['wp_version'], $_SERVER['SERVER_SOFTWARE'] );
			if ( $sentinel !== $version ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Set or restore wp_version fixture for environment() tests.
				$GLOBALS['wp_version'] = $version;
			}
			if ( $sentinel !== $software ) {
				$_SERVER['SERVER_SOFTWARE'] = $software;
			}
		};
		$apply( $wp_version, $server_software );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Runtime-fact boundary fixture, never a live WordPress connection.
		$GLOBALS['wpdb'] = $wpdb;
		try {
			return ( new InstallationFacts( new ProviderRegistry() ) )->environment();
		} finally {
			unset( $GLOBALS['wpdb'] );
			$apply( $prev_wp, $prev_srv );
		}
	}

	/** @param list<mixed> $callbacks */
	private static function set_file_mod_filter_callbacks( array $callbacks ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for file_mod_allowed attribution tests.
		$GLOBALS['wp_filter'] = array(
			'file_mod_allowed' => (object) array(
				'callbacks' => array( 10 => array_map( static fn ( mixed $callback ): array => array( 'function' => $callback ), $callbacks ) ),
			),
		);
	}
}
