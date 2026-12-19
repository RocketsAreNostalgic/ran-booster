<?php
/**
 * Unit tests for InstallationFacts environment, configuration, and component observations.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Extension\ExtensionMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;

require_once __DIR__ . '/SupportReportWordPressFunctions.php';
require_once __DIR__ . '/SupportReportProvider.php';

final class InstallationFactsTest extends TestCase {
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_core_configuration_withholds_sensitive_values_and_marks_invalid_archive_admission(): void {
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
		require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type'] = 'production';

		// Without registered providers, no hardcoded GitHub constant row is emitted.
		$empty_rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertArrayNotHasKey( 'RAN_BOOSTER_GITHUB_TOKEN', $empty_rows );
		self::assertArrayNotHasKey( 'RAN_BOOSTER_GH_TOKEN', $empty_rows );
		self::assertSame( 'Configured; value withheld', $empty_rows['RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'] );

		// Registered providers' declared credential constants report boolean presence only; malformed names are rejected.
		$registry = new ProviderRegistry(
			array(
				self::provider_with_constants( 'gh', 'GitHub', array( 'RAN_BOOSTER_GH_TOKEN', 'DB_PASSWORD', 'invalid name' ) ),
				self::provider_with_constants( 'bb', 'Bitbucket', array( 'RAN_BOOSTER_BB_TOKEN' ) ),
				self::provider_with_constants( 'gl', 'GitLab', array( 'RAN_BOOSTER_GL_TOKEN' ) ),
			)
		);
		$facts    = new InstallationFacts( $registry );
		$rows     = $facts->core_configuration();
		self::assertSame( 'Enabled; source=code; locked', $rows['RAN_BOOSTER_ALLOW_BRANCH_SOURCES'] );
		self::assertSame( 'Enabled; source=default', $rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
		self::assertSame( 'Enabled; source=default', $rows['RAN_BOOSTER_ADVISORIES'] );
		self::assertArrayNotHasKey( 'RAN_BOOSTER_ALLOW_PRERELEASE_SOURCES', $rows );
		self::assertArrayNotHasKey( 'RAN_BOOSTER_ALLOW_DOWNGRADES', $rows );
		self::assertArrayNotHasKey( 'RAN_BOOSTER_GITHUB_TOKEN', $rows );
		self::assertArrayNotHasKey( 'DB_PASSWORD', $rows );
		self::assertArrayNotHasKey( 'invalid name', $rows );
		self::assertSame( 'Configured; value withheld', $rows['RAN_BOOSTER_GH_TOKEN'] );
		self::assertSame( 'Configured; value withheld', $rows['RAN_BOOSTER_BB_TOKEN'] );
		self::assertSame( 'Undefined', $rows['RAN_BOOSTER_GL_TOKEN'] );
		self::assertSame( 'Configured; value withheld', $rows['RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'] );
		self::assertSame( 'Invalid code value; archive admission refused', $rows['RAN_BOOSTER_MAX_DOWNLOAD_BYTES'] );
		self::assertSame( 'Invalid; effective default 16', $rows['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] );

		$report_text = ( new SupportReport( $facts ) )->generate( array( 'state' => 'configured' ) )['text'];
		$combined    = implode( ' ', $rows ) . ' ' . $report_text;
		foreach ( array( 'canary', 'ghp_', 'ATBB_', $gh_canary, $bb_canary, 'private-workspace-canary', 'secret-email-canary' ) as $secret_fragment ) {
			self::assertStringNotContainsString( $secret_fragment, $combined );
		}
	}

	/** @param list<string> $constant_names */
	private static function provider_with_constants( string $code, string $label, array $constant_names ): RepositoryProvider {
		return new class( $code, $label, $constant_names ) implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderManualCapabilities;

			/** @param list<string> $constant_names */
			public function __construct(
				private readonly string $code,
				private readonly string $label,
				private readonly array $constant_names
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), $this->label, 'https://' . $this->code . '.example/', 'Owner' );
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return new class() implements ProviderDiagnostics {
					public function diagnose( ProviderDiagnosticRequest $request ): array {
						unset( $request );
						return array();
					}
				};
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				$code           = $this->code;
				$constant_names = $this->constant_names;
				return new class( $code, $constant_names ) implements ProviderCredentialPolicy {
					/** @param list<string> $constant_names */
					public function __construct(
						private readonly string $code,
						private readonly array $constant_names
					) {
					}

					public function get_provider(): ProviderCode {
						return ProviderCode::parse( $this->code );
					}

					public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
						return array(
							'label'         => is_string( $metadata['label'] ?? null ) ? $metadata['label'] : 'Token',
							'kind'          => is_string( $metadata['kind'] ?? null ) ? $metadata['kind'] : 'token',
							'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
							'secret'        => is_string( $secret ) ? $secret : '',
						);
					}

					public function get_constant_names(): array {
						return $this->constant_names;
					}

					public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
						unset( $constants );
						return null;
					}

					public function validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
						unset( $metadata, $secret );
					}
				};
			}
		};
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_core_configuration_reports_the_active_signing_secret_limit(): void {
		require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$facts                                        = new InstallationFacts( new ProviderRegistry() );
		self::assertSame( '16; source=default', $facts->core_configuration()['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] );
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 32 );
		self::assertSame( '32; source=code; locked', $facts->core_configuration()['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] );
	}

	/** @return array<string,array{mixed,string}> */
	public static function deployment_failure_email_constant_states(): array {
		return array(
			'enabled constant'  => array( true, 'Enabled; source=code; locked' ),
			'disabled constant' => array( false, 'Disabled; source=code; locked' ),
			'invalid string'    => array( 'yes', 'Invalid; effective default Enabled' ),
			'invalid integer'   => array( 0, 'Invalid; effective default Enabled' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'deployment_failure_email_constant_states' )]
	public function test_core_configuration_reports_deployment_failure_emails_constant( mixed $constant_value, string $expected ): void {
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertSame( $expected, $rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
	}

	/** @return array<string,array{mixed,string}> */
	public static function advisories_constant_states(): array {
		return array(
			'enabled constant'  => array( true, 'Enabled; source=code; locked' ),
			'disabled constant' => array( false, 'Disabled; source=code; locked' ),
			'invalid string'    => array( 'yes', 'Invalid; effective default Disabled' ),
			'invalid integer'   => array( 1, 'Invalid; effective default Disabled' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'advisories_constant_states' )]
	public function test_core_configuration_reports_advisories_constant( mixed $constant_value, string $expected ): void {
		define( 'RAN_BOOSTER_ADVISORIES', $constant_value );
		require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertSame( $expected, $rows['RAN_BOOSTER_ADVISORIES'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_core_configuration_reports_saved_advisories_preference(): void {
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = array( 'security_advisories' => false );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );

		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertSame( 'Disabled; source=saved', $rows['RAN_BOOSTER_ADVISORIES'] );
	}

	/** @return array<string,array{mixed,string}> */
	public static function malformed_saved_option_constant_states(): array {
		return array(
			'valid false constant' => array( false, 'Disabled; source=code; locked' ),
			'invalid string'       => array( 'yes', 'Invalid; effective default Enabled' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'malformed_saved_option_constant_states' )]
	public function test_core_configuration_preserves_code_constant_when_saved_option_is_malformed( mixed $constant_value, string $expected ): void {
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = 'not-an-array';
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );

		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();
		self::assertSame( $expected, $rows['RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS'] );
	}

	public function test_environment_uses_selected_technical_fields_and_strips_identity(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Selected runtime version fixture for the environment boundary.
		$GLOBALS['wp_version']      = '7.0.1';
		$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.28.0 private-host-canary.test (private account)';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Runtime-fact boundary fixture, never an actual WordPress connection.
		$GLOBALS['wpdb'] = new class() {
			public function db_version(): string {
				return '8.4.6';
			}
		};
		$rows            = ( new InstallationFacts( new ProviderRegistry() ) )->environment();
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
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Malformed runtime version fixture for the environment boundary.
		$GLOBALS['wp_version']      = "7.0.1\nprivate-version-canary";
		$_SERVER['SERVER_SOFTWARE'] = "private-host-canary\xff";
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Runtime-fact boundary fixture, never an actual WordPress connection.
		$GLOBALS['wpdb'] = new \stdClass();
		$rows            = ( new InstallationFacts( new ProviderRegistry() ) )->environment();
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
		$facts      = new InstallationFacts( $registry );
		$components = $facts->components();
		self::assertCount( 32, $components );
		self::assertTrue( $facts->components_truncated() );
		self::assertSame( 'Component 0', $components[0]['Name'] );
		self::assertSame( 'provider31', $components[31]['Provider'] );
		self::assertSame( 'Available locally; remote access not checked', $components[0]['Availability'] );
		self::assertSame( $facts->implementation( 'provider0' ), $components[0]['Implementation'] );
		$GLOBALS['ran_booster_support_version'] = '1.0.0+private-version-canary';
		self::assertSame( 'Unknown', $facts->core()['installed_version'] );
		$GLOBALS['ran_booster_support_version'] = '1.0.0-beta.41';
	}

	public function test_the_github_row_names_its_supplier_and_stays_listed_while_a_claim_keeps_it_unregistered(): void {
		$row     = static function ( ?string $supplier, bool $registered ): ?array {
			$providers = $registered ? array( new SupportReportProvider( 'gh', 'GitHub' ), new SupportReportProvider( 'bb', 'Bitbucket' ) ) : array( new SupportReportProvider( 'bb', 'Bitbucket' ) );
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
		$bundled = $row( ProviderRegistry::GITHUB_BUNDLED, true );
		self::assertSame( 'Included with Booster', $bundled['Supplier'] ?? null );
		self::assertSame( 'Admitted', $bundled['Admission'] ?? null );
		self::assertSame( 'Add-on', $row( 'alpha', true )['Supplier'] ?? null );
		self::assertSame(
			array(
				'Name'         => 'GitHub',
				'Provider'     => 'gh',
				'Admission'    => 'Not admitted',
				'Selection'    => 'Not applicable',
				'Availability' => 'Unavailable',
				'Supplier'     => 'Add-on failed to load',
			),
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
			array(
				'Name'         => 'GitHub',
				'Provider'     => 'gh',
				'Admission'    => 'Not admitted',
				'Selection'    => 'Not applicable',
				'Availability' => 'Unavailable',
				'Supplier'     => 'Included module failed to load',
			),
			array_column( ( new InstallationFacts( $bundled_failed ) )->components(), null, 'Provider' )['gh'] ?? null
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_catalogue_joins_only_active_official_provider_without_executing_package(): void {
		require_once __DIR__ . '/ExtensionDeclarationFunctions.php';
		require_once __DIR__ . '/InactivePluginFunction.php';
		require_once __DIR__ . '/OfficialBitbucketProviderFixture.php';
		require_once __DIR__ . '/CustomBitbucketProviderFixture.php';
		$root = sys_get_temp_dir() . '/booster-components-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary fixture, without WordPress filesystem services.
		mkdir( $root . '/ran-booster-bitbucket', 0777, true );
		$file = $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated inert plugin fixture.
		file_put_contents( $file, '<?php throw new Exception("must not execute");' );
		define( 'WP_PLUGIN_DIR', $root );
		try {
			$addons = new AdminAddOnRegistry();
			$addons->register(
				new AdminAddOnTab(
					'ran-booster-bitbucket',
					'bitbucket',
					'Bitbucket',
					static function (): never {
						throw new \RuntimeException( 'must not render' );
					}
				)
			);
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
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the isolated fixture.
			unlink( $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated fixture directory.
			rmdir( dirname( $file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated fixture root.
			rmdir( $root );
		}
	}

	public function test_future_provider_capabilities_are_observed_without_callbacks(): void {
		$provider = new class() implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\CredentialValidator {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderManualCapabilities;

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata( \RAN\RepositoryProvider\ProviderCode::parse( 'gl' ), 'GitLab', 'https://gitlab.example/', 'Owner' );
			}
			public function get_provider_diagnostics(): \RAN\RepositoryProvider\ProviderDiagnostics {
				return new class() implements \RAN\RepositoryProvider\ProviderDiagnostics {
					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fail if passive observation runs diagnostics.
					public function diagnose( \RAN\RepositoryProvider\ProviderDiagnosticRequest $request ): array {
						throw new \RuntimeException( 'Diagnostics must not run.' );
					}
				};
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fail if passive observation validates credentials.
			public function validate_credential( string $credential_id ): \RAN\RepositoryProvider\CredentialValidationResult {
				throw new \RuntimeException( 'Credential validation must not run.' );
			}
		};
		$rows     = ( new InstallationFacts( new ProviderRegistry( array( $provider ) ) ) )->components();
		self::assertSame( 'GitLab', $rows[0]['Name'] );
		self::assertStringContainsString( 'CredentialValidator', $rows[0]['Capabilities'] );
	}

	public function test_registered_addons_share_provider_bound_without_running_renderers(): void {
		$addons = new AdminAddOnRegistry();
		for ( $index = 0; $index < 35; ++$index ) {
			$addons->register(
				new AdminAddOnTab(
					'addon' . $index,
					'addon' . $index,
					'Private Addon ' . $index,
					static function (): never {
						throw new \RuntimeException( 'A passive observation may not render add-ons.' );
					}
				)
			);
		}
		$facts      = new InstallationFacts( new ProviderRegistry(), add_ons: $addons );
		$components = $facts->components();
		self::assertCount( 32, $components );
		self::assertTrue( $facts->components_truncated() );
		self::assertSame( 'Private Addon 31', $components[31]['Name'] );
		self::assertSame( 'Unknown', $components[0]['Version'] );
		self::assertSame( 'Admitted', $components[0]['Admission'] );
		self::assertFalse( ( new InstallationFacts( new ProviderRegistry(), add_ons: new AdminAddOnRegistry() ) )->components_truncated() );
	}

	public function test_components_resolve_declared_extension_metadata_versions_without_narrowing_composer_versions(): void {
		$bundled_github = $this->provider_with_extension( 'gh', 'GitHub', new ExtensionMetadata( version: 'v1.0.0-beta.34' ) );
		$composer_dev   = $this->provider_with_extension( 'gl', 'GitLab', new ExtensionMetadata( version: 'dev-main' ) );
		$build_meta     = $this->provider_with_extension( 'gt', 'Gitea', new ExtensionMetadata( version: '1.2.3+build.42' ) );
		$versionless    = $this->provider_with_extension( 'cb', 'Codeberg', new ExtensionMetadata() );
		$legacy         = $this->provider_with_extension( 'sf', 'SourceForge', null );

		$registry = new ProviderRegistry( array( $bundled_github, $composer_dev, $build_meta, $versionless, $legacy ) );
		GitHubSupplierState::apply( $registry, ProviderRegistry::GITHUB_BUNDLED );

		$addons = new AdminAddOnRegistry();
		$addons->register(
			new AdminAddOnTab(
				'ran-addon-declared',
				'declared',
				'Declared Add-on',
				static function (): void {},
				extension: new ExtensionMetadata( version: 'dev-feature_1' )
			)
		);
		$addons->register(
			new AdminAddOnTab(
				'ran-addon-empty',
				'empty',
				'Versionless Add-on',
				static function (): void {},
				extension: new ExtensionMetadata()
			)
		);

		$rows = ( new InstallationFacts( $registry, add_ons: $addons ) )->components();

		$by_name = array_column( $rows, null, 'Name' );
		self::assertSame( 'v1.0.0-beta.34', $by_name['GitHub']['Version'] ?? null );
		self::assertSame( 'Included with Booster', $by_name['GitHub']['Supplier'] ?? null );
		self::assertSame( 'dev-main', $by_name['GitLab']['Version'] ?? null );
		self::assertSame( '1.2.3+build.42', $by_name['Gitea']['Version'] ?? null );
		self::assertSame( 'Unknown', $by_name['Codeberg']['Version'] ?? null );
		self::assertSame( 'Unknown', $by_name['SourceForge']['Version'] ?? null );
		self::assertSame( 'dev-feature_1', $by_name['Declared Add-on']['Version'] ?? null );
		self::assertSame( 'Unknown', $by_name['Versionless Add-on']['Version'] ?? null );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_components_precedence_prefers_valid_plugin_header_then_extension_metadata_then_unknown(): void {
		require_once __DIR__ . '/ExtensionDeclarationFunctions.php';
		require_once __DIR__ . '/InactivePluginFunction.php';
		require_once __DIR__ . '/OfficialBitbucketProviderFixture.php';
		$root = sys_get_temp_dir() . '/booster-version-precedence-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary fixture without WordPress filesystem services.
		mkdir( $root . '/ran-booster-bitbucket', 0777, true );
		$file = $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Inert plugin file for version precedence verification.
		file_put_contents( $file, '<?php // inert' );
		define( 'WP_PLUGIN_DIR', $root );

		try {
			$GLOBALS['ran_booster_test_plugin_active'] = true;

			$declared_addon = new AdminAddOnRegistry();
			$declared_addon->register(
				new AdminAddOnTab(
					'ran-booster-bitbucket',
					'bitbucket',
					'Bitbucket',
					static function (): void {},
					extension: new ExtensionMetadata( version: 'dev-main' )
				)
			);

			// 1. Valid catalogued WordPress plugin header wins over declared ExtensionMetadata::$version.
			$GLOBALS['ran_booster_support_version'] = '1.4.2';
			$official                               = new ProviderRegistry( array( new \RAN\Booster\Bitbucket\BitbucketProvider() ) );
			$rows                                   = ( new InstallationFacts( $official, add_ons: $declared_addon ) )->components();
			self::assertCount( 1, $rows );
			self::assertSame( '1.4.2', $rows[0]['Version'] );

			// 1b. Non-numeric prerelease plugin headers still win over ExtensionMetadata::$version while SupportReport keeps its stricter sharing policy.
			$GLOBALS['ran_booster_support_version'] = '1.4.2-preview.1';
			$preview_facts                          = new InstallationFacts( $official, add_ons: $declared_addon );
			$rows                                   = $preview_facts->components();
			self::assertCount( 1, $rows );
			self::assertSame( '1.4.2-preview.1', $rows[0]['Version'] );

			$report = json_decode( ( new SupportReport( $preview_facts ) )->generate( array() )['text'], true );
			self::assertIsArray( $report );
			self::assertSame( 'Bitbucket Cloud', $report['sections']['installation']['data']['components'][0]['name'] ?? null );
			self::assertSame( 'Unknown', $report['sections']['installation']['data']['components'][0]['version'] ?? null );

			// 2. When the plugin header yields no valid version, joined declared ExtensionMetadata::$version is preserved.
			$GLOBALS['ran_booster_support_version'] = '';
			$rows                                   = ( new InstallationFacts( $official, add_ons: $declared_addon ) )->components();
			self::assertCount( 1, $rows );
			self::assertSame( 'dev-main', $rows[0]['Version'] );

			// 3. When neither header nor ExtensionMetadata provides a version, resolve to Unknown.
			$empty_addon = new AdminAddOnRegistry();
			$empty_addon->register(
				new AdminAddOnTab(
					'ran-booster-bitbucket',
					'bitbucket',
					'Bitbucket',
					static function (): void {}
				)
			);
			$rows = ( new InstallationFacts( $official, add_ons: $empty_addon ) )->components();
			self::assertCount( 1, $rows );
			self::assertSame( 'Unknown', $rows[0]['Version'] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the isolated fixture file.
			unlink( $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated plugin directory.
			rmdir( dirname( $file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated fixture root.
			rmdir( $root );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_core_configuration_checks_api_markers_against_shared_constants(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', ProviderRegistry::API_VERSION );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', AdminAddOnRegistry::API_VERSION );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', AdminInteractionFacade::API_VERSION );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION + 1 );

		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->core_configuration();

		self::assertSame( (string) ProviderRegistry::API_VERSION, $rows['RAN_BOOSTER_PROVIDER_API_VERSION'] );
		self::assertSame( (string) AdminAddOnRegistry::API_VERSION, $rows['RAN_BOOSTER_ADDON_API_VERSION'] );
		self::assertSame( (string) AdminInteractionFacade::API_VERSION, $rows['RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION'] );
		self::assertSame( 'Invalid', $rows['RAN_BOOSTER_PORTABILITY_API_VERSION'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_environment_reports_disallow_file_mods_constant_even_if_filter_returns_true(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress policy constant.
		define( 'DISALLOW_FILE_MODS', true );
		// PackageMutationGuard::file_mods_disabled() still blocks when DISALLOW_FILE_MODS is true even if a filter returns true.
		$GLOBALS['ran_booster_diagnostic_policy_allowed'] = true;

		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->environment();

		self::assertSame( 'Enabled', $rows['DISALLOW_FILE_MODS'] );
		self::assertSame( 'Disabled (DISALLOW_FILE_MODS)', $rows['File modifications'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_environment_and_support_report_keep_file_mod_filter_values_closed_without_leaking_plugin_names(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$root       = sys_get_temp_dir() . '/booster-file-mod-env-' . bin2hex( random_bytes( 8 ) );
		$plugin_dir = $root . '/private-host-path/plugins';
		$mu_dir     = $root . '/private-host-path/mu-plugins';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable plugin fixture directories.
		mkdir( $plugin_dir . '/acme-private-client', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable plugin fixture directories.
		mkdir( $plugin_dir . '/ghp_secret_canary_plugin', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable mu-plugin fixture directory.
		mkdir( $mu_dir, 0700, true );

		$plugin_file = $plugin_dir . '/acme-private-client/acme-private-client.php';
		$canary_file = $plugin_dir . '/ghp_secret_canary_plugin/lock.php';
		$mu_file     = $mu_dir . '/managed-host-lock.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixtures.
		file_put_contents( $plugin_file, "<?php\nreturn static fn (): bool => false;\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixtures.
		file_put_contents( $canary_file, "<?php\nreturn static fn (): bool => false;\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixtures.
		file_put_contents( $mu_file, "<?php\nreturn static fn (): bool => false;\n" );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress mu-plugin directory constant.
			define( 'WPMU_PLUGIN_DIR', $mu_dir );
			$plugin_closure                                   = require $plugin_file;
			$canary_closure                                   = require $canary_file;
			$mu_closure                                       = require $mu_file;
			$GLOBALS['ran_booster_diagnostic_policy_allowed'] = false;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'private_plugin' => array( 'function' => $plugin_closure ),
						),
					),
				),
			);

			$facts = new InstallationFacts( new ProviderRegistry() );
			$rows  = $facts->environment();

			// Installation -> Environment and SupportReport JSON must emit only the closed value and never leak plugin slugs.
			self::assertSame( 'Default', $rows['DISALLOW_FILE_MODS'] );
			self::assertSame( 'Disabled (file_mod_allowed filter)', $rows['File modifications'] );
			self::assertStringNotContainsString( 'acme-private-client', implode( ' ', $rows ) );
			self::assertStringNotContainsString( 'private-host-path', implode( ' ', $rows ) );

			$report_json = ( new SupportReport( $facts ) )->generate( array() )['text'];
			self::assertStringContainsString( '"file_modifications": "Disabled (file_mod_allowed filter)"', $report_json );
			self::assertStringNotContainsString( 'acme-private-client', $report_json );
			self::assertStringNotContainsString( 'private-host-path', $report_json );

			// Privileged on-screen helper attributes basename-only plugin and mu-plugin sources cleanly.
			self::assertSame(
				array( 'filter', array( array( 'plugin', 'acme-private-client' ) ) ),
				InstallationFacts::file_mod_restriction_cause()
			);

			// Mixed hook table with an unattributable callback (e.g. __return_false / core / outside closure) must NOT blame a co-registered plugin.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate mixed hook table for innocent-plugin non-blame check.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'unattributable' => array( 'function' => 'strlen' ),
							'plugin'         => array( 'function' => $plugin_closure ),
						),
					),
				),
			);
			self::assertSame( array( 'filter', array() ), InstallationFacts::file_mod_restriction_cause() );

			// Two attributable callbacks (mu-plugin + plugin) both attribute; secret-shaped plugin names are rejected.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate dual attributable callbacks.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'mu'     => array( 'function' => $mu_closure ),
							'plugin' => array( 'function' => $plugin_closure ),
						),
					),
				),
			);
			self::assertSame(
				array(
					'filter',
					array(
						array( 'mu_plugin', 'managed-host-lock.php' ),
						array( 'plugin', 'acme-private-client' ),
					),
				),
				InstallationFacts::file_mod_restriction_cause()
			);

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate token-shaped plugin slug fixture.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'canary' => array( 'function' => $canary_closure ),
						),
					),
				),
			);
			self::assertSame( array( 'filter', array() ), InstallationFacts::file_mod_restriction_cause() );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture file.
			unlink( $plugin_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture file.
			unlink( $canary_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture file.
			unlink( $mu_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture directory.
			rmdir( dirname( $plugin_file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture directory.
			rmdir( dirname( $canary_file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture directory.
			rmdir( $plugin_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture directory.
			rmdir( $mu_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture parent directory.
			rmdir( dirname( $mu_dir ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture root.
			rmdir( $root );
		}
	}

	private function provider_with_extension( string $code, string $label, ?ExtensionMetadata $extension ): RepositoryProvider {
		return new class( $code, $label, $extension ) implements RepositoryProvider {
			use SuppliesProviderManualCapabilities;

			public function __construct(
				private readonly string $code,
				private readonly string $label,
				private readonly ?ExtensionMetadata $extension
			) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( $this->code ),
					$this->label,
					'https://example.test/',
					'Owner',
					null,
					1,
					$this->extension
				);
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return new class() implements ProviderDiagnostics {
					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Passive component observation must never invoke diagnostics.
					public function diagnose( ProviderDiagnosticRequest $request ): array {
						throw new \RuntimeException( 'Diagnostics must not run.' );
					}
				};
			}
		};
	}
}
