<?php
/**
 * Focused view tests for connected-package name disambiguation in credential
 * confirmation lists (enhanced modal template and native no-JS confirmation).
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMElement;
use DOMXPath;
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

final class ProviderCredentialDeleteViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_matching_plugin_and_theme_display_names_are_disambiguated_in_both_enhanced_and_native_confirmations(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'demo-plugin/demo-plugin.php',
				'display_name' => 'Demo Package',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=demo-plugin%2Fdemo-plugin.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'demo-theme',
				'display_name' => 'Demo Package',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=demo-theme',
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'other/other.php',
				'display_name' => 'Unique Plugin',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=other%2Fother.php',
			),
		);

		$expected = array(
			array(
				'tag'  => 'a',
				'text' => 'Demo Package (Plugin: demo-plugin/demo-plugin.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=demo-plugin%2Fdemo-plugin.php',
			),
			array(
				'tag'  => 'a',
				'text' => 'Demo Package (Theme: demo-theme)',
				'href' => 'admin.php?page=ran-booster-themes&package=demo-theme',
			),
			array(
				'tag'  => 'a',
				'text' => 'Unique Plugin',
				'href' => 'admin.php?page=ran-booster-plugins&package=other%2Fother.php',
			),
		);

		$enhanced_list_html = $this->render_enhanced_usage_list( $packages );
		$native_html        = $this->render_native_confirm( $packages );

		self::assertSame( $expected, $this->extract_package_items( $enhanced_list_html ) );
		self::assertSame( $expected, $this->extract_package_items( $native_html ) );
		self::assertStringNotContainsString( 'Plugin: other/other.php', $enhanced_list_html );
		self::assertStringNotContainsString( 'Plugin: other/other.php', $native_html );
	}

	public function test_case_and_whitespace_equivalent_and_same_type_duplicate_names_are_disambiguated(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'acme-one/acme.php',
				'display_name' => '  Acme   Suite  ',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme-one%2Facme.php',
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'acme-two/acme.php',
				'display_name' => 'acme suite',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme-two%2Facme.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'cafe-theme',
				'display_name' => 'Café',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=cafe-theme',
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'cafe/cafe.php',
				'display_name' => 'CAFÉ',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=cafe%2Fcafe.php',
			),
		);

		$expected = array(
			array(
				'tag'  => 'a',
				'text' => 'Acme   Suite (Plugin: acme-one/acme.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=acme-one%2Facme.php',
			),
			array(
				'tag'  => 'a',
				'text' => 'acme suite (Plugin: acme-two/acme.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=acme-two%2Facme.php',
			),
			array(
				'tag'  => 'a',
				'text' => 'Café (Theme: cafe-theme)',
				'href' => 'admin.php?page=ran-booster-themes&package=cafe-theme',
			),
			array(
				'tag'  => 'a',
				'text' => 'CAFÉ (Plugin: cafe/cafe.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=cafe%2Fcafe.php',
			),
		);

		self::assertSame( $expected, $this->extract_package_items( $this->render_enhanced_usage_list( $packages ) ) );
		self::assertSame( $expected, $this->extract_package_items( $this->render_native_confirm( $packages ) ) );
	}

	public function test_unavailable_and_not_installed_colliding_items_preserve_disambiguation_and_status(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'shared/shared.php',
				'display_name' => 'Shared Name',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=shared%2Fshared.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'shared-theme',
				'display_name' => 'Shared Name',
				'installed'    => false,
				'edit_url'     => null,
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'shared-locked/locked.php',
				'display_name' => 'Shared Name',
				'installed'    => true,
				'edit_url'     => null,
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'alpha/alpha.php',
				'display_name' => 'missing-theme',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=alpha%2Falpha.php',
			),
			array(
				'type'       => 'theme',
				'identifier' => 'missing-theme',
				'installed'  => false,
				'edit_url'   => null,
			),
		);

		$expected = array(
			array(
				'tag'  => 'a',
				'text' => 'Shared Name (Plugin: shared/shared.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=shared%2Fshared.php',
			),
			array(
				'tag'  => 'span',
				'text' => 'Shared Name (Theme: shared-theme) (not installed)',
				'href' => null,
			),
			array(
				'tag'  => 'span',
				'text' => 'Shared Name (Plugin: shared-locked/locked.php)',
				'href' => null,
			),
			array(
				'tag'  => 'a',
				'text' => 'missing-theme (Plugin: alpha/alpha.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=alpha%2Falpha.php',
			),
			array(
				'tag'  => 'span',
				'text' => 'missing-theme (Theme: missing-theme) (not installed)',
				'href' => null,
			),
		);

		self::assertSame( $expected, $this->extract_package_items( $this->render_enhanced_usage_list( $packages ) ) );
		self::assertSame( $expected, $this->extract_package_items( $this->render_native_confirm( $packages ) ) );
	}

	public function test_distinct_package_names_remain_clean_without_type_or_identifier_suffix(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'alpha/alpha.php',
				'display_name' => 'Alpha Plugin',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=alpha%2Falpha.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'beta-theme',
				'display_name' => 'Beta Theme',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=beta-theme',
			),
			array(
				'type'       => 'theme',
				'identifier' => 'gamma-theme',
				'installed'  => false,
				'edit_url'   => null,
			),
		);

		$expected = array(
			array(
				'tag'  => 'a',
				'text' => 'Alpha Plugin',
				'href' => 'admin.php?page=ran-booster-plugins&package=alpha%2Falpha.php',
			),
			array(
				'tag'  => 'a',
				'text' => 'Beta Theme',
				'href' => 'admin.php?page=ran-booster-themes&package=beta-theme',
			),
			array(
				'tag'  => 'span',
				'text' => 'gamma-theme (not installed)',
				'href' => null,
			),
		);

		self::assertSame( $expected, $this->extract_package_items( $this->render_enhanced_usage_list( $packages ) ) );
		self::assertSame( $expected, $this->extract_package_items( $this->render_native_confirm( $packages ) ) );
	}

	public function test_html_special_characters_in_colliding_names_and_identifiers_are_escaped_once(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'acme&co/pro.php',
				'display_name' => 'Acme & <Pro>',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme%26co%2Fpro.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'acme&co-theme',
				'display_name' => 'Acme & <Pro>',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=acme%26co-theme',
			),
		);

		$enhanced_list_html = $this->render_enhanced_usage_list( $packages );
		$native_html        = $this->render_native_confirm( $packages );

		foreach ( array( $enhanced_list_html, $native_html ) as $html ) {
			self::assertStringNotContainsString( '<Pro>', $html );
			self::assertStringNotContainsString( '&amp;amp;', $html );
			self::assertSame(
				array(
					array(
						'tag'  => 'a',
						'text' => 'Acme & <Pro> (Plugin: acme&co/pro.php)',
						'href' => 'admin.php?page=ran-booster-plugins&package=acme%26co%2Fpro.php',
					),
					array(
						'tag'  => 'a',
						'text' => 'Acme & <Pro> (Theme: acme&co-theme)',
						'href' => 'admin.php?page=ran-booster-themes&package=acme%26co-theme',
					),
				),
				$this->extract_package_items( $html )
			);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_view_native_confirm_step_disambiguates_colliding_names_end_to_end(): void {
		$_GET = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'profile_one',
		);

		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'demo-plugin/demo-plugin.php',
				'display_name' => 'Demo Package',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=demo-plugin%2Fdemo-plugin.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'demo-theme',
				'display_name' => 'Demo Package',
				'installed'    => false,
				'edit_url'     => null,
			),
		);

		$html = $this->render_provider_credentials_view( $packages );

		self::assertStringContainsString( 'data-ran-booster-confirm-action="delete-credential"', $html );
		self::assertSame(
			array(
				array(
					'tag'  => 'a',
					'text' => 'Demo Package (Plugin: demo-plugin/demo-plugin.php)',
					'href' => 'admin.php?page=ran-booster-plugins&package=demo-plugin%2Fdemo-plugin.php',
				),
				array(
					'tag'  => 'span',
					'text' => 'Demo Package (Theme: demo-theme) (not installed)',
					'href' => null,
				),
			),
			$this->extract_package_items( $html )
		);
	}

	public function test_localized_package_type_labels_are_used_when_disambiguating(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'demo/demo.php',
				'display_name' => 'Demo',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=demo%2Fdemo.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'demo-theme',
				'display_name' => 'Demo',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=demo-theme',
			),
		);

		$localized_labels = array(
			'plugin' => 'Extension',
			'theme'  => 'Thème',
		);

		$expected = array(
			array(
				'tag'  => 'a',
				'text' => 'Demo (Extension: demo/demo.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=demo%2Fdemo.php',
			),
			array(
				'tag'  => 'a',
				'text' => 'Demo (Thème: demo-theme)',
				'href' => 'admin.php?page=ran-booster-themes&package=demo-theme',
			),
		);

		self::assertSame( $expected, $this->extract_package_items( $this->render_enhanced_usage_list( $packages, $localized_labels ) ) );
		self::assertSame( $expected, $this->extract_package_items( $this->render_native_confirm( $packages, $localized_labels ) ) );
	}

	public function test_unicode_whitespace_padded_names_are_trimmed_and_disambiguated(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'nbsp-plugin/nbsp.php',
				'display_name' => "\u{00A0}Demo Package\u{2003}",
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=nbsp-plugin%2Fnbsp.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'nbsp-theme',
				'display_name' => 'Demo Package',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=nbsp-theme',
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'alpha/alpha.php',
				'display_name' => 'blank-theme',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=alpha%2Falpha.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'blank-theme',
				'display_name' => "\u{00A0}\u{2003}",
				'installed'    => false,
				'edit_url'     => null,
			),
		);

		$expected = array(
			array(
				'tag'  => 'a',
				'text' => 'Demo Package (Plugin: nbsp-plugin/nbsp.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=nbsp-plugin%2Fnbsp.php',
			),
			array(
				'tag'  => 'a',
				'text' => 'Demo Package (Theme: nbsp-theme)',
				'href' => 'admin.php?page=ran-booster-themes&package=nbsp-theme',
			),
			array(
				'tag'  => 'a',
				'text' => 'blank-theme (Plugin: alpha/alpha.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=alpha%2Falpha.php',
			),
			array(
				'tag'  => 'span',
				'text' => 'blank-theme (Theme: blank-theme) (not installed)',
				'href' => null,
			),
		);

		self::assertSame( $expected, $this->extract_package_items( $this->render_enhanced_usage_list( $packages ) ) );
		self::assertSame( $expected, $this->extract_package_items( $this->render_native_confirm( $packages ) ) );
	}

	public function test_entity_equivalent_and_composed_decomposed_names_are_disambiguated_under_wordpress_esc_html(): void {
		$packages = array(
			array(
				'type'         => 'plugin',
				'identifier'   => 'acme-plugin/acme.php',
				'display_name' => 'Acme & Co',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme-plugin%2Facme.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'acme-theme',
				'display_name' => 'Acme &amp; Co',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=acme-theme',
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'cafe-plugin/cafe.php',
				'display_name' => "Caf\u{00E9}",
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=cafe-plugin%2Fcafe.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'cafe-theme',
				'display_name' => "Cafe\u{0301}",
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=cafe-theme',
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'nbsp-plugin/nbsp.php',
				'display_name' => "\u{00A0}Unicode Space\u{2003}",
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=nbsp-plugin%2Fnbsp.php',
			),
			array(
				'type'         => 'theme',
				'identifier'   => 'nbsp-theme',
				'display_name' => 'Unicode&nbsp;Space',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-themes&package=nbsp-theme',
			),
			array(
				'type'         => 'plugin',
				'identifier'   => 'unique/unique.php',
				'display_name' => 'Unique &amp; Safe',
				'installed'    => true,
				'edit_url'     => 'admin.php?page=ran-booster-plugins&package=unique%2Funique.php',
			),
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

require_once $repo_root . '/tests/Support/WordPressTestStubs.php';

$presenter = new \RAN\Admin\ProviderSettingsPresenter(
	new \RAN\RepositoryProvider\ProviderRegistry(),
	new \RAN\Secrets\SecretsFile(),
	new \RAN\Storage\CredentialUsageReader()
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
	$presenter->build_profile_list_projection( $data ),
	( new \RAN\Admin\ProviderRepositoryRowsNormalizer() )->project_page( $data ),
	array(
		'webhook_management'                 => null,
		'status_summary_renderer'            => new \RAN\Admin\Component\AdminStatusSummaryRenderer(),
		'provider_management_table_renderer' => new \RAN\Admin\Component\ProviderManagementTableRenderer(),
		'repository_detail_renderer'         => new \RAN\Admin\Component\RepositoryDetailRenderer(),
		'repository_table_renderer'          => new \RAN\Admin\Component\RepositoryTableRenderer(),
	)
);

$enhanced_html = ( static function ( array $locals ) use ( $repo_root ): string {
	extract( $locals );
	ob_start();
	require $repo_root . '/views/provider.php';

	return (string) ob_get_clean();
} )( $view_data );

$native_html = ( static function () use ( $repo_root, $packages ): string {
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
	$package_type_labels  = array(
		'plugin' => 'Plugin',
		'theme'  => 'Theme',
	);
	$is_repository_detail = false;
	$provider_is_card     = true;

	ob_start();
	require $repo_root . '/views/provider/confirm-action.php';

	return (string) ob_get_clean();
} )();

echo json_encode(
	array(
		'esc_html_sample' => esc_html( 'Acme &amp; Co' ),
		'enhanced'        => $enhanced_html,
		'native'          => $native_html,
	),
	JSON_THROW_ON_ERROR
);
PHP;

		$encoded_packages = wp_json_encode( $packages );
		self::assertIsString( $encoded_packages );
		$result = $this->run_probe(
			$probe,
			array(
				dirname( __DIR__, 2 ),
				$encoded_packages,
			)
		);

		self::assertSame( 'Acme &amp; Co', $result['esc_html_sample'] );

		$enhanced_html = (string) ( $result['enhanced'] ?? '' );
		$native_html   = (string) ( $result['native'] ?? '' );
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">([\s\S]*?)<\/template>/',
			$enhanced_html
		);
		preg_match( '/<template id="ran-booster-delete-credential-usage-0">([\s\S]*?)<\/template>/', $enhanced_html, $matches );
		$enhanced_list_html = $matches[1] ?? '';

		$expected = array(
			array(
				'tag'  => 'a',
				'text' => 'Acme & Co (Plugin: acme-plugin/acme.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=acme-plugin%2Facme.php',
			),
			array(
				'tag'  => 'a',
				'text' => 'Acme & Co (Theme: acme-theme)',
				'href' => 'admin.php?page=ran-booster-themes&package=acme-theme',
			),
			array(
				'tag'  => 'a',
				'text' => "Caf\u{00E9} (Plugin: cafe-plugin/cafe.php)",
				'href' => 'admin.php?page=ran-booster-plugins&package=cafe-plugin%2Fcafe.php',
			),
			array(
				'tag'  => 'a',
				'text' => "Cafe\u{0301} (Theme: cafe-theme)",
				'href' => 'admin.php?page=ran-booster-themes&package=cafe-theme',
			),
			array(
				'tag'  => 'a',
				'text' => 'Unicode Space (Plugin: nbsp-plugin/nbsp.php)',
				'href' => 'admin.php?page=ran-booster-plugins&package=nbsp-plugin%2Fnbsp.php',
			),
			array(
				'tag'  => 'a',
				'text' => "Unicode\u{00A0}Space (Theme: nbsp-theme)",
				'href' => 'admin.php?page=ran-booster-themes&package=nbsp-theme',
			),
			array(
				'tag'  => 'a',
				'text' => 'Unique & Safe',
				'href' => 'admin.php?page=ran-booster-plugins&package=unique%2Funique.php',
			),
		);

		self::assertSame( $expected, $this->extract_package_items( $enhanced_list_html ) );
		self::assertSame( $expected, $this->extract_package_items( $native_html ) );
		self::assertStringNotContainsString( 'Plugin: unique/unique.php', $enhanced_list_html );
		self::assertStringNotContainsString( 'Plugin: unique/unique.php', $native_html );
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 * @param array<string, string>|null $package_type_labels
	 */
	private function render_enhanced_usage_list( array $packages, ?array $package_type_labels = null ): string {
		$html = $this->render_provider_credentials_view( $packages, $package_type_labels );
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">([\s\S]*?)<\/template>/',
			$html,
			'Enhanced credential confirmation template should render for profile_one.'
		);
		preg_match( '/<template id="ran-booster-delete-credential-usage-0">([\s\S]*?)<\/template>/', $html, $matches );

		return $matches[1] ?? '';
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 * @param array<string, string>|null $package_type_labels
	 */
	private function render_provider_credentials_view( array $packages, ?array $package_type_labels = null ): string {
		$presenter = new ProviderSettingsPresenter(
			new ProviderRegistry(),
			$this->createStub( SecretsFile::class ),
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
			$presenter->build_profile_list_projection( $data ),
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
	 * @param list<array<string, mixed>> $packages
	 * @param array<string, string>|null $package_type_labels
	 */
	private function render_native_confirm( array $packages, ?array $package_type_labels = null ): string {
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

	/**
	 * @return list<array{tag: string, text: string, href: ?string}>
	 */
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
}
