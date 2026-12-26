<?php
/**
 * Focused view tests for connected-package name disambiguation in credential
 * confirmation lists (enhanced modal template and native no-JS confirmation).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for enhanced modal template and native confirm connected-package disambiguation. */
final class ProviderCredentialDeleteViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	/**
	 * @param list<array<string, mixed>>                                $packages
	 * @param list<array{tag: string, text: string, href: ?string}>     $expected
	 * @param array<string, string>|null                                $localized_labels
	 * @param list<string>                                              $forbidden
	 */
	#[DataProvider( 'disambiguation_cases' )]
	public function test_disambiguates_connected_packages_in_both_enhanced_and_native_confirmations(
		array $packages,
		array $expected,
		?array $localized_labels = null,
		array $forbidden = array()
	): void {
		$enhanced_list_html = $this->render_enhanced_usage_list( $packages, $localized_labels );
		$native_html        = self::render_native_confirm( $packages, $localized_labels );

		foreach ( array( $enhanced_list_html, $native_html ) as $html ) {
			self::assertSame( $expected, $this->extract_package_items( $html ) );
			foreach ( $forbidden as $disallowed ) {
				self::assertStringNotContainsString( $disallowed, $html );
			}
		}
	}

	/**
	 * @return iterable<string, array{
	 *     0: list<array<string, mixed>>,
	 *     1: list<array{tag: string, text: string, href: ?string}>,
	 *     2?: ?array<string, string>,
	 *     3?: list<string>
	 * }>
	 */
	public static function disambiguation_cases(): iterable {
		yield 'matching plugin and theme display names' => array(
			array(
				self::pkg( 'plugin', 'demo-plugin/demo-plugin.php', 'Demo Package' ),
				self::pkg( 'theme', 'demo-theme', 'Demo Package' ),
				self::pkg( 'plugin', 'other/other.php', 'Unique Plugin' ),
			),
			array(
				self::item( 'Demo Package (Plugin: demo-plugin/demo-plugin.php)', 'plugin', 'demo-plugin/demo-plugin.php' ),
				self::item( 'Demo Package (Theme: demo-theme)', 'theme', 'demo-theme' ),
				self::item( 'Unique Plugin', 'plugin', 'other/other.php' ),
			),
			null,
			array( 'Plugin: other/other.php' ),
		);

		yield 'case, whitespace, and accented duplicates' => array(
			array(
				self::pkg( 'plugin', 'acme-one/acme.php', '  Acme   Suite  ' ),
				self::pkg( 'plugin', 'acme-two/acme.php', 'acme suite' ),
				self::pkg( 'theme', 'cafe-theme', 'Café' ),
				self::pkg( 'plugin', 'cafe/cafe.php', 'CAFÉ' ),
			),
			array(
				self::item( 'Acme   Suite (Plugin: acme-one/acme.php)', 'plugin', 'acme-one/acme.php' ),
				self::item( 'acme suite (Plugin: acme-two/acme.php)', 'plugin', 'acme-two/acme.php' ),
				self::item( 'Café (Theme: cafe-theme)', 'theme', 'cafe-theme' ),
				self::item( 'CAFÉ (Plugin: cafe/cafe.php)', 'plugin', 'cafe/cafe.php' ),
			),
		);

		yield 'unavailable, not-installed, and missing display_name collisions' => array(
			array(
				self::pkg( 'plugin', 'shared/shared.php', 'Shared Name' ),
				self::pkg( 'theme', 'shared-theme', 'Shared Name', false, null ),
				self::pkg( 'plugin', 'shared-locked/locked.php', 'Shared Name', true, null ),
				self::pkg( 'plugin', 'alpha/alpha.php', 'missing-theme' ),
				self::pkg( 'theme', 'missing-theme', null, false, null ),
			),
			array(
				self::item( 'Shared Name (Plugin: shared/shared.php)', 'plugin', 'shared/shared.php' ),
				self::span_item( 'Shared Name (Theme: shared-theme) (not installed)' ),
				self::span_item( 'Shared Name (Plugin: shared-locked/locked.php)' ),
				self::item( 'missing-theme (Plugin: alpha/alpha.php)', 'plugin', 'alpha/alpha.php' ),
				self::span_item( 'missing-theme (Theme: missing-theme) (not installed)' ),
			),
		);

		yield 'distinct package names stay clean without suffix' => array(
			array(
				self::pkg( 'plugin', 'alpha/alpha.php', 'Alpha Plugin' ),
				self::pkg( 'theme', 'beta-theme', 'Beta Theme' ),
				self::pkg( 'theme', 'gamma-theme', null, false, null ),
			),
			array(
				self::item( 'Alpha Plugin', 'plugin', 'alpha/alpha.php' ),
				self::item( 'Beta Theme', 'theme', 'beta-theme' ),
				self::span_item( 'gamma-theme (not installed)' ),
			),
		);

		yield 'html special characters are escaped once' => array(
			array(
				self::pkg( 'plugin', 'acme&co/pro.php', 'Acme & <Pro>' ),
				self::pkg( 'theme', 'acme&co-theme', 'Acme & <Pro>' ),
			),
			array(
				self::item( 'Acme & <Pro> (Plugin: acme&co/pro.php)', 'plugin', 'acme&co/pro.php' ),
				self::item( 'Acme & <Pro> (Theme: acme&co-theme)', 'theme', 'acme&co-theme' ),
			),
			null,
			array( '<Pro>', '&amp;amp;' ),
		);

		yield 'localized package type labels are used when disambiguating' => array(
			array(
				self::pkg( 'plugin', 'demo/demo.php', 'Demo' ),
				self::pkg( 'theme', 'demo-theme', 'Demo' ),
			),
			array(
				self::item( 'Demo (Extension: demo/demo.php)', 'plugin', 'demo/demo.php' ),
				self::item( 'Demo (Thème: demo-theme)', 'theme', 'demo-theme' ),
			),
			array(
				'plugin' => 'Extension',
				'theme'  => 'Thème',
			),
		);

		yield 'unicode whitespace-padded names are trimmed and disambiguated' => array(
			array(
				self::pkg( 'plugin', 'nbsp-plugin/nbsp.php', "\u{00A0}Demo Package\u{2003}" ),
				self::pkg( 'theme', 'nbsp-theme', 'Demo Package' ),
				self::pkg( 'plugin', 'alpha/alpha.php', 'blank-theme' ),
				self::pkg( 'theme', 'blank-theme', "\u{00A0}\u{2003}", false, null ),
			),
			array(
				self::item( 'Demo Package (Plugin: nbsp-plugin/nbsp.php)', 'plugin', 'nbsp-plugin/nbsp.php' ),
				self::item( 'Demo Package (Theme: nbsp-theme)', 'theme', 'nbsp-theme' ),
				self::item( 'blank-theme (Plugin: alpha/alpha.php)', 'plugin', 'alpha/alpha.php' ),
				self::span_item( 'blank-theme (Theme: blank-theme) (not installed)' ),
			),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_view_native_confirm_step_disambiguates_colliding_names_end_to_end(): void {
		$_GET = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'profile_one',
		);

		$packages = array(
			self::pkg( 'plugin', 'demo-plugin/demo-plugin.php', 'Demo Package' ),
			self::pkg( 'theme', 'demo-theme', 'Demo Package', false, null ),
		);

		$html = self::render_provider_credentials_view( $packages );

		self::assertStringContainsString( 'data-ran-booster-confirm-action="delete-credential"', $html );
		self::assertSame(
			array(
				self::item( 'Demo Package (Plugin: demo-plugin/demo-plugin.php)', 'plugin', 'demo-plugin/demo-plugin.php' ),
				self::span_item( 'Demo Package (Theme: demo-theme) (not installed)' ),
			),
			$this->extract_package_items( $html )
		);
	}

	public function test_entity_equivalent_and_composed_decomposed_names_are_disambiguated_under_wordpress_esc_html(): void {
		$packages = array(
			self::pkg( 'plugin', 'acme-plugin/acme.php', 'Acme & Co' ),
			self::pkg( 'theme', 'acme-theme', 'Acme &amp; Co' ),
			self::pkg( 'plugin', 'cafe-plugin/cafe.php', "Caf\u{00E9}" ),
			self::pkg( 'theme', 'cafe-theme', "Cafe\u{0301}" ),
			self::pkg( 'plugin', 'nbsp-plugin/nbsp.php', "\u{00A0}Unicode Space\u{2003}" ),
			self::pkg( 'theme', 'nbsp-theme', 'Unicode&nbsp;Space' ),
			self::pkg( 'plugin', 'unique/unique.php', 'Unique &amp; Safe' ),
		);

		$probe = <<<'PHP'
<?php
declare(strict_types=1);

$repo_root = $argv[1];
$packages  = json_decode( $argv[2], true, 16, JSON_THROW_ON_ERROR );

require_once $repo_root . '/vendor/autoload.php';

// Real WordPress esc_html() calls _wp_specialchars(..., ENT_QUOTES, false, false) with double_encode = false.
function esc_html( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
}

// Mirror ext-intl's Normalizer::FORM_C when the local CLI lacks ext-intl so composed/decomposed parity runs everywhere.
if ( ! class_exists( Normalizer::class ) ) {
	final class Normalizer {
		public const FORM_C = 4;

		public static function normalize( string $input, int $form = self::FORM_C ): string|false {
			if ( self::FORM_C !== $form ) {
				return $input;
			}

			return str_replace( array( "e\u{0301}", "E\u{0301}" ), array( "\u{00E9}", "\u{00C9}" ), $input );
		}
	}
}

echo json_encode(
	array(
		'esc_html_sample' => esc_html( 'Acme &amp; Co' ),
		'enhanced'        => \RAN\Tests\Admin\ProviderCredentialDeleteViewTest::render_provider_credentials_view( $packages ),
		'native'          => \RAN\Tests\Admin\ProviderCredentialDeleteViewTest::render_native_confirm( $packages ),
	),
	JSON_THROW_ON_ERROR
);
PHP;

		$encoded_packages = wp_json_encode( $packages );
		self::assertIsString( $encoded_packages );
		$result = $this->run_probe( $probe, array( dirname( __DIR__, 2 ), $encoded_packages ) );

		self::assertSame( 'Acme &amp; Co', $result['esc_html_sample'] );

		$enhanced_list_html = $this->extract_usage_template( (string) ( $result['enhanced'] ?? '' ) );
		$native_html        = (string) ( $result['native'] ?? '' );

		$expected = array(
			self::item( 'Acme & Co (Plugin: acme-plugin/acme.php)', 'plugin', 'acme-plugin/acme.php' ),
			self::item( 'Acme & Co (Theme: acme-theme)', 'theme', 'acme-theme' ),
			self::item( "Caf\u{00E9} (Plugin: cafe-plugin/cafe.php)", 'plugin', 'cafe-plugin/cafe.php' ),
			self::item( "Cafe\u{0301} (Theme: cafe-theme)", 'theme', 'cafe-theme' ),
			self::item( 'Unicode Space (Plugin: nbsp-plugin/nbsp.php)', 'plugin', 'nbsp-plugin/nbsp.php' ),
			self::item( "Unicode\u{00A0}Space (Theme: nbsp-theme)", 'theme', 'nbsp-theme' ),
			self::item( 'Unique & Safe', 'plugin', 'unique/unique.php' ),
		);

		self::assertSame( $expected, $this->extract_package_items( $enhanced_list_html ) );
		self::assertSame( $expected, $this->extract_package_items( $native_html ) );
		self::assertStringNotContainsString( 'Plugin: unique/unique.php', $enhanced_list_html );
		self::assertStringNotContainsString( 'Plugin: unique/unique.php', $native_html );
	}

	/**
	 * Renders the provider credentials view with the supplied usage packages for both in-process tests and isolated esc_html probes.
	 *
	 * @param list<array<string, mixed>> $packages
	 * @param array<string, string>|null $package_type_labels
	 */
	public static function render_provider_credentials_view( array $packages, ?array $package_type_labels = null ): string {
		$presenter = new ProviderSettingsPresenter(
			new ProviderRegistry(),
			new SecretsFile(),
			new CredentialUsageReader()
		);
		$data      = array(
			'provider'                     => array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'owner_label'      => 'Owner',
				'credential_kinds' => array(
					array(
						'code'               => 'token',
						'label'              => 'Token',
						'secret_label'       => 'Token',
						'secret_placeholder' => '',
						'fields'             => array(),
					),
				),
				'webhook_scopes'   => array(),
				'webhook_setup'    => null,
				'capabilities'     => array(
					'credentials' => true,
					'webhooks'    => false,
				),
			),
			'credential_profiles'          => array(
				array(
					'id'                    => 'profile_one',
					'label'                 => 'Profile one',
					'kind'                  => 'token',
					'configuration'         => array(),
					'configured'            => true,
					'source'                => 'file',
					'editable'              => true,
					'public_lookup_default' => false,
					'usage'                 => array(
						'available' => true,
						'total'     => count( $packages ),
						'packages'  => $packages,
					),
				),
			),
			'webhook_profiles'             => array(),
			'managed_webhook_repositories' => array(),
			'provider_repositories'        => array(),
			'public_lookup_profile'        => null,
			'secrets_storage_unavailable'  => false,
			'storage_setup_on_save'        => false,
			'webhook_assistance_readiness' => null,
			'provider_view'                => 'credentials',
			'provider_list_state'          => array(
				'search'   => '',
				'kind'     => '',
				'scope'    => '',
				'status'   => '',
				'orderby'  => 'name',
				'order'    => 'asc',
				'paged'    => 1,
				'per_page' => 20,
			),
		);

		$view_data = array_merge(
			$data,
			$presenter->profile_list()->project( $data ),
			( new ProviderRepositoryRowsNormalizer() )->project_page( $data ),
			array(
				'webhook_management'                 => null,
				'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
				'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
				'repository_detail_renderer'         => new RepositoryDetailRenderer(),
				'repository_table_renderer'          => new RepositoryTableRenderer(),
			)
		);
		if ( null !== $package_type_labels ) {
			$view_data['package_type_labels'] = $package_type_labels;
		}

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';

		return (string) ob_get_clean();
	}

	/**
	 * Renders the native no-JS delete confirmation view with the supplied usage packages.
	 *
	 * @param list<array<string, mixed>> $packages
	 * @param array<string, string>|null $package_type_labels
	 */
	public static function render_native_confirm( array $packages, ?array $package_type_labels = null ): string {
		$confirm_action       = array(
			'kind'          => 'delete-credential',
			'heading'       => 'Delete Profile one?',
			'descriptions'  => array( 'This credential is used by managed packages.' ),
			'packages'      => $packages,
			'can_confirm'   => true,
			'confirm_label' => 'Delete',
			'cancel_url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			'form_action'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			'nonce_action'  => 'ran-booster-save-secrets',
			'hidden_fields' => array(
				'ran_booster[action]'    => 'delete-access-profile',
				'ran_booster[provider]'  => 'gh',
				'ran_booster[id]'        => 'profile_one',
				'ran_booster[confirmed]' => '1',
			),
		);
		$package_type_labels  = $package_type_labels ?? array(
			'plugin' => 'Plugin',
			'theme'  => 'Theme',
		);
		$is_repository_detail = false;
		$provider_is_card     = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/confirm-action.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 * @param array<string, string>|null $package_type_labels
	 */
	private function render_enhanced_usage_list( array $packages, ?array $package_type_labels = null ): string {
		return $this->extract_usage_template( self::render_provider_credentials_view( $packages, $package_type_labels ) );
	}

	private function extract_usage_template( string $html ): string {
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">([\s\S]*?)<\/template>/',
			$html,
			'Enhanced credential confirmation template should render for profile_one.'
		);
		preg_match( '/<template id="ran-booster-delete-credential-usage-0">([\s\S]*?)<\/template>/', $html, $matches );

		return $matches[1] ?? '';
	}

	/**
	 * @param list<string> $arguments
	 * @return array<string, mixed>
	 */
	private function run_probe( string $probe, array $arguments ): array {
		$repo_root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful esc_html() (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array_merge(
				array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', substr( $probe, strlen( "<?php\n" ) ), '--' ),
				$arguments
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

		$decoded = json_decode( (string) $stdout, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );

		return $decoded;
	}

	/** @return list<array{tag: string, text: string, href: ?string}> */
	private function extract_package_items( string $html ): array {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$xpath = new DOMXPath( $document );
		$nodes = $xpath->query( '//ul[contains(@class, "ran-booster-delete-credential-package-list")]/li/*' );
		$items = array();
		if ( false === $nodes ) {
			return $items;
		}
		foreach ( $nodes as $node ) {
			if ( ! $node instanceof DOMElement ) {
				continue;
			}
			$items[] = array(
				'tag'  => strtolower( (string) $xpath->evaluate( 'local-name(.)', $node ) ),
				'text' => trim( (string) $xpath->evaluate( 'string(.)', $node ) ),
				'href' => $node->hasAttribute( 'href' ) ? $node->getAttribute( 'href' ) : null,
			);
		}

		return $items;
	}

	/** @return array<string, mixed> */
	private static function pkg( string $type, string $identifier, ?string $display_name, bool $installed = true, ?string $edit_url = '' ): array {
		$row = array(
			'type'       => $type,
			'identifier' => $identifier,
			'installed'  => $installed,
			'edit_url'   => '' === $edit_url ? self::edit_url( $type, $identifier ) : $edit_url,
		);
		if ( null !== $display_name ) {
			$row['display_name'] = $display_name;
		}

		return $row;
	}

	private static function edit_url( string $type, string $identifier ): string {
		$page = 'theme' === $type ? 'ran-booster-themes' : 'ran-booster-plugins';

		return 'admin.php?page=' . $page . '&package=' . rawurlencode( $identifier );
	}

	/** @return array{tag: string, text: string, href: ?string} */
	private static function item( string $text, string $type, string $identifier ): array {
		return array(
			'tag'  => 'a',
			'text' => $text,
			'href' => self::edit_url( $type, $identifier ),
		);
	}

	/** @return array{tag: string, text: string, href: ?string} */
	private static function span_item( string $text ): array {
		return array(
			'tag'  => 'span',
			'text' => $text,
			'href' => null,
		);
	}
}
