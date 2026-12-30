<?php
/**
 * Tests for no-JS release listing, autosave descriptions, and literal entity round-tripping in ReleaseManagementDisplay.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementFixtures.php';

use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\Tests\Admin\ReleaseManagement\ReleaseManagementTestHelpers;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Tests\Support\DomXPathTrait;

final class ReleaseDisplaySnagsAndEncodingTest extends TestCase {
	use DomXPathTrait;

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	/** @return iterable<string, array{'stable'|'prerelease'}> */
	public static function release_channels(): iterable {
		yield 'stable track'     => array( 'stable' );
		yield 'prerelease track' => array( 'prerelease' );
	}

	/** @param 'stable'|'prerelease' $channel */
	#[DataProvider( 'release_channels' )]
	public function test_noscript_list_trigger_reaches_server_side_release_list_and_renders_candidates_cleanly( string $channel ): void {
		$status                   = ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: $channel );
		$tracking                 = new ReleaseTrackingFacadeDouble( $status );
		$tracking->candidate_list = new RepositoryReleaseCandidateList(
			array(
				new RepositoryReleaseCandidate( '42', 'v1.2.0', '1.2.0', false, '2026-08-20T09:00:00Z', array( 'example.zip' ) ),
				new RepositoryReleaseCandidate( '41', 'v1.1.0-beta.1', '1.1.0-beta.1', true, '2026-08-19T09:00:00Z', array( 'example.zip' ) ),
			)
		);
		$controls                 = ReleaseManagementFixture::controls( $tracking );
		$package                  = new PackageProjection( 'release_asset', 'plugin' );

		$unloaded_xpath = self::dom_xpath( ReleaseManagementTestHelpers::render_release_section( $controls, $package ) );
		self::assertCount( 0, $tracking->calls, 'Unloaded page render must not call provider.' );
		$trigger = '//noscript//a[@data-ran-booster-managed-release-no-js-list]';
		self::assert_xpath_count( 1, $unloaded_xpath, $trigger );
		self::assertSame( 'List published releases', self::xpath_text( $unloaded_xpath, $trigger ) );

		$href           = self::xpath_string( $unloaded_xpath, $trigger . '/@href' );
		$query_args     = ReleaseManagementTestHelpers::parse_url_query( $href );
		$expected_nonce = \RAN\Admin\ReleaseManagement\wp_create_nonce(
			$tracking->nonce_action( 'list_candidates', 'plugin', $status->identifier(), 3, $channel )
		);
		self::assertSame( 'ran-booster-release-track-settings', \RAN\Admin\ReleaseManagement\wp_parse_url( $href, PHP_URL_FRAGMENT ) );
		self::assertSame(
			array( 'ran-booster-plugins', 'example/example.php', 'release_asset', $channel ),
			array( $query_args['page'] ?? null, $query_args['package'] ?? null, $query_args['source_view'] ?? null, $query_args['ran_booster_release_list'] ?? null )
		);
		self::assertIsArray( $query_args['_ran_booster_release_list_nonce'] ?? null );
		self::assertSame( $expected_nonce, $query_args['_ran_booster_release_list_nonce'][ $channel ] ?? null );

		$_GET        = $query_args;
		$loaded_html = ReleaseManagementTestHelpers::render_release_section( $controls, $package );
		$_GET        = array();

		self::assertSame( array( 'list_candidates' ), array_column( $tracking->calls, 0 ) );
		$loaded_xpath = self::dom_xpath( $loaded_html );
		self::assert_xpath_count( 1, $loaded_xpath, '//details[@id="ran-booster-release-track-settings" and @open]' );
		self::assert_xpath_count( 0, $loaded_xpath, '//a[@data-ran-booster-managed-release-no-js-list]' );
		self::assert_xpath_count( 0, $loaded_xpath, '//*[@data-ran-booster-managed-release-no-js-note]' );
		self::assert_xpath_count( 1, $loaded_xpath, '//noscript/fieldset[@class="ran-booster-release-candidates" and @disabled]' );
		self::assert_xpath_count( 2, $loaded_xpath, '//noscript/fieldset[@class="ran-booster-release-candidates" and @disabled]//input[@type="radio" and @name="ran_booster_browse_candidate" and @disabled]' );
		self::assertStringContainsString( '1.2.0', $loaded_html );
		self::assertStringContainsString( '1.1.0-beta.1', $loaded_html );
	}

	public function test_noscript_list_trigger_preserves_encoded_package_query_arg_and_omits_when_disabled(): void {
		$identifier = 'my-plugin/a&amp;b.php';
		$package    = $this->createConfiguredStub(
			PackageDisplayProjection::class,
			array(
				'type'              => 'plugin',
				'identifier'        => $identifier,
				'display_name'      => 'Example Plugin',
				'source'            => 'release_asset',
				'source_revision'   => 3,
				'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=' . rawurlencode( $identifier ),
				'provider_code'     => 'gh',
				'branch'            => 'main',
				'subdirectory'      => '',
				'deployment_policy' => 'manual',
			)
		);
		$status     = ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable' );
		$display    = new ReleaseManagementDisplay();

		$enabled_html = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_settings(
				$package,
				$status,
				$package->settings_url() . '#old-fragment',
				'stable',
				array(
					'list_candidates'   => 'nonce-list-token',
					'inspect_candidate' => 'nonce-inspect-token',
				)
			)
		);
		$href         = self::xpath_string( self::dom_xpath( $enabled_html ), '//noscript//a[@data-ran-booster-managed-release-no-js-list]/@href' );
		self::assertNotSame( '', $href );
		$query = ReleaseManagementTestHelpers::parse_url_query( $href );
		self::assertSame( 'ran-booster-release-track-settings', \RAN\Admin\ReleaseManagement\wp_parse_url( $href, PHP_URL_FRAGMENT ) );
		self::assertSame( array( $identifier, 'stable' ), array( $query['package'] ?? null, $query['ran_booster_release_list'] ?? null ) );
		self::assertSame( 'nonce-list-token', is_array( $query['_ran_booster_release_list_nonce'] ?? null ) ? ( $query['_ran_booster_release_list_nonce']['stable'] ?? null ) : null );

		$disabled_html = ReleaseManagementTestHelpers::capture_output( static fn () => $display->render_settings( $package, $status, $package->settings_url(), 'stable', array() ) );
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-no-js-list', $disabled_html );
		self::assertStringNotContainsString( 'ran_booster_release_list', $disabled_html );
	}

	public function test_managed_preview_releases_description_explains_autosave_only_on_managed_edit(): void {
		$display = new ReleaseManagementDisplay();
		$cases   = array(
			'managed' => array(
				ReleaseManagementTestHelpers::capture_output(
					static fn () => $display->render_settings(
						new PackageProjection( 'release_asset', 'plugin' ),
						ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable' ),
						'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
						'stable',
						array( 'change_channel' => 'nonce-channel' )
					)
				),
				'ran-booster-release-track-description',
				true,
			),
			'branch'  => array(
				ReleaseManagementTestHelpers::capture_output(
					static fn () => $display->render_settings(
						new PackageProjection( 'branch', 'plugin' ),
						ReleaseManagementFixture::status( 'branch', 'plugin', channel: 'stable' ),
						'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
						'stable',
						array( 'enable' => 'nonce-enable' )
					)
				),
				'ran-booster-release-track-description',
				false,
			),
			'create'  => array(
				ReleaseManagementTestHelpers::capture_output(
					static fn () => $display->render_advanced_source_section( 'create', 'plugin', 'release_asset', null, null, 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create' )
				),
				'ran-booster-release-channel-description-plugin',
				false,
			),
		);
		foreach ( $cases as $label => list( $html, $id, $expects_autosave ) ) {
			$xpath = self::dom_xpath( $html );
			$text  = self::xpath_text( $xpath, '//p[@id="' . $id . '"]' );
			self::assertNotSame( '', $text, $label );
			self::assertSame( $expects_autosave, str_contains( $text, 'Saves when changed.' ), $label );
			self::assert_xpath_count( 0, $xpath, '//details[@data-ran-booster-popover]//*[@id="' . $id . '"] | //p//details[@data-ran-booster-popover]' );
			self::assert_xpath_count( $expects_autosave ? 1 : 0, $xpath, '//fieldset[contains(@class,"ran-booster-release-track-control")]/following-sibling::div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]' );
			if ( $expects_autosave ) {
				self::assertSame( 'About preview releases', self::xpath_text( $xpath, '//details[@data-ran-booster-popover]/summary' ) );
				self::assertStringContainsString( 'alpha, beta and release-candidate builds', self::xpath_text( $xpath, '//*[@data-ran-booster-popover-content]' ) );
			}
		}

		$disabled_managed = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_settings(
				new PackageProjection( 'release_asset', 'plugin' ),
				ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable' ),
				'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
				'stable',
				array()
			)
		);
		$disabled_xpath   = self::dom_xpath( $disabled_managed );
		self::assert_xpath_count( 1, $disabled_xpath, '//fieldset[@disabled and contains(@class,"ran-booster-release-track-control")]//input[@id="ran-booster-release-channel" and @aria-describedby="ran-booster-release-track-description"]' );
		self::assert_xpath_count( 0, $disabled_xpath, '//fieldset[@disabled]//details[@data-ran-booster-popover]' );
		self::assert_xpath_count( 1, $disabled_xpath, '//fieldset[@disabled]/following-sibling::div[contains(@class,"ran-booster-popover-anchor")]/p[@id="ran-booster-release-track-description"]' );
		self::assert_xpath_count( 1, $disabled_xpath, '//fieldset[@disabled]/following-sibling::div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]' );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function literal_entity_round_trip_cases(): iterable {
		yield 'named and numeric entities' => array(
			'my-plugin/a&amp;b.php',
			'repo&#65;id',
			'artifact&amp;id',
			'release/a&amp;b&#65;',
		);
		yield 'quotes, angle brackets, and mixed entities' => array(
			"my-plugin/a'\"<1>&amp;&#65;.php",
			'rel&quot;&#65;&amp;1',
			'art<zip>&amp;&#66;',
			'branch/x&amp;y&#67;',
		);
	}

	#[DataProvider( 'literal_entity_round_trip_cases' )]
	public function test_hidden_inputs_preserve_literal_html_entities_under_wordpress_faithful_esc_attr(
		string $identifier,
		string $release_identity,
		string $artifact_identity,
		string $branch_name
	): void {
		$repo_root = dirname( __DIR__, 2 );
		$probe     = <<<'PHP'
declare(strict_types=1);
namespace RAN\Admin\ReleaseManagement {
	function esc_attr( mixed $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false ); }
	function esc_html( mixed $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); }
	function esc_url( mixed $v ): string { return esc_html( $v ); }
	function __( string $t, string $d = 'default' ): string { unset( $d ); return $t; }
	function _x( string $t, string $c, string $d = 'default' ): string { unset( $c, $d ); return $t; }
	function esc_html__( string $t, string $d = 'default' ): string { unset( $d ); return esc_html( $t ); }
	function esc_html_e( string $t, string $d = 'default' ): void { unset( $d ); echo esc_html( $t ); }
	function esc_attr_e( string $t, string $d = 'default' ): void { unset( $d ); echo esc_attr( $t ); }
	function wp_kses_post( string $c ): string { return $c; }
	function admin_url( string $p = '' ): string { return 'https://example.test/wp-admin/' . ltrim( $p, '/' ); }
	function network_admin_url( string $p = '' ): string { return 'https://example.test/wp-admin/network/' . ltrim( $p, '/' ); }
	function is_multisite(): bool { return false; }
	function current_user_can( string $c ): bool { unset( $c ); return true; }
	function add_query_arg( array|string $k, mixed $v = null, ?string $u = null ): string {
		$args = is_array( $k ) ? $k : array( $k => $v );
		$url  = is_array( $k ) ? ( is_string( $v ) ? $v : ( $u ?? '' ) ) : ( $u ?? '' );
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurldecode( http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) );
	}
	function disabled( mixed $a, mixed $b = true, bool $d = true ): string { $r = (string) $a === (string) $b ? ' disabled="disabled"' : ''; if ( $d ) { echo $r; } return $r; }
	function checked( mixed $a, mixed $b = true, bool $d = true ): string { $r = (string) $a === (string) $b ? ' checked="checked"' : ''; if ( $d ) { echo $r; } return $r; }
	function do_action( string $h, mixed ...$a ): void { unset( $h, $a ); }
	function apply_filters( string $h, mixed $v, mixed ...$a ): mixed { unset( $h, $a ); return $v; }
	function wp_json_encode( mixed $v ): string|false { return json_encode( $v ); }
	function wp_date( string $f, ?int $t = null ): string { return gmdate( $f, $t ?? time() ); }
	function get_option( string $o, mixed $f = false ): mixed { return match ( $o ) { 'date_format' => 'Y-m-d', 'time_format' => 'H:i', default => $f }; }
}
namespace {
	[$_, $repo_root, $identifier, $release_identity, $artifact_identity, $branch_name] = $argv;
	require_once $repo_root . '/vendor/autoload.php';
	require_once $repo_root . '/tests/Support/PackageSourceGateWordPressFunctions.php';
	require_once $repo_root . '/tests/Support/WordPressTestStubs.php';
	$make_projection = static fn ( string $s ): \RAN\Admin\PackageDisplayProjection => new class( $s, $identifier ) implements \RAN\Admin\PackageDisplayProjection {
		public function __construct( private string $s, private string $id ) {}
		public function type(): string { return 'plugin'; }
		public function identifier(): string { return $this->id; }
		public function display_name(): string { return 'Example Plugin'; }
		public function source(): string { return $this->s; }
		public function source_revision(): int { return 3; }
		public function settings_url(): string { return 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=' . rawurlencode( $this->id ); }
		public function provider_code(): string { return 'gh'; }
		public function branch(): string { return 'main'; }
		public function subdirectory(): string { return ''; }
		public function deployment_policy(): string { return 'manual'; }
	};
	$make_status = static fn ( string $s ): \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus => new \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus(
		'plugin', $identifier, $s, 3, '101', 'manual',
		new \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility( \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/example/example', 'example-plugin' ),
		new \RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight( \RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight::READY, 'example-plugin', '1.1.0', 'https://github.com/example/example/releases/tag/v1.1.0' ),
		'example-plugin', '1.0.0', '1.1.0', false, '2026-07-24T20:00:00+00:00', '', '', 'stable'
	);
	$display = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();
	$render  = static function ( string $source, array $nonces, array $extra ) use ( $display, $make_projection, $make_status ): string {
		$pkg = $make_projection( $source );
		ob_start();
		$display->render_settings( $pkg, $make_status( $source ), $pkg->settings_url(), 'stable', $nonces, ...$extra );
		return (string) ob_get_clean();
	};
	echo json_encode(
		array(
			'esc_attr_identifier' => \RAN\Admin\ReleaseManagement\esc_attr( $identifier ),
			'esc_attr_release_id' => \RAN\Admin\ReleaseManagement\esc_attr( $release_identity ),
			'switch_html'         => $render(
				'branch',
				array( 'enable' => 'nonce-enable' ),
				array(
					'switch_confirmation' => array(
						'relationship' => 'newer', 'channel' => 'stable', 'installed_version' => '1.0.0', 'release_version' => '1.1.0',
						'release_identity' => $release_identity, 'release_tag' => 'v1.1.0&amp;rc1', 'artifact_identity' => $artifact_identity,
						'artifact_sha256' => str_repeat( 'a', 64 ), 'confirmed_release_nonce' => 'nonce&#65;switch', 'fallback_message' => '',
					),
				)
			),
			'return_html'         => $render(
				'release_asset',
				array( 'return_to_branch' => 'nonce-return', 'return_preflight' => 'nonce-return-preflight' ),
				array(
					'return_confirmation' => array(
						'branch' => $branch_name, 'commit' => str_repeat( 'b', 40 ), 'short_commit' => 'bbbbbbb', 'branch_version' => '1.2.0',
						'installed_version' => '1.0.0', 'relationship' => 'newer', 'version_relationship' => 'newer', 'is_older' => false,
						'return_nonce' => 'nonce-return', 'confirmed_return_nonce' => 'nonce&#65;return',
					),
				)
			),
		),
		JSON_THROW_ON_ERROR
	);
}
PHP;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful esc_attr() (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $probe, '--', $repo_root, $identifier, $release_identity, $artifact_identity, $branch_name ),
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
		self::assertStringContainsString( '&amp;', (string) $result['esc_attr_identifier'] );
		self::assertStringNotContainsString( '&amp;amp;', (string) $result['esc_attr_identifier'] );
		self::assertStringContainsString( '&#65;', (string) $result['esc_attr_release_id'] );
		self::assertStringNotContainsString( '&amp;#65;', (string) $result['esc_attr_release_id'] );
		self::assertIsString( $result['switch_html'] );
		self::assertIsString( $result['return_html'] );

		$switch_xpath = self::dom_xpath( $result['switch_html'] );
		foreach ( array(
			'expected_identifier'        => $identifier,
			'confirmed_release_identity' => $release_identity,
			'artifact_identity'          => $artifact_identity,
			'confirmed_release_tag'      => 'v1.1.0&amp;rc1',
			'confirmed_release_nonce'    => 'nonce&#65;switch',
		) as $name => $expected ) {
			$this->assert_hidden_input_round_trips( $result['switch_html'], $switch_xpath, $name, $expected );
		}

		$return_xpath = self::dom_xpath( $result['return_html'] );
		foreach ( array(
			'expected_identifier'    => $identifier,
			'confirmed_branch'       => $branch_name,
			'confirmed_return_nonce' => 'nonce&#65;return',
		) as $name => $expected ) {
			$this->assert_hidden_input_round_trips( $result['return_html'], $return_xpath, $name, $expected );
		}
	}

	private function assert_hidden_input_round_trips( string $html, DOMXPath $xpath, string $name, string $expected ): void {
		$nodes = $xpath->query( '//input[@type="hidden" and @name="' . $name . '"]' );
		self::assertNotFalse( $nodes );
		self::assertGreaterThan( 0, $nodes->length, 'Expected hidden input ' . $name );
		foreach ( $nodes as $node ) {
			self::assertInstanceOf( DOMElement::class, $node );
			self::assertSame( $expected, $node->getAttribute( 'value' ) );
		}

		$expected_escaped = htmlspecialchars( $expected, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
		self::assertStringContainsString( '<input type="hidden" name="' . $name . '" value="' . $expected_escaped . '">', $html );
		self::assertStringNotContainsString( '<input type="hidden" name="' . $name . '" value="' . $expected . '">', $html );
	}
}
