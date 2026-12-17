<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementFixtures.php';

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;

/**
 * Covers #1620 items #1 and #3 plus hidden-input double-encoding in ReleaseManagementDisplay (#1527).
 */
final class ReleaseDisplaySnagsAndEncodingTest extends TestCase {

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

		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		$unloaded_html = (string) ob_get_clean();

		self::assertCount( 0, $tracking->calls, 'Unloaded page render must not call provider.' );
		$unloaded_xpath = $this->xpath( $unloaded_html );
		$trigger_query  = '//noscript//a[@data-ran-booster-managed-release-no-js-list]';
		self::assertSame( 1.0, $unloaded_xpath->evaluate( 'count(' . $trigger_query . ')' ) );
		self::assertSame( 'List published releases', trim( (string) $unloaded_xpath->evaluate( 'string(' . $trigger_query . ')' ) ) );
		self::assertSame( ButtonClasses::secondary( false, true ), (string) $unloaded_xpath->evaluate( 'string(' . $trigger_query . '/@class)' ) );

		$href = (string) $unloaded_xpath->evaluate( 'string(' . $trigger_query . '/@href)' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test inspects rendered URL components directly.
		$parsed = parse_url( $href );
		self::assertIsArray( $parsed );
		self::assertSame( 'ran-booster-release-track-settings', $parsed['fragment'] ?? null );
		$query_args = array();
		parse_str( (string) ( $parsed['query'] ?? '' ), $query_args );

		$expected_nonce = \RAN\Admin\ReleaseManagement\wp_create_nonce(
			$tracking->nonce_action( 'list_candidates', 'plugin', $status->identifier(), 3, $channel )
		);
		self::assertSame( 'ran-booster-plugins', $query_args['page'] ?? null );
		self::assertSame( 'example/example.php', $query_args['package'] ?? null );
		self::assertSame( 'release_asset', $query_args['source_view'] ?? null );
		self::assertSame( $channel, $query_args['ran_booster_release_list'] ?? null );
		self::assertIsArray( $query_args['_ran_booster_release_list_nonce'] ?? null );
		self::assertSame( $expected_nonce, $query_args['_ran_booster_release_list_nonce'][ $channel ] ?? null );

		// Follow the exact no-JS trigger URL through ReleaseManagementControls.
		$_GET = $query_args;
		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		$loaded_html = (string) ob_get_clean();
		$_GET        = array();

		self::assertCount( 1, $tracking->calls );
		self::assertSame( 'list_candidates', $tracking->calls[0][0] );
		self::assertMatchesRegularExpression( '/<details id="ran-booster-release-track-settings"[^>]* open>/', $loaded_html );

		$loaded_xpath = $this->xpath( $loaded_html );
		self::assertSame( 0.0, $loaded_xpath->evaluate( 'count(//a[@data-ran-booster-managed-release-no-js-list])' ) );
		self::assertSame( 0.0, $loaded_xpath->evaluate( 'count(//*[@data-ran-booster-managed-release-no-js-note])' ) );
		self::assertStringNotContainsString( 'Enable JavaScript to browse and review individual published releases here, or use Check now above.', $loaded_html );
		self::assertSame( 1.0, $loaded_xpath->evaluate( 'count(//noscript/fieldset[@class="ran-booster-release-candidates" and @disabled])' ) );
		self::assertSame( 2.0, $loaded_xpath->evaluate( 'count(//noscript/fieldset[@class="ran-booster-release-candidates" and @disabled]//input[@type="radio" and @name="ran_booster_browse_candidate" and @disabled])' ) );
		self::assertStringContainsString( '1.2.0', $loaded_html );
		self::assertStringContainsString( '1.1.0-beta.1', $loaded_html );
	}

	public function test_noscript_list_trigger_preserves_encoded_package_query_arg_and_omits_when_disabled(): void {
		$identifier = 'my-plugin/a&amp;b.php';
		$package    = $this->custom_projection( 'release_asset', 'plugin', $identifier );
		$status     = ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable' );
		$display    = new ReleaseManagementDisplay();

		ob_start();
		$display->render_settings(
			$package,
			$status,
			$package->settings_url() . '#old-fragment',
			'stable',
			array(
				'list_candidates'   => 'nonce-list-token',
				'inspect_candidate' => 'nonce-inspect-token',
			)
		);
		$enabled_html = (string) ob_get_clean();

		$xpath = $this->xpath( $enabled_html );
		$href  = (string) $xpath->evaluate( 'string(//noscript//a[@data-ran-booster-managed-release-no-js-list]/@href)' );
		self::assertNotSame( '', $href );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test inspects rendered URL components directly.
		$parsed = parse_url( $href );
		self::assertIsArray( $parsed );
		self::assertSame( 'ran-booster-release-track-settings', $parsed['fragment'] ?? null );
		$query_args = array();
		parse_str( (string) ( $parsed['query'] ?? '' ), $query_args );
		self::assertSame( $identifier, $query_args['package'] ?? null );
		self::assertSame( 'stable', $query_args['ran_booster_release_list'] ?? null );
		self::assertSame( 'nonce-list-token', is_array( $query_args['_ran_booster_release_list_nonce'] ?? null ) ? ( $query_args['_ran_booster_release_list_nonce']['stable'] ?? null ) : null );

		// When the managed browser is disabled (missing nonces), no trigger link is rendered.
		ob_start();
		$display->render_settings( $package, $status, $package->settings_url(), 'stable', array() );
		$disabled_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-no-js-list', $disabled_html );
		self::assertStringNotContainsString( 'ran_booster_release_list', $disabled_html );
	}

	public function test_managed_preview_releases_description_explains_autosave_while_custom_descriptions_remain_intact(): void {
		$display = new ReleaseManagementDisplay();

		$managed_package = new PackageProjection( 'release_asset', 'plugin' );
		$managed_status  = ReleaseManagementFixture::status( 'release_asset', 'plugin', channel: 'stable' );
		ob_start();
		$display->render_settings( $managed_package, $managed_status, $managed_package->settings_url(), 'stable', array( 'change_channel' => 'nonce-channel' ) );
		$managed_html = (string) ob_get_clean();

		$managed_xpath = $this->xpath( $managed_html );
		self::assertSame(
			'Adds alpha, beta and release-candidate builds to the releases below and to update offers. Saves when changed. Nothing installs until you choose a release.',
			trim( (string) $managed_xpath->evaluate( 'string(//p[@id="ran-booster-release-track-description"])' ) )
		);

		$branch_package = new PackageProjection( 'branch', 'plugin' );
		$branch_status  = ReleaseManagementFixture::status( 'branch', 'plugin', channel: 'stable' );
		ob_start();
		$display->render_settings( $branch_package, $branch_status, $branch_package->settings_url(), 'stable', array( 'enable' => 'nonce-enable' ) );
		$branch_html = (string) ob_get_clean();

		$branch_xpath = $this->xpath( $branch_html );
		self::assertSame(
			'Adds alpha, beta and release-candidate builds to the release offered here and to update offers.',
			trim( (string) $branch_xpath->evaluate( 'string(//p[@id="ran-booster-release-track-description"])' ) )
		);
		self::assertStringNotContainsString( 'Saves when changed.', $branch_html );

		ob_start();
		$display->render_advanced_source_section( 'create', 'plugin', 'release_asset', null, null, 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create' );
		$create_html = (string) ob_get_clean();

		$create_xpath = $this->xpath( $create_html );
		self::assertSame(
			'Preview also includes alpha, beta and release-candidate builds. Drafts remain excluded.',
			trim( (string) $create_xpath->evaluate( 'string(//p[@id="ran-booster-release-channel-description-plugin"])' ) )
		);
		self::assertStringNotContainsString( 'Saves when changed.', $create_html );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function literal_entity_round_trip_cases(): iterable {
		yield 'named entity in identifier and numeric entity in release/branch confirmation fields' => array(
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
<?php
declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement {
	// Real WordPress esc_attr() calls _wp_specialchars(..., ENT_QUOTES, false, false) with double_encode = false.
	function esc_attr( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
	}

	function esc_html( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
	}

	function esc_url( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
	}

	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}

	function _x( string $text, string $context, string $domain = 'default' ): string {
		unset( $context, $domain );
		return $text;
	}

	function esc_html__( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return esc_html( $text );
	}

	function esc_html_e( string $text, string $domain = 'default' ): void {
		unset( $domain );
		echo esc_html( $text );
	}

	function esc_attr_e( string $text, string $domain = 'default' ): void {
		unset( $domain );
		echo esc_attr( $text );
	}

	function wp_kses_post( string $content ): string {
		return $content;
	}

	function admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}

	function network_admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/network/' . ltrim( $path, '/' );
	}

	function is_multisite(): bool {
		return false;
	}

	function current_user_can( string $capability ): bool {
		unset( $capability );
		return true;
	}

	/** @param array<string, mixed>|string $key */
	function add_query_arg( array|string $key, mixed $value = null, ?string $url = null ): string {
		if ( is_array( $key ) ) {
			$args = $key;
			$url  = is_string( $value ) ? $value : ( $url ?? '' );
		} else {
			$args = array( $key => $value );
			$url  = $url ?? '';
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurldecode( http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) );
	}

	function disabled( mixed $disabled, mixed $current = true, bool $display = true ): string {
		$result = (string) $disabled === (string) $current ? ' disabled="disabled"' : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}

	function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
		$result = (string) $checked === (string) $current ? ' checked="checked"' : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}

	function do_action( string $hook, mixed ...$args ): void {
		unset( $hook, $args );
	}

	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		unset( $hook, $args );
		return $value;
	}

	function wp_json_encode( mixed $value ): string|false {
		return json_encode( $value );
	}

	function wp_date( string $format, ?int $timestamp = null ): string {
		return gmdate( $format, $timestamp ?? time() );
	}

	function get_option( string $option, mixed $fallback = false ): mixed {
		return match ( $option ) {
			'date_format' => 'Y-m-d',
			'time_format' => 'H:i',
			default => $fallback,
		};
	}
}

namespace {
	$repo_root         = $argv[1];
	$identifier        = $argv[2];
	$release_identity  = $argv[3];
	$artifact_identity = $argv[4];
	$branch_name       = $argv[5];

	require_once $repo_root . '/vendor/autoload.php';
	require_once $repo_root . '/tests/Support/PackageSourceGateWordPressFunctions.php';
	require_once $repo_root . '/tests/Support/WordPressTestStubs.php';

	$make_projection = static function ( string $source ) use ( $identifier ): \RAN\Admin\PackageDisplayProjection {
		return new class( $source, $identifier ) implements \RAN\Admin\PackageDisplayProjection {
			public function __construct( private string $source, private string $identifier ) {}
			public function type(): string { return 'plugin'; }
			public function identifier(): string { return $this->identifier; }
			public function display_name(): string { return 'Example Plugin'; }
			public function source(): string { return $this->source; }
			public function source_revision(): int { return 3; }
			public function settings_url(): string {
				return 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=' . rawurlencode( $this->identifier );
			}
			public function provider_code(): string { return 'gh'; }
			public function branch(): string { return 'main'; }
			public function subdirectory(): string { return ''; }
			public function deployment_policy(): string { return 'manual'; }
		};
	};

	$make_status = static function ( string $source ) use ( $identifier ): \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus {
		return new \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus(
			'plugin',
			$identifier,
			$source,
			3,
			'101',
			'manual',
			new \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility(
				\RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility::ELIGIBLE,
				'https://github.com/example/example',
				'example-plugin'
			),
			new \RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight(
				\RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight::READY,
				'example-plugin',
				'1.1.0',
				'https://github.com/example/example/releases/tag/v1.1.0'
			),
			'example-plugin',
			'1.0.0',
			'1.1.0',
			false,
			'2026-07-24T20:00:00+00:00',
			'',
			'',
			'stable'
		);
	};

	$display = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();

	// 1. Branch -> Releases confirmation (covers :1082 hidden loop and :2354 expected_identifier).
	$branch_package = $make_projection( 'branch' );
	$branch_status  = $make_status( 'branch' );
	ob_start();
	$display->render_settings(
		$branch_package,
		$branch_status,
		$branch_package->settings_url(),
		'stable',
		array( 'enable' => 'nonce-enable' ),
		switch_confirmation: array(
			'relationship'            => 'newer',
			'channel'                 => 'stable',
			'installed_version'       => '1.0.0',
			'release_version'         => '1.1.0',
			'release_identity'        => $release_identity,
			'release_tag'             => 'v1.1.0&amp;rc1',
			'artifact_identity'       => $artifact_identity,
			'artifact_sha256'         => str_repeat( 'a', 64 ),
			'confirmed_release_nonce' => 'nonce&#65;switch',
			'fallback_message'        => '',
		)
	);
	$switch_html = (string) ob_get_clean();

	// 2. Releases -> Branch confirmation (covers :1675 hidden loop and :2354 expected_identifier).
	$release_package = $make_projection( 'release_asset' );
	$release_status  = $make_status( 'release_asset' );
	ob_start();
	$display->render_settings(
		$release_package,
		$release_status,
		$release_package->settings_url(),
		'stable',
		array(
			'return_to_branch' => 'nonce-return',
			'return_preflight' => 'nonce-return-preflight',
		),
		return_confirmation: array(
			'branch'                 => $branch_name,
			'commit'                 => str_repeat( 'b', 40 ),
			'short_commit'           => 'bbbbbbb',
			'branch_version'         => '1.2.0',
			'installed_version'      => '1.0.0',
			'relationship'           => 'newer',
			'version_relationship'   => 'newer',
			'is_older'               => false,
			'return_nonce'           => 'nonce-return',
			'confirmed_return_nonce' => 'nonce&#65;return',
		)
	);
	$return_html = (string) ob_get_clean();

	echo json_encode(
		array(
			'esc_attr_identifier' => \RAN\Admin\ReleaseManagement\esc_attr( $identifier ),
			'esc_attr_release_id' => \RAN\Admin\ReleaseManagement\esc_attr( $release_identity ),
			'switch_html'         => $switch_html,
			'return_html'         => $return_html,
		),
		JSON_THROW_ON_ERROR
	);
}
PHP;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful esc_attr() (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array(
				PHP_BINARY,
				'-d',
				'display_errors=stderr',
				'-d',
				'error_reporting=-1',
				'-r',
				substr( $probe, strlen( "<?php\n" ) ),
				'--',
				$repo_root,
				$identifier,
				$release_identity,
				$artifact_identity,
				$branch_name,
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
		self::assertSame( 0, proc_close( $process ), (string) $stderr );

		$result = json_decode( (string) $stdout, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );
		// Confirm the subprocess esc_attr() faithfully models WordPress double_encode = false.
		self::assertStringContainsString( '&amp;', (string) $result['esc_attr_identifier'] );
		self::assertStringNotContainsString( '&amp;amp;', (string) $result['esc_attr_identifier'] );
		self::assertStringContainsString( '&#65;', (string) $result['esc_attr_release_id'] );
		self::assertStringNotContainsString( '&amp;#65;', (string) $result['esc_attr_release_id'] );
		self::assertIsString( $result['switch_html'] );
		self::assertIsString( $result['return_html'] );

		$switch_xpath = $this->xpath( $result['switch_html'] );
		$this->assert_hidden_input_round_trips( $result['switch_html'], $switch_xpath, 'expected_identifier', $identifier );
		$this->assert_hidden_input_round_trips( $result['switch_html'], $switch_xpath, 'confirmed_release_identity', $release_identity );
		$this->assert_hidden_input_round_trips( $result['switch_html'], $switch_xpath, 'artifact_identity', $artifact_identity );
		$this->assert_hidden_input_round_trips( $result['switch_html'], $switch_xpath, 'confirmed_release_tag', 'v1.1.0&amp;rc1' );
		$this->assert_hidden_input_round_trips( $result['switch_html'], $switch_xpath, 'confirmed_release_nonce', 'nonce&#65;switch' );

		$return_xpath = $this->xpath( $result['return_html'] );
		$this->assert_hidden_input_round_trips( $result['return_html'], $return_xpath, 'expected_identifier', $identifier );
		$this->assert_hidden_input_round_trips( $result['return_html'], $return_xpath, 'confirmed_branch', $branch_name );
		$this->assert_hidden_input_round_trips( $result['return_html'], $return_xpath, 'confirmed_return_nonce', 'nonce&#65;return' );
	}

	private function assert_hidden_input_round_trips( string $html, DOMXPath $xpath, string $name, string $expected ): void {
		$nodes = $xpath->query( '//input[@type="hidden" and @name="' . $name . '"]' );
		self::assertNotFalse( $nodes );
		self::assertGreaterThan( 0, $nodes->length, 'Expected hidden input ' . $name );
		foreach ( $nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			self::assertSame( $expected, $node->getAttribute( 'value' ) );
		}

		$expected_escaped = htmlspecialchars( $expected, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
		self::assertStringContainsString( '<input type="hidden" name="' . $name . '" value="' . $expected_escaped . '">', $html );
		self::assertStringNotContainsString( '<input type="hidden" name="' . $name . '" value="' . $expected . '">', $html );
	}

	private function custom_projection( string $source, string $type, string $identifier ): PackageDisplayProjection {
		return new class( $source, $type, $identifier ) implements PackageDisplayProjection {
			public function __construct(
				private string $source_value,
				private string $type_value,
				private string $identifier_value
			) {
			}

			public function type(): string {
				return $this->type_value;
			}

			public function identifier(): string {
				return $this->identifier_value;
			}

			public function display_name(): string {
				return 'Example Plugin';
			}

			public function source(): string {
				return $this->source_value;
			}

			public function source_revision(): int {
				return 3;
			}

			public function settings_url(): string {
				return 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=' . rawurlencode( $this->identifier_value );
			}

			public function provider_code(): string {
				return 'gh';
			}

			public function branch(): string {
				return 'main';
			}

			public function subdirectory(): string {
				return '';
			}

			public function deployment_policy(): string {
				return 'manual';
			}
		};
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
