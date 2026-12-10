<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageOperationGlobalWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminPackageProjection;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Theme;
use ReflectionClass;

final class EncodedPackageIdentifierTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$GLOBALS['ran_booster_dashboard_test_multisite']         = false;
		$GLOBALS['ran_booster_package_view_multisite']           = false;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_admin_view_actions']               = array();
		$GLOBALS['ran_booster_admin_view_filters']               = array();
		$GLOBALS['ran_booster_test_capability_checks']           = array();
		$GLOBALS['ran_booster_test_nonce_checks']                = array();
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'  => true,
			'install_plugins' => true,
			'install_themes'  => true,
			'update_plugins'  => true,
			'update_themes'   => true,
		);
		$GLOBALS['ran_booster_test_nonce_valid']                 = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_admin_view_actions'],
			$GLOBALS['ran_booster_admin_view_filters'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid']
		);
	}

	public function test_unencoded_query_arg_control_reproduces_wordpress_corruption(): void {
		$base = 'https://example.test/wp-admin/admin.php';

		$percent = $this->parse_sanitized_url_query(
			add_query_arg( array( 'package' => 'my-plugin/m%20ain.php' ), $base )
		);
		self::assertSame( 'my-plugin/m ain.php', $percent['package'] ?? null );

		$ampersand = $this->parse_sanitized_url_query(
			add_query_arg( array( 'package' => 'my-plugin/a&b.php' ), $base )
		);
		self::assertSame( 'my-plugin/a', $ampersand['package'] ?? null );

		$plus_and_hash = $this->parse_sanitized_url_query(
			add_query_arg( array( 'package' => 'my-plugin/a+b#c.php' ), $base )
		);
		self::assertSame( 'my-plugin/a b', $plus_and_hash['package'] ?? null );

		$malformed = $this->parse_sanitized_url_query(
			add_query_arg( array( 'package' => "my-plugin/bad\x80.php" ), $base )
		);
		self::assertSame( 'my-plugin/bad.php', $malformed['package'] ?? null );
	}

	/** @return array<string, array{string, string, bool}> */
	public static function encoded_identifiers(): array {
		return array(
			'plugin literal percent-20'   => array( 'plugin', 'my-plugin/m%20ain.php', true ),
			'plugin raw ampersand'        => array( 'plugin', 'my-plugin/a&b.php', true ),
			'plugin html entity filename' => array( 'plugin', 'my-plugin/a&amp;b.php', true ),
			'plugin plus and hash'        => array( 'plugin', 'my-plugin/a+b#c.php', true ),
			'plugin malformed utf8 byte'  => array( 'plugin', "my-plugin/bad\x80.php", false ),
			'theme percent and ampersand' => array( 'theme', 'my-theme%20a&b', true ),
			'theme plus and hash'         => array( 'theme', 'my-theme+a#b', true ),
			'theme malformed utf8 byte'   => array( 'theme', "bad-theme\x80", false ),
		);
	}

	/** @return array<string, array{string, string}> */
	public static function valid_utf8_encoded_identifiers(): array {
		return array(
			'plugin literal percent-20'   => array( 'plugin', 'my-plugin/m%20ain.php' ),
			'plugin raw ampersand'        => array( 'plugin', 'my-plugin/a&b.php' ),
			'plugin html entity filename' => array( 'plugin', 'my-plugin/a&amp;b.php' ),
			'plugin plus and hash'        => array( 'plugin', 'my-plugin/a+b#c.php' ),
			'theme percent and ampersand' => array( 'theme', 'my-theme%20a&b' ),
			'theme plus and hash'         => array( 'theme', 'my-theme+a#b' ),
		);
	}

	/** @return array<string, array{string, string}> */
	public static function rejected_notice_identifiers(): array {
		return array(
			'plugin malformed utf8 byte' => array( 'plugin', "my-plugin/bad\x80.php" ),
			'theme malformed utf8 byte'  => array( 'theme', "bad-theme\x80" ),
			'plugin nul control byte'    => array( 'plugin', "my-plugin/bad\x00.php" ),
			'plugin lf control byte'     => array( 'plugin', "my-plugin/bad\n.php" ),
			'plugin crlf control bytes'  => array( 'plugin', "my-plugin/bad\r\n.php" ),
			'plugin tab control byte'    => array( 'plugin', "my-plugin/bad\t.php" ),
			'plugin us control byte'     => array( 'plugin', "my-plugin/bad\x1F.php" ),
			'plugin del control byte'    => array( 'plugin', "my-plugin/bad\x7F.php" ),
			'plugin leading whitespace'  => array( 'plugin', ' my-plugin/main.php' ),
			'plugin trailing whitespace' => array( 'plugin', 'my-plugin/main.php ' ),
			'empty identifier'           => array( 'plugin', '' ),
			'overlong 256-byte theme id' => array( 'theme', str_repeat( 'a', 256 ) ),
		);
	}

	#[DataProvider( 'encoded_identifiers' )]
	public function test_recovery_view_encodes_recovery_target_in_form_action_without_double_encoding(
		string $type,
		string $identifier,
		bool $valid_utf8
	): void {
		unset( $valid_utf8 );
		$package_view = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();

		foreach ( array( 'damaged', 'unregistered' ) as $recovery_state ) {
			$recovery_identifier   = $identifier;
			$recovery_name         = 'Example';
			$recovery_reason       = 'Saved management settings could not be read.';
			$recovery_blocker      = null;
			$recovery_confirmation = array(
				'id'               => '42',
				'package'          => $identifier,
				'type'             => 'plugin' === $type ? 1 : 2,
				'adoption_token'   => 'lifetime-token',
				'source'           => 'branch',
				'digest'           => 'record-digest',
				'installed_digest' => 'installed-digest',
				'folder_absent'    => false,
			);
			$messages              = array();

			$html = '';
			ob_start();
			try {
				require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
			} finally {
				$html = (string) ob_get_clean();
			}

			$action = $this->extract_single_attribute( $html, '/<form method="post" action="([^"]+)"/' );
			$this->assert_query_param_preserved(
				$action,
				'recovery_target',
				$identifier,
				array(
					'page'     => $package_view->get_page_slug(),
					'recovery' => '1',
				)
			);
		}
	}

	#[DataProvider( 'encoded_identifiers' )]
	public function test_recovery_view_encodes_package_settings_link_without_double_encoding(
		string $type,
		string $identifier,
		bool $valid_utf8
	): void {
		unset( $valid_utf8 );
		$package_view          = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$recovery_identifier   = $identifier;
		$recovery_name         = 'Example';
		$recovery_state        = 'healthy';
		$recovery_reason       = 'Management settings are available.';
		$recovery_blocker      = null;
		$recovery_confirmation = null;
		$messages              = array();

		$html = '';
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
		} finally {
			$html = (string) ob_get_clean();
		}

		$href = $this->extract_single_attribute( $html, '/href="([^"]+)">Open package settings<\/a>/' );
		$this->assert_query_param_preserved(
			$href,
			'package',
			$identifier,
			array( 'page' => $package_view->get_page_slug() )
		);
	}

	#[DataProvider( 'encoded_identifiers' )]
	public function test_index_view_encodes_unavailable_package_review_link_without_double_encoding(
		string $type,
		string $identifier,
		bool $valid_utf8
	): void {
		unset( $valid_utf8 );
		$package_view         = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$packages             = array();
		$package_providers    = array(
			array(
				'code'  => 'gh',
				'label' => 'GitHub',
			),
		);
		$package_return_args  = array(
			'return_type' => $type,
			'return_s'    => 'a&b',
		);
		$messages             = array();
		$unavailable_packages = array(
			array(
				'identifier' => $identifier,
				'repository' => 'owner/repo',
				'provider'   => 'gh',
				'source'     => 'branch',
			),
		);

		$html = '';
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		} finally {
			$html = (string) ob_get_clean();
		}

		$href = $this->extract_single_attribute( $html, '/href="([^"]+)">Review &amp; stop managing/' );
		$this->assert_query_param_preserved(
			$href,
			'package',
			$identifier,
			array(
				'page'        => $package_view->get_page_slug(),
				'return_type' => $type,
				'return_s'    => 'a&b',
			)
		);
	}

	#[DataProvider( 'encoded_identifiers' )]
	public function test_package_page_presenter_projection_encodes_settings_url_without_double_encoding(
		string $type,
		string $identifier,
		bool $valid_utf8
	): void {
		unset( $valid_utf8 );
		$package_view        = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package             = $this->package_with_identifier( $type, $identifier );
		$captured_projection = null;
		$captured_action_url = null;

		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][] = static function (
			AdminPackageProjection $projection,
			string $settings_url
		) use (
			&$captured_projection,
			&$captured_action_url
		): void {
			$captured_projection = $projection;
			$captured_action_url = $settings_url;
		};

		$edit_data = $package_view->edit(
			$package,
			array(
				'providers' => array(
					array(
						'code'                  => 'gh',
						'label'                 => 'GitHub',
						'available'             => true,
						'can_deploy'            => true,
						'browse'                => false,
						'has_webhooks'          => false,
						'credentials'           => array(),
						'default_credential_id' => '',
					),
				),
			),
			null,
			'branch'
		);

		self::assertInstanceOf( AdminPackageProjection::class, $captured_projection );
		self::assertIsString( $captured_action_url );
		self::assertSame( $identifier, $captured_projection->identifier() );
		self::assertSame( $captured_projection->settings_url(), $captured_action_url );
		$this->assert_query_param_preserved(
			$captured_projection->settings_url(),
			'package',
			$identifier,
			array( 'page' => $package_view->get_page_slug() )
		);

		$choices    = $edit_data['package_source']['choices'] ?? null;
		$branch_url = is_array( $choices ) && is_array( $choices['branch'] ?? null ) && is_string( $choices['branch']['url'] ?? null )
			? $choices['branch']['url']
			: '';
		self::assertNotSame( '', $branch_url );
		$this->assert_query_param_preserved(
			$branch_url,
			'package',
			$identifier,
			array(
				'page'        => $package_view->get_page_slug(),
				'source_view' => 'branch',
			)
		);
	}

	#[DataProvider( 'encoded_identifiers' )]
	public function test_package_status_projection_list_row_encodes_edit_url_without_double_encoding(
		string $type,
		string $identifier,
		bool $valid_utf8
	): void {
		unset( $valid_utf8 );
		$package_view        = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package             = $this->package_with_identifier( $type, $identifier );
		$package_return_args = array(
			'return_type' => $type,
			'return_s'    => 'a&b',
		);
		$provider_row        = array(
			'code'         => 'gh',
			'label'        => 'GitHub',
			'available'    => true,
			'can_deploy'   => true,
			'browse'       => false,
			'has_webhooks' => false,
			'credentials'  => array(),
		);
		$row                 = PackageStatusProjection::list_row(
			$package,
			$package_view,
			$provider_row,
			array(),
			array(),
			array(
				'badges' => array(
					array(
						'label' => 'Check failed',
						'tone'  => 'error',
					),
				),
				'status' => 'Release check failed.',
			),
			array(),
			false,
			false,
			false,
			null,
			null,
			$package_return_args,
			true
		);

		self::assertIsString( $row['edit_url'] ?? null );
		$this->assert_query_param_preserved(
			$row['edit_url'],
			'package',
			$identifier,
			array(
				'page'        => $package_view->get_page_slug(),
				'return_type' => $type,
				'return_s'    => 'a&b',
			)
		);

		self::assertIsString( $row['status_line'] ?? null );
		$advanced_href = $this->extract_single_attribute( $row['status_line'], '/href="([^"]+)"/' );
		$this->assert_query_param_preserved(
			$advanced_href,
			'package',
			$identifier,
			array(
				'page'                      => $package_view->get_page_slug(),
				'return_type'               => $type,
				'return_s'                  => 'a&b',
				'ran_booster_open_advanced' => '1',
			)
		);

		$packages          = array( $package );
		$package_providers = array( $provider_row );
		$package_rows      = array( $identifier => $row );
		$messages          = array();
		$html              = '';
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		} finally {
			$html = (string) ob_get_clean();
		}

		$edit_href = $this->extract_single_attribute( $html, '/href="([^"]+)"[^>]*>Edit settings/' );
		$this->assert_query_param_preserved(
			$edit_href,
			'package',
			$identifier,
			array(
				'page'        => $package_view->get_page_slug(),
				'return_type' => $type,
				'return_s'    => 'a&b',
			)
		);
	}

	#[DataProvider( 'encoded_identifiers' )]
	public function test_package_status_projection_edit_encodes_settings_url_and_save_url_without_double_encoding(
		string $type,
		string $identifier,
		bool $valid_utf8
	): void {
		unset( $valid_utf8 );
		$package_view        = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$package             = $this->package_with_identifier( $type, $identifier );
		$package_return_args = array(
			'return_type' => $type,
			'return_s'    => 'a&b',
		);
		$projection          = PackageStatusProjection::edit(
			$package,
			$package_view,
			array(
				'providers' => array(
					array(
						'code'                  => 'gh',
						'label'                 => 'GitHub',
						'available'             => true,
						'can_deploy'            => true,
						'browse'                => false,
						'has_webhooks'          => false,
						'credentials'           => array(),
						'default_credential_id' => '',
					),
				),
			),
			null,
			array(
				'choices'           => array(),
				'advanced_sections' => array(),
				'advanced_summary'  => 'Branch · main',
				'selected'          => 'release_asset',
				'current'           => 'branch',
				'advanced_open'     => false,
				'unavailable'       => false,
			),
			false,
			$package_return_args
		);

		self::assertIsString( $projection['settings_url'] ?? null );
		$this->assert_query_param_preserved(
			$projection['settings_url'],
			'package',
			$identifier,
			array(
				'page'        => $package_view->get_page_slug(),
				'return_type' => $type,
				'return_s'    => 'a&b',
			)
		);

		self::assertIsString( $projection['settings_save_url'] ?? null );
		$this->assert_query_param_preserved(
			$projection['settings_save_url'],
			'package',
			$identifier,
			array(
				'page'        => $package_view->get_page_slug(),
				'return_type' => $type,
				'return_s'    => 'a&b',
				'source_view' => 'release_asset',
			)
		);
	}

	#[DataProvider( 'valid_utf8_encoded_identifiers' )]
	public function test_add_success_notice_preserves_encoded_identifiers_across_nonce_verification(
		string $type,
		string $identifier
	): void {
		$controller = new PackageAdminController();

		foreach ( array( 'edit', 'install', 'update', 'unlink', 'unlink-absent', 'unlink-on-disk', 'already-managed', 'connect', 'connect-unchanged' ) as $operation ) {
			$_GET = array(
				'ran_booster_result'        => $operation,
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ),
			);

			$dashboard = $this->recording_dashboard();
			$notice    = $controller->add_success_notice( $dashboard, $type );

			$expected_operation = in_array( $operation, array( 'connect', 'connect-unchanged' ), true )
				? 'edit'
				: $operation;
			self::assertSame(
				array(
					'operation'  => $expected_operation,
					'identifier' => $identifier,
				),
				$notice,
				$operation
			);
			self::assertCount( 1, $dashboard->messages, $operation );
			if ( 'edit' === $operation ) {
				self::assertSame( $identifier, $dashboard->messages[0]['saved_package'] ?? null );
			}
		}
	}

	public function test_add_success_notice_preserves_percent_octets_when_sanitize_text_field_strips_them(): void {
		$repo_root = dirname( __DIR__, 2 );
		$probe     = <<<'PHP'
declare(strict_types=1);

$repo_root = $argv[1];
require_once $repo_root . '/vendor/autoload.php';

// WordPress-faithful _sanitize_text_fields() double: strips %XX octets and invalid UTF-8.
function sanitize_text_field( mixed $value ): string {
	$str = (string) $value;
	if ( 1 !== preg_match( '//u', $str ) ) {
		return '';
	}
	$filtered = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', (string) preg_replace( '/<[^>]*>/', '', $str ) ) );
	while ( 1 === preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
		$filtered = str_replace( $match[0], '', $filtered );
	}
	return trim( (string) preg_replace( '/ +/', ' ', $filtered ) );
}
function sanitize_key( mixed $value ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function wp_unslash( mixed $value ): mixed {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function __( string $text, string $domain = 'default' ): string {
	unset( $domain );
	return $text;
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function wp_create_nonce( string $action ): string {
	return 'nonce-for-' . hash( 'sha256', $action );
}
function wp_verify_nonce( string $nonce, string $action ): int|false {
	return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
}
function is_wp_error( mixed $value ): bool {
	unset( $value );
	return false;
}
function wp_strip_all_tags( mixed $value, bool $remove_breaks = false ): string {
	unset( $remove_breaks );
	return (string) preg_replace( '/<[^>]*>/', '', (string) $value );
}

// Control assertion: prove WordPress's sanitize_text_field() really strips %20 here.
if ( 'my-plugin/main.php' !== sanitize_text_field( 'my-plugin/m%20ain.php' ) ) {
	fwrite( STDERR, "Control failed: sanitize_text_field did not strip %20.\n" );
	exit( 2 );
}

$dashboard = ( new ReflectionClass( \RAN\Dashboard::class ) )->newInstanceWithoutConstructor();
$controller = new \RAN\Admin\PackageAdminController();

$cases = array(
	array( 'plugin', 'unlink', 'my-plugin/m%20ain.php' ),
	array( 'plugin', 'edit', 'my-plugin/m%20ain.php' ),
	array( 'plugin', 'unlink-absent', 'my-plugin/a&b.php' ),
	array( 'plugin', 'unlink-on-disk', 'my-plugin/a+b#c.php' ),
	array( 'theme', 'unlink', 'my-theme%20a&b' ),
);

foreach ( $cases as list( $type, $operation, $identifier ) ) {
	$dashboard->messages = array();
	$_GET                = array(
		'ran_booster_result'        => $operation,
		'ran_booster_package'       => $identifier,
		'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ),
	);
	$result = $controller->add_success_notice( $dashboard, $type );
	if ( ! is_array( $result ) || ( $result['identifier'] ?? null ) !== $identifier || count( $dashboard->messages ) !== 1 ) {
		fwrite( STDERR, 'Failed for ' . $type . ':' . $operation . ':' . $identifier . "\n" );
		exit( 3 );
	}
}

echo 'OK';
PHP;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated PHP process installs a WordPress-faithful %XX-stripping sanitize_text_field() double.
		$process = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-r', $probe, '--', $repo_root ),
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		self::assertSame( 0, $exit_code, $stderr );
		self::assertSame( 'OK', $stdout );
	}

	#[DataProvider( 'rejected_notice_identifiers' )]
	public function test_add_success_notice_rejects_malformed_utf8_and_control_characters_even_with_matching_nonce(
		string $type,
		string $identifier
	): void {
		$controller = new PackageAdminController();

		foreach ( array( 'edit', 'unlink', 'unlink-absent', 'unlink-on-disk' ) as $operation ) {
			$_GET = array(
				'ran_booster_result'        => $operation,
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ),
			);

			$dashboard = $this->recording_dashboard();
			self::assertNull( $controller->add_success_notice( $dashboard, $type ), $operation );
			self::assertSame( array(), $dashboard->messages, $operation );
		}
	}

	/**
	 * @param array<string, string> $expected_other_params
	 */
	private function assert_query_param_preserved(
		string $url,
		string $param,
		string $identifier,
		array $expected_other_params
	): void {
		self::assertStringContainsString( $param . '=' . rawurlencode( $identifier ), $url );
		self::assertStringNotContainsString(
			$param . '=' . rawurlencode( rawurlencode( $identifier ) ),
			$url,
			'Identifier must not be double-encoded.'
		);

		$query = $this->parse_sanitized_url_query( $url );
		self::assertSame( $identifier, $query[ $param ] ?? null );
		foreach ( $expected_other_params as $key => $expected ) {
			self::assertSame( $expected, $query[ $key ] ?? null, $key );
		}
	}

	private function extract_single_attribute( string $html, string $pattern ): string {
		self::assertSame( 1, preg_match( $pattern, $html, $matches ), 'Expected pattern not found in rendered HTML.' );

		return html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Mirrors WordPress's URL/redirect sanitization (including stripping raw invalid bytes
	 * and splitting at raw '#' fragments) before parsing the query string into $_GET.
	 *
	 * @return array<string, mixed>
	 */
	private function parse_sanitized_url_query( string $url ): array {
		$sanitized = str_replace( ' ', '%20', $url );
		$utf8      = '/((?:[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|[\xEE-\xEF][\x80-\xBF]{2}|\xF0[\x90-\xBF][\x80-\xBF]{2}|\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}){1,40})/';
		$sanitized = (string) preg_replace_callback(
			$utf8,
			static fn ( array $matches ): string => rawurlencode( (string) $matches[0] ),
			$sanitized
		);
		$sanitized = (string) preg_replace( '|[^a-z0-9-~+_.?#=&;,/:%!*\[\]()@]|i', '', $sanitized );
		$sanitized = (string) preg_replace( '/\0+/', '', $sanitized );
		$sanitized = str_ireplace( array( '%0d', '%0a' ), '', $sanitized );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Local admin URL fixture.
		$raw_query = (string) parse_url( $sanitized, PHP_URL_QUERY );
		$parsed    = array();
		parse_str( $raw_query, $parsed );

		/** @var array<string, mixed> $parsed */
		return $parsed;
	}

	private function package_with_identifier( string $type, string $identifier ): Package {
		if ( 'plugin' === $type ) {
			$package = Plugin::from_wp_array(
				$identifier,
				array(
					'Name'        => 'Example Plugin',
					'PluginURI'   => '',
					'Version'     => '1.0.0',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => '',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => 'Example Plugin',
					'AuthorName'  => '',
				)
			);
		} else {
			$package = new class( $identifier ) extends Theme {
				public function __construct( string $stylesheet = '' ) {
					$this->stylesheet = $stylesheet;
					$this->name       = 'Example Theme';
					$this->version    = '1.0.0';
				}
			};
		}

		$package->set_repository( new ManagedRepository( 'gh', 'owner/repo', 'repo-1', 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( PackageSource::BRANCH, 1 );

		return $package;
	}

	private function recording_dashboard(): Dashboard {
		return ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
	}
}
