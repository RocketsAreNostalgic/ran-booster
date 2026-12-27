<?php
/**
 * Contract tests for preserving opaque provider_repository_id values across failed-POST Create and Edit re-renders.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\Theme;

/**
 * Verifies opaque provider_repository_id values survive failed-POST form
 * re-renders in both Create and Edit package views without tag stripping,
 * whitespace collapsing, or HTML-entity decoding, while stripping ASCII
 * control characters and double-encoding HTML attributes (#1533).
 */
final class OpaqueRepositoryIdRerenderTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		self::initialize_view_globals();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset(
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_bulk_active_plugins'],
			$GLOBALS['ran_booster_test_capabilities']
		);
	}

	public function test_create_view_preserves_opaque_provider_repository_id_on_failed_post_rerender(): void {
		$providers = self::provider_settings();
		foreach ( self::opaque_repository_id_cases() as $label => list( $type, $submitted_id, $expected_id ) ) {
			$_POST['ran_booster'] = self::submitted_payload( 'install-' . $type, $submitted_id, 'picker' );
			$this->assert_provider_repository_id_hidden_input( self::render_create( $type, $providers ), $expected_id, $label );
		}
	}

	public function test_edit_projection_and_view_preserve_opaque_provider_repository_id_on_failed_post_rerender(): void {
		$providers = self::provider_settings();
		foreach ( self::opaque_repository_id_cases() as $label => list( $type, $submitted_id, $expected_id ) ) {
			$package_view = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
			$package      = self::make_package( $type, 'repo<stored>  id' );
			$submitted    = self::submitted_payload( 'edit-' . $type, $submitted_id, 'stored' );

			// Direct projection contract.
			$projection = PackageStatusProjection::edit(
				$package,
				$package_view,
				$providers,
				null,
				array(
					'choices'           => array(),
					'advanced_sections' => array(),
				),
				false,
				array(),
				$submitted
			);
			self::assertSame( $expected_id, $projection['provider_repository_id'], $label );

			// Presenter -> $package_edit_projection -> views/packages/edit.php path.
			$this->assert_provider_repository_id_hidden_input(
				self::render_edit_via_presenter( $package_view, $package, $providers, $submitted ),
				$expected_id,
				$label . ' (presenter)'
			);

			// Direct views/packages/edit.php path with $submitted_package binding.
			$this->assert_provider_repository_id_hidden_input(
				$this->render_edit_with_submitted_binding( $package_view, $package, $providers, $submitted ),
				$expected_id,
				$label . ' (direct)'
			);
		}
	}

	/**
	 * Verifies Create and Edit views still double-encode literal HTML entities
	 * when WordPress's real non-double-encoding esc_attr() is active.
	 */
	public function test_create_and_edit_views_preserve_literal_html_entities_under_wordpress_faithful_esc_attr(): void {
		$repo_root = dirname( __DIR__, 2 );
		$probe     = <<<'PHP'
declare(strict_types=1);
$repo_root = $argv[1];
require_once $repo_root . '/vendor/autoload.php';
require_once $repo_root . '/tests/Support/PackageSourceGateWordPressFunctions.php';

// Real WordPress esc_attr() calls _wp_specialchars(..., ENT_QUOTES, false, false) with double_encode = false.
function esc_attr( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
}

// Real WordPress wp_unslash() strips one layer of magic-quote slashes.
function wp_unslash( mixed $value ): mixed {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}

require_once $repo_root . '/tests/Support/WordPressTestStubs.php';
echo json_encode( \RAN\Tests\Admin\OpaqueRepositoryIdRerenderTest::collect_wordpress_entity_round_trip_results(), JSON_THROW_ON_ERROR );
PHP;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful esc_attr() (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $probe, '--', $repo_root ),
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

		$result = json_decode( (string) $stdout, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );
		// Confirm the subprocess esc_attr() faithfully models WordPress double_encode = false.
		self::assertSame( 'repo&amp;id', $result['esc_attr_sample'] );
		self::assertIsArray( $result['cases'] );

		foreach ( self::wordpress_entity_round_trip_cases() as $label => list( , $opaque_id ) ) {
			self::assertArrayHasKey( $label, $result['cases'] );
			$rendered = $result['cases'][ $label ];
			self::assertIsArray( $rendered, $label );
			self::assertIsString( $rendered['create_html'] ?? null, $label );
			self::assertIsString( $rendered['edit_html'] ?? null, $label );

			$this->assert_provider_repository_id_hidden_input( $rendered['create_html'], $opaque_id, $label . ' (create)' );
			$this->assert_provider_repository_id_hidden_input( $rendered['edit_html'], $opaque_id, $label . ' (edit)' );
		}
	}

	/**
	 * Executes all WordPress-faithful esc_attr() round-trip cases inside the isolated subprocess.
	 *
	 * @return array{esc_attr_sample: string, cases: array<string, array{create_html: string, edit_html: string}>}
	 */
	public static function collect_wordpress_entity_round_trip_results(): array {
		self::initialize_view_globals();
		$providers = self::provider_settings();
		$cases     = array();

		foreach ( self::wordpress_entity_round_trip_cases() as $label => list( $type, $opaque_id ) ) {
			$slashed_id           = addslashes( $opaque_id );
			$_POST['ran_booster'] = self::submitted_payload( 'install-' . $type, $slashed_id, 'picker' );
			$create_html          = self::render_create( $type, $providers );

			$package_view    = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
			$package         = self::make_package( $type, 'repo&amp;stored' );
			$edit_html       = self::render_edit_via_presenter( $package_view, $package, $providers, self::submitted_payload( 'edit-' . $type, $slashed_id, 'stored' ) );
			$cases[ $label ] = array(
				'create_html' => $create_html,
				'edit_html'   => $edit_html,
			);
		}

		return array(
			'esc_attr_sample' => esc_attr( 'repo&amp;id' ),
			'cases'           => $cases,
		);
	}

	/** @return array<string, string> */
	private static function submitted_payload( string $action, string $repository_id, string $identity_source ): array {
		return array(
			'action'                              => $action,
			'provider'                            => 'gh',
			'repository'                          => 'owner/example',
			'branch'                              => 'main',
			'provider_repository_id'              => $repository_id,
			'provider_repository_identity_source' => $identity_source,
		);
	}

	/** @return iterable<string, array{'plugin'|'theme', string, string}> */
	private static function opaque_repository_id_cases(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			yield $type . ' angle brackets and repeated spaces' => array( $type, 'repo<1>  id', 'repo<1>  id' );
			yield $type . ' leading trailing spaces and attribute-sensitive characters' => array( $type, '  repo<tag>  "quoted" & \'single\'  ', '  repo<tag>  "quoted" & \'single\'  ' );
			yield $type . ' literal named HTML entity preserved' => array( $type, 'repo&amp;id', 'repo&amp;id' );
			yield $type . ' literal numeric HTML entity preserved' => array( $type, 'repo&#65;id', 'repo&#65;id' );
			yield $type . ' ASCII control characters stripped while opaque bytes remain' => array( $type, "repo<1>\x00  \r\n\t\x1F\x7Fid", 'repo<1>  id' );
			yield $type . ' invalid UTF-8 fails closed to empty string' => array( $type, "\xFF\xFErepo<1>", '' );
		}
	}

	/** @return iterable<string, array{'plugin'|'theme', string}> */
	private static function wordpress_entity_round_trip_cases(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			yield $type . ' literal &amp; entity' => array( $type, 'repo&amp;id' );
			yield $type . ' literal &#65; numeric entity' => array( $type, 'repo&#65;id' );
			yield $type . ' combined quotes, backslash, spaces, tags, and entities' => array( $type, "repo\\<1>  'a' \"b\" &amp; &#65;" );
		}
	}

	private static function initialize_view_globals(): void {
		$_GET  = array();
		$_POST = array();
		$GLOBALS['ran_booster_package_view_multisite']           = false;
		$GLOBALS['ran_booster_dashboard_test_multisite']         = false;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_bulk_active_plugins']              = array();
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'         => true,
			'activate_plugins'       => true,
			'activate_plugin'        => true,
			'deactivate_plugin'      => true,
			'manage_network_plugins' => true,
			'switch_themes'          => true,
			'manage_network_themes'  => true,
		);
	}

	private function assert_provider_repository_id_hidden_input( string $html, string $expected_id, string $context ): void {
		$xpath = $this->xpath( $html );
		$query = '//input[@type="hidden" and @name="ran_booster[provider_repository_id]"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $query . ')' ), $context );
		self::assertSame( $expected_id, (string) $xpath->evaluate( 'string(' . $query . '/@value)' ), $context );

		$expected_escaped_value  = htmlspecialchars( $expected_id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
		$expected_escaped_markup = '<input type="hidden" name="ran_booster[provider_repository_id]" class="ran-booster-provider-repository-id-input" value="' . $expected_escaped_value . '">';
		self::assertStringContainsString( $expected_escaped_markup, $html, $context );
		if ( str_contains( $expected_id, '<' ) || str_contains( $expected_id, '&' ) ) {
			self::assertStringNotContainsString( 'value="' . $expected_id . '"', $html, $context );
		}
	}

	/**
	 * @param 'plugin'|'theme'     $type
	 * @param array<string, mixed> $providers
	 */
	private static function render_create( string $type, array $providers ): string {
		$package_view              = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$package_provider_settings = $providers;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $providers
	 * @param array<string, mixed> $submitted_package
	 */
	private static function render_edit_via_presenter(
		PackagePagePresenter $package_view,
		Plugin|Theme $package,
		array $providers,
		array $submitted_package
	): string {
		$edit                      = $package_view->edit(
			$package,
			$providers,
			null,
			$package->get_source()->value,
			submitted_package: $submitted_package
		);
		$package_provider_settings = $edit['package_provider_settings'];
		$package_branch_readiness  = $edit['package_branch_readiness'];
		$package_extension_panels  = $edit['package_extension_panels'];
		$package_source            = $edit['package_source'];
		$package_paused            = $edit['package_paused'];
		$package_edit_projection   = $edit['package_edit_projection'];
		$package_working_copy      = false;
		$package_confirm_action    = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $providers
	 * @param array<string, mixed> $submitted
	 */
	private function render_edit_with_submitted_binding(
		PackagePagePresenter $view,
		Plugin|Theme $target,
		array $providers,
		array $submitted
	): string {
		$package_view              = $view;
		$package                   = $target;
		$package_provider_settings = $providers;
		$submitted_package         = $submitted;
		$package_source            = array(
			'choices'           => array(),
			'advanced_sections' => array(),
			'deployed_commit'   => 'abcdef1',
		);
		$package_working_copy      = false;
		$package_confirm_action    = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';

		return (string) ob_get_clean();
	}

	/** @param 'plugin'|'theme' $type */
	private static function make_package( string $type, string $repository_id ): Plugin|Theme {
		if ( 'plugin' === $type ) {
			$package = Plugin::from_wp_array(
				'example/example.php',
				array_fill_keys(
					array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ),
					''
				) + array(
					'Name'    => 'Example Package',
					'Network' => false,
				)
			);
		} else {
			$package = new class() extends Theme {
				public function __construct() {
					$this->stylesheet = 'example-theme';
					$this->name       = 'Example Package';
					$this->version    = '1.0.0';
				}
			};
		}

		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', $repository_id, 'main' ) );
		$package->set_adoption_token( 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111' );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );

		return $package;
	}

	/** @return array<string, mixed> */
	private static function provider_settings(): array {
		return array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'admin.php?page=ran-booster&tab=gh&view=credentials',
					'available'                  => true,
					'browse'                     => true,
					'list_branches'              => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new DOMXPath( $document );
	}
}
