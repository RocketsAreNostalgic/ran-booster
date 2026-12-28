<?php
/**
 * Unit tests for InstallationFacts environment, configuration, and component observations.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Extension\ExtensionMetadata;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;

/** Contracts for passive local installation observations and closed support-report boundaries. */
final class InstallationFactsTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_configuration_saved_preference_webhook_limit_and_enabled_email_disabled_advisories_constants(): void {
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = array( 'security_advisories' => false );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );

		self::assertFalse( defined( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' ) );
		$facts       = new InstallationFacts( new ProviderRegistry() );
		$before_rows = $facts->core_configuration();
		self::assertSame( 'Disabled; source=saved', $before_rows['RAN_BOOSTER_ADVISORIES'] );
		self::assertSame( 'Enabled; source=default', $before_rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertSame( '16; source=default', $before_rows['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] );

		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 32 );
		self::assertSame( '32; source=code; locked', $facts->core_configuration()['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] );

		self::assert_staged_boolean_preference_constants( true, 'Enabled; source=code; locked', false, 'Disabled; source=code; locked', true );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_catalogue_joins_version_precedence_and_disabled_email_enabled_advisories_constants(): void {
		self::assert_staged_boolean_preference_constants( false, 'Disabled; source=code; locked', true, 'Enabled; source=code; locked', true );

		self::assertFalse( defined( 'WP_PLUGIN_DIR' ) );
		require_once __DIR__ . '/SupportReportWordPressFunctions.php';
		require_once __DIR__ . '/ExtensionDeclarationFunctions.php';
		require_once __DIR__ . '/InactivePluginFunction.php';
		require_once __DIR__ . '/OfficialBitbucketProviderFixture.php';
		require_once __DIR__ . '/CustomBitbucketProviderFixture.php';

		$root = sys_get_temp_dir() . '/booster-components-' . bin2hex( random_bytes( 8 ) );
		self::write_fixture_file( $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php', '<?php throw new Exception("must not execute");' );
		define( 'WP_PLUGIN_DIR', $root );

		try {
			$addons = self::addon_registry( self::addon_tab( 'ran-booster-bitbucket', 'bitbucket', 'Bitbucket' ) );
			foreach ( array( false, true ) as $active ) {
				$GLOBALS['ran_booster_test_plugin_active'] = $active;
				$custom                                    = new ProviderRegistry( array( new \RAN\Booster\Bitbucket\CustomBitbucketProvider() ) );
				$rows                                      = ( new InstallationFacts( $custom, add_ons: $addons ) )->components();
				self::assertCount( 3, $rows );
				self::assertSame( 'Custom provider', $rows[0]['Name'] );
				self::assertStringContainsString( 'CredentialValidator', $rows[0]['Capabilities'] );
				self::assertArrayNotHasKey( 'Installed', $rows[0] );
				self::assertSame( 'bitbucket', $rows[1]['Tab'] );
				self::assertSame( 'Admitted', $rows[1]['Admission'] );
				self::assertArrayNotHasKey( 'Installed', $rows[1] );
				self::assertSame( 'Bitbucket Cloud', $rows[2]['Name'] );
				self::assertSame( $active ? 'Yes' : 'No', $rows[2]['Active'] );
				self::assertSame( '1.0.0-beta.41', $rows[2]['Version'] );
				self::assertArrayNotHasKey( 'Admission', $rows[2] );
				self::assertNotContains( 'WP Pusher Migrator', array_column( $rows, 'Name' ) );
			}

			$official = new ProviderRegistry( array( new \RAN\Booster\Bitbucket\BitbucketProvider() ) );
			$rows     = ( new InstallationFacts( $official, add_ons: $addons ) )->components();
			self::assertCount( 1, $rows );
			self::assertSame( 'bb', $rows[0]['Provider'] );
			self::assertSame( 'Yes', $rows[0]['Active'] );
			self::assertSame( 'ran-booster-bitbucket', $rows[0]['Add-on'] );

			$GLOBALS['ran_booster_test_plugin_active'] = false;
			$rows                                      = ( new InstallationFacts( new ProviderRegistry() ) )->components();
			self::assertCount( 1, $rows );
			self::assertSame( 'No', $rows[0]['Active'] );

			// Version precedence: valid plugin header -> declared ExtensionMetadata -> Unknown.
			$GLOBALS['ran_booster_test_plugin_active'] = true;
			$declared_addon                            = self::addon_registry(
				self::addon_tab( 'ran-booster-bitbucket', 'bitbucket', 'Bitbucket', new ExtensionMetadata( version: 'dev-main' ) )
			);
			foreach (
				array(
					array( '1.4.2', $declared_addon, '1.4.2' ),
					array( '1.4.2-preview.1', $declared_addon, '1.4.2-preview.1' ),
					array( '', $declared_addon, 'dev-main' ),
					array( '', $addons, 'Unknown' ),
				) as list( $header_version, $addon_set, $expected_version )
			) {
				$GLOBALS['ran_booster_support_version'] = $header_version;
				$facts                                  = new InstallationFacts( $official, add_ons: $addon_set );
				$rows                                   = $facts->components();
				self::assertCount( 1, $rows );
				self::assertSame( $expected_version, $rows[0]['Version'] );
				if ( '1.4.2-preview.1' === $header_version ) {
					$report = json_decode( ( new SupportReport( $facts ) )->generate( array() )['text'], true );
					self::assertIsArray( $report );
					self::assertSame( 'Bitbucket Cloud', $report['sections']['installation']['data']['components'][0]['name'] ?? null );
					self::assertSame( 'Unknown', $report['sections']['installation']['data']['components'][0]['version'] ?? null );
				}
			}

			// Malformed plugin-header version fallback never escapes core() observation.
			$GLOBALS['ran_booster_support_version'] = '1.0.0+private-version-canary';
			self::assertSame( 'Unknown', ( new InstallationFacts( new ProviderRegistry() ) )->core()['installed_version'] );
		} finally {
			self::remove_tree( $root );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_environment_file_mod_policies_and_invalid_string_preference_constants(): void {
		self::assert_staged_boolean_preference_constants( 'yes', 'Invalid; effective default Enabled', 'yes', 'Invalid; effective default Disabled', true );

		self::assertFalse( defined( 'WP_PLUGIN_DIR' ) || defined( 'WPMU_PLUGIN_DIR' ) || defined( 'DISALLOW_FILE_MODS' ) );
		// Stub-loading phase runs dead last after clean-slate configuration assertions.
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/SupportReportWordPressFunctions.php';

		$root        = sys_get_temp_dir() . '/booster-file-mod-env-' . bin2hex( random_bytes( 8 ) );
		$plugin_dir  = $root . '/private-host-path/plugins';
		$mu_dir      = $root . '/private-host-path/mu-plugins';
		$plugin_file = $plugin_dir . '/acme-private-client/acme-private-client.php';
		$canary_file = $plugin_dir . '/ghp_secret_canary_plugin/lock.php';
		$mu_file     = $mu_dir . '/managed-host-lock.php';
		$callback    = "<?php\nreturn static fn (): bool => false;\n";
		self::write_fixture_file( $plugin_file, $callback );
		self::write_fixture_file( $canary_file, $callback );
		self::write_fixture_file( $mu_file, $callback );

		try {
			define( 'WP_PLUGIN_DIR', $plugin_dir );
			define( 'WPMU_PLUGIN_DIR', $mu_dir );
			$plugin_closure                                   = require $plugin_file;
			$canary_closure                                   = require $canary_file;
			$mu_closure                                       = require $mu_file;
			$GLOBALS['ran_booster_diagnostic_policy_allowed'] = false;

			self::set_file_mod_filter_callbacks( array( $plugin_closure ) );

			$facts = new InstallationFacts( new ProviderRegistry() );
			$rows  = $facts->environment();

			// Installation -> Environment and SupportReport JSON must emit only the closed value and never leak plugin slugs.
			self::assertSame( 'Default', $rows['DISALLOW_FILE_MODS'] );
			self::assertSame( 'Disabled (file_mod_allowed filter)', $rows['File modifications'] );

			$report_json = ( new SupportReport( $facts ) )->generate( array() )['text'];
			self::assertStringContainsString( '"file_modifications": "Disabled (file_mod_allowed filter)"', $report_json );
			foreach ( array( 'acme-private-client', 'private-host-path' ) as $leaked_fragment ) {
				self::assertStringNotContainsString( $leaked_fragment, implode( ' ', $rows ) );
				self::assertStringNotContainsString( $leaked_fragment, $report_json );
			}

			// Privileged on-screen helper attributes basename-only plugin/mu-plugin sources, refuses mixed-callback blame, and rejects token-shaped slugs.
			self::assertSame( array( 'filter', array( array( 'plugin', 'acme-private-client' ) ) ), InstallationFacts::file_mod_restriction_cause() );
			$attribution_cases = array(
				array( array( 'strlen', $plugin_closure ), array() ),
				array( array( $mu_closure, $plugin_closure ), array( array( 'mu_plugin', 'managed-host-lock.php' ), array( 'plugin', 'acme-private-client' ) ) ),
				array( array( $canary_closure ), array() ),
			);
			foreach ( $attribution_cases as list( $callbacks, $expected_sources ) ) {
				self::set_file_mod_filter_callbacks( $callbacks );
				self::assertSame( array( 'filter', $expected_sources ), InstallationFacts::file_mod_restriction_cause() );
			}

			// DISALLOW_FILE_MODS still blocks even when a filter allows file modifications.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress policy constant.
			define( 'DISALLOW_FILE_MODS', true );
			$GLOBALS['ran_booster_diagnostic_policy_allowed'] = true;
			$constant_rows                                    = ( new InstallationFacts( new ProviderRegistry() ) )->environment();
			self::assertSame( 'Enabled', $constant_rows['DISALLOW_FILE_MODS'] );
			self::assertSame( 'Disabled (DISALLOW_FILE_MODS)', $constant_rows['File modifications'] );
			self::assertSame( array( 'constant', array() ), InstallationFacts::file_mod_restriction_cause() );
		} finally {
			self::remove_tree( $root );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_configuration_redaction_api_markers_and_invalid_integer_preference_constants(): void {
		require_once __DIR__ . '/SupportReportWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type'] = 'production';

		$gh_canary = 'ghp_SecretTokenCanaryValue1234567890';
		$bb_canary = 'ATBB_StructuredSecretCanary987654321';
		define( 'RAN_BOOSTER_GH_TOKEN', $gh_canary );
		define(
			'RAN_BOOSTER_BB_TOKEN',
			array(
				'workspace' => 'private-workspace-canary',
				'email'     => 'secret-email-canary@example.test',
				'token'     => $bb_canary,
			)
		);
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/path-canary' );
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 1 );
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 65 );
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', ProviderRegistry::API_VERSION );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', AdminAddOnRegistry::API_VERSION );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', AdminInteractionFacade::API_VERSION );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION + 1 );

		// Without registered providers, no hardcoded GitHub constant row is emitted and API markers are validated.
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

		// Registered providers' declared credential constants report boolean presence only; malformed names are rejected.
		$forbidden_policy_calls = 0;
		$registry               = new ProviderRegistry(
			array(
				self::provider_with_constants( 'gh', 'GitHub', array( 'RAN_BOOSTER_GH_TOKEN', 'DB_PASSWORD', 'invalid name' ), $forbidden_policy_calls ),
				self::provider_with_constants( 'bb', 'Bitbucket', array( 'RAN_BOOSTER_BB_TOKEN' ), $forbidden_policy_calls ),
				self::provider_with_constants( 'gl', 'GitLab', array( 'RAN_BOOSTER_GL_TOKEN' ), $forbidden_policy_calls ),
			)
		);
		$facts                  = new InstallationFacts( $registry );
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
		$combined    = implode( ' ', $rows ) . ' ' . $report_text;
		foreach ( array( 'canary', 'ghp_', 'ATBB_', $gh_canary, $bb_canary, 'private-workspace-canary', 'secret-email-canary' ) as $secret_fragment ) {
			self::assertStringNotContainsString( $secret_fragment, $combined );
		}

		self::assert_staged_boolean_preference_constants( 0, 'Invalid; effective default Enabled', 1, 'Invalid; effective default Disabled', false );
	}

	public function test_environment_uses_selected_technical_fields_and_strips_identity(): void {
		$wpdb = new class() {
			public function db_version(): string {
				return '8.4.6';
			}
		};
		$rows = self::observe_environment( '7.0.1', 'nginx/1.28.0 private-host-canary.test (private account)', $wpdb );
		self::assertSame( '7.0.1', $rows['WordPress'] );
		self::assertSame( '8.4.6', $rows['Database'] );
		self::assertSame( 'nginx/1.28.0', $rows['Web server'] );
		self::assertSame( PHP_SAPI, $rows['PHP SAPI'] );
		self::assertStringNotContainsString( 'private', implode( ' ', $rows ) );
		foreach ( array( 'zip', 'sodium', 'curl', 'json', 'openssl', 'mbstring' ) as $extension ) {
			self::assertContains( $rows[ 'PHP extension ' . $extension ], array( 'Present', 'Absent' ) );
		}
	}

	public function test_unknown_environment_and_malformed_versions_do_not_escape_the_boundary(): void {
		$rows = self::observe_environment( "7.0.1\nprivate-version-canary", "private-host-canary\xff", new \stdClass() );
		self::assertSame( 'Unknown', $rows['WordPress'] );
		self::assertSame( 'Unknown', $rows['Database'] );
		self::assertSame( 'Unknown', $rows['Web server'] );
		foreach ( array( 'V1.2.3', 'vv1.2.3', 'v', 'v-beta', '1.2.3+private-customer', '1.2.3-private-client', "1.2.3\0", "1.2.3\xff", str_repeat( '1', 81 ), array(), null ) as $unshareable ) {
			self::assertSame( 'Unknown', InstallationFacts::version( $unshareable ) );
		}
		foreach ( array( '1.2.3', '1.0.0-beta.41', '8.5.0', '1.0.0-rc.2', 'v1.0.0-beta.21' ) as $version ) {
			self::assertSame( $version, InstallationFacts::version( $version ) );
		}
	}

	public function test_components_reuse_registered_local_metadata_and_bound_admitted_rows(): void {
		$providers = array();
		for ( $index = 0; $index < 40; ++$index ) {
			$providers[] = new SupportReportProvider( 'provider' . $index, 'Component ' . $index );
		}
		$registry = new ProviderRegistry( $providers );
		foreach ( $providers as $provider ) {
			$provider->registered = true;
		}
		$facts      = new InstallationFacts( $registry, installed_version: '1.0.0+private-version-canary' );
		$components = $facts->components();
		self::assertCount( 32, $components );
		self::assertTrue( $facts->components_truncated() );
		self::assertSame( 'Component 0', $components[0]['Name'] );
		self::assertSame( 'provider31', $components[31]['Provider'] );
		self::assertSame( 'Available locally; remote access not checked', $components[0]['Availability'] );
		self::assertSame( $facts->implementation( 'provider0' ), $components[0]['Implementation'] );
		self::assertSame( 'Unknown', $facts->core()['installed_version'] );
	}

	public function test_the_github_row_names_its_supplier_and_stays_listed_while_a_claim_keeps_it_unregistered(): void {
		$row                 = static function ( ?string $supplier, bool $registered ): ?array {
			$providers = $registered
				? array( new SupportReportProvider( 'gh', 'GitHub' ), new SupportReportProvider( 'bb', 'Bitbucket' ) )
				: array( new SupportReportProvider( 'bb', 'Bitbucket' ) );
			$registry  = new ProviderRegistry( $providers );
			if ( null !== $supplier ) {
				GitHubSupplierState::apply( $registry, $supplier, array( 'alpha' ) );
			}
			foreach ( $providers as $provider ) {
				$provider->registered = true;
			}
			$rows = array_column( ( new InstallationFacts( $registry ) )->components(), null, 'Provider' );
			return $rows['gh'] ?? null;
		};
		$unregistered_github = array(
			'Name'         => 'GitHub',
			'Provider'     => 'gh',
			'Admission'    => 'Not admitted',
			'Selection'    => 'Not applicable',
			'Availability' => 'Unavailable',
		);

		$bundled = $row( ProviderRegistry::GITHUB_BUNDLED, true );
		self::assertSame( 'Included with Booster', $bundled['Supplier'] ?? null );
		self::assertSame( 'Admitted', $bundled['Admission'] ?? null );
		self::assertSame( 'Add-on', $row( 'alpha', true )['Supplier'] ?? null );
		self::assertSame(
			array_replace( $unregistered_github, array( 'Supplier' => 'Add-on failed to load' ) ),
			$row( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, false )
		);
		self::assertSame( 'More than one add-on', $row( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, false )['Supplier'] ?? null );
		// A registry that does not own GitHub adds no supplier.
		self::assertArrayNotHasKey( 'Supplier', (array) $row( null, true ) );
		self::assertNull( $row( null, false ) );
		// A bundled module that failed to build keeps the row, with its own fixed label.
		$bundled_failed = new ProviderRegistry( array( new SupportReportProvider( 'bb', 'Bitbucket' ) ) );
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $bundled_failed, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $bundled_failed, true );
		self::assertSame(
			array_replace( $unregistered_github, array( 'Supplier' => 'Included module failed to load' ) ),
			array_column( ( new InstallationFacts( $bundled_failed ) )->components(), null, 'Provider' )['gh'] ?? null
		);
	}

	public function test_future_provider_capabilities_are_observed_without_callbacks(): void {
		$provider = new class() implements RepositoryProvider, CredentialValidator {
			use SuppliesProviderManualCapabilities;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gl' ), 'GitLab', 'https://gitlab.example/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return ( new SupportReportProvider() )->get_provider_diagnostics();
			}

			public function validate_credential( string $credential_id ): CredentialValidationResult {
				throw new \RuntimeException( 'Credential validation must not run: ' . $credential_id );
			}
		};
		$rows     = ( new InstallationFacts( new ProviderRegistry( array( $provider ) ) ) )->components();
		self::assertSame( 'GitLab', $rows[0]['Name'] );
		self::assertStringContainsString( 'CredentialValidator', $rows[0]['Capabilities'] );
	}

	public function test_registered_addons_share_provider_bound_without_running_renderers(): void {
		$tabs = array();
		for ( $index = 0; $index < 35; ++$index ) {
			$tabs[] = self::addon_tab( 'addon' . $index, 'addon' . $index, 'Private Addon ' . $index );
		}
		$facts      = new InstallationFacts( new ProviderRegistry(), add_ons: self::addon_registry( ...$tabs ) );
		$components = $facts->components();
		self::assertCount( 32, $components );
		self::assertTrue( $facts->components_truncated() );
		self::assertSame( 'Private Addon 31', $components[31]['Name'] );
		self::assertSame( 'Unknown', $components[0]['Version'] );
		self::assertSame( 'Admitted', $components[0]['Admission'] );
		self::assertFalse( ( new InstallationFacts( new ProviderRegistry(), add_ons: new AdminAddOnRegistry() ) )->components_truncated() );
	}

	public function test_components_resolve_declared_extension_metadata_versions_without_narrowing_composer_versions(): void {
		$registry = new ProviderRegistry(
			array(
				self::provider_with_extension( 'gh', 'GitHub', new ExtensionMetadata( version: 'v1.0.0-beta.34' ) ),
				self::provider_with_extension( 'gl', 'GitLab', new ExtensionMetadata( version: 'dev-main' ) ),
				self::provider_with_extension( 'gt', 'Gitea', new ExtensionMetadata( version: '1.2.3+build.42' ) ),
				self::provider_with_extension( 'cb', 'Codeberg', new ExtensionMetadata() ),
				self::provider_with_extension( 'sf', 'SourceForge', null ),
			)
		);
		GitHubSupplierState::apply( $registry, ProviderRegistry::GITHUB_BUNDLED );

		$addons = self::addon_registry(
			self::addon_tab( 'ran-addon-declared', 'declared', 'Declared Add-on', new ExtensionMetadata( version: 'dev-feature_1' ) ),
			self::addon_tab( 'ran-addon-empty', 'empty', 'Versionless Add-on', new ExtensionMetadata() )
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
		self::assertSame( $expected_email, $email_only['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertSame( 'Enabled; source=default', $email_only['RAN_BOOSTER_ADVISORIES'] );

		define( 'RAN_BOOSTER_ADVISORIES', $advisories_value );
		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertSame( $expected_email, $rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertSame( $expected_advisories, $rows['RAN_BOOSTER_ADVISORIES'] );

		if ( $with_saved_options ) {
			$GLOBALS['ran_booster_general_preference_raw'] = 'not-an-array';
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			$malformed_rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
			self::assertSame( $expected_email, $malformed_rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
			self::assertSame( $expected_advisories, $malformed_rows['RAN_BOOSTER_ADVISORIES'] );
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
		foreach ( $expected as $key => $expected_value ) {
			self::assertSame( $expected_value, $rows[ $key ] ?? null, $key );
		}
	}

	/** @param list<string> $constant_names */
	private static function provider_with_constants( string $code, string $label, array $constant_names, int &$forbidden_calls ): RepositoryProvider {
		return new class( $code, $label, $constant_names, $forbidden_calls ) implements RepositoryProvider, ProviderCredentialPolicySupplier, ProviderCredentialPolicy {
			use SuppliesProviderManualCapabilities;

			/** @param list<string> $constant_names */
			public function __construct( private readonly string $code, private readonly string $label, private readonly array $constant_names, private int &$forbidden_calls ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), $this->label, 'https://' . $this->code . '.example/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return ( new SupportReportProvider() )->get_provider_diagnostics();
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

	private static function provider_with_extension( string $code, string $label, ?ExtensionMetadata $extension ): RepositoryProvider {
		return new class( $code, $label, $extension ) implements RepositoryProvider {
			use SuppliesProviderManualCapabilities;

			public function __construct( private readonly string $code, private readonly string $label, private readonly ?ExtensionMetadata $extension ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), $this->label, 'https://example.test/', 'Owner', null, 1, $this->extension );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return ( new SupportReportProvider() )->get_provider_diagnostics();
			}
		};
	}

	private static function addon_registry( AdminAddOnTab ...$tabs ): AdminAddOnRegistry {
		$addons = new AdminAddOnRegistry();
		foreach ( $tabs as $tab ) {
			$addons->register( $tab );
		}
		return $addons;
	}

	private static function addon_tab( string $slug, string $key, string $label, ?ExtensionMetadata $extension = null ): AdminAddOnTab {
		return new AdminAddOnTab(
			$slug,
			$key,
			$label,
			static function (): never {
				throw new \RuntimeException( 'A passive observation may not render add-ons.' );
			},
			extension: $extension
		);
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

	private static function write_fixture_file( string $path, string $contents ): void {
		$directory = dirname( $path );
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary fixture without WordPress filesystem services.
			self::assertTrue( mkdir( $directory, 0700, true ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated temporary fixture file.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private static function remove_tree( string $root ): void {
		if ( ! is_dir( $root ) || is_link( $root ) ) {
			return;
		}
		$directories = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			if ( ! $entry instanceof \SplFileInfo ) {
				continue;
			}
			if ( $entry->isDir() && ! $entry->isLink() ) {
				$directories[] = $entry->getPathname();
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated temporary fixture file.
				self::assertTrue( unlink( $entry->getPathname() ) );
			}
		}
		$directories[] = $root;
		foreach ( $directories as $directory ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated temporary fixture directory.
			self::assertTrue( rmdir( $directory ) );
		}
	}
}
