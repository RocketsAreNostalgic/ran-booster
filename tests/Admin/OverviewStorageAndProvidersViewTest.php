<?php
/**
 * Bundled GitHub recovery capability gating and storage-badge parity view tests for Overview and Settings.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GitHubSupplierNotice;
use RAN\RepositoryProvider\ProviderRegistry;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OverviewStorageAndProvidersViewTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'] );
		parent::tearDown();
	}

	public function test_providers_card_shows_bundled_github_recovery_with_isolated_capability_links(): void {
		$base = array(
			'view'               => 'dashboard',
			'plugins_url'        => '/p',
			'themes_url'         => '/t',
			'activity_url'       => '/a',
			'provider_summaries' => array(),
		);
		self::assertStringContainsString(
			'No provider settings are currently <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">available</a>.',
			$this->render_overview( array(), $base )
		);
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertStringContainsString( 'No provider settings are currently available.', $this->render_overview( array(), $base ) );

		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $registry, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $registry, true );
		$notice = new GitHubSupplierNotice( $registry );
		self::assertNotNull( $notice->sentence() );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$full                                     = $this->render_overview( array(), $base );
		self::assertStringContainsString( 'plugins.php?s=RAN%20Booster">Plugins</a>', $full );
		self::assertStringNotContainsString( 'panel=support-report', $full );
		self::assertStringNotContainsString( 'No provider settings are currently', $full );

		// Grant manage_options while denying activate_plugins.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$no_activate                              = $this->render_overview( array(), $base );
		self::assertStringNotContainsString( 'plugins.php?s=RAN%20Booster', $no_activate );
		self::assertStringContainsString( 'in Plugins, or run', $no_activate );

		// Grant activate_plugins while denying manage_options.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => true,
		);
		$no_manage                                = $this->render_overview( array(), $base );
		self::assertStringContainsString( 'plugins.php?s=RAN%20Booster">Plugins</a>', $no_manage );
		self::assertStringNotContainsString( 'panel=installation', $no_manage );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$unadmitted                               = $this->render_overview(
			null,
			array_replace(
				$base,
				array(
					'provider_summaries' => array(
						array(
							'code'        => 'gh',
							'label'       => 'GitHub',
							'url'         => '/gh',
							'admitted'    => false,
							'message'     => $notice->sentence(),
							'source_kind' => null,
							'source_name' => null,
						),
					),
				)
			)
		);
		$dom                                      = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $unadmitted );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $dom );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"]//p[contains(@class,"ran-booster-overview-attention__system")]/a[@href="/gh" and normalize-space(.)="GitHub"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"]//p[contains(@class,"ran-booster-overview-attention__system")]//a[contains(@href,"plugins.php?s=RAN%20Booster")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[contains(@class,"ran-booster-overview-provider-origin") and contains(normalize-space(.),"Unavailable")])' ) );
		self::assertStringNotContainsString( 'Provider source unknown', $unadmitted );
	}

	/** @return array<string, array{string, string, string}> */
	public static function storage_badge_cases(): array {
		return array(
			'path_configured'         => array( 'path_configured', 'Path configured', 'none' ),
			'storage_healthy'         => array( 'storage_healthy', 'Healthy', 'stable' ),
			'storage_needs_attention' => array( 'storage_needs_attention', 'Storage needs attention', 'medium' ),
			'setup_available'         => array( 'setup_available', 'Setup available', 'none' ),
			'manual_required'         => array( 'manual_required', 'Needs attention', 'medium' ),
			'unsupported'             => array( 'unsupported', 'Unavailable', 'high' ),
			'pending_verification'    => array( 'pending_verification', 'Verification pending', 'informational' ),
			'unrecognized'            => array( 'unrecognized', 'Status unknown', 'none' ),
		);
	}

	#[DataProvider( 'storage_badge_cases' )]
	public function test_storage_badge_projects_each_status_on_overview_and_settings( string $status, string $expected_label, string $expected_intent ): void {
		$overview_html                        = $this->render_overview(
			null,
			array(
				'view'            => 'dashboard',
				'plugins_url'     => '/p',
				'themes_url'      => '/t',
				'activity_url'    => '/a',
				'storage_summary' => array( 'status' => $status ),
			)
		);
		$secrets_storage                      = array(
			'status'              => $status,
			'reason_code'         => $status,
			'message'             => 'Status.',
			'candidate_path'      => '/private/canary/ran-booster-store.json',
			'path_source'         => 'automatic',
			'can_provision'       => false,
			'action_url'          => '/admin',
			'manual_preflight'    => null,
			'directory_commands'  => array(),
			'config_alternatives' => null,
		);
		$credential_storage_documentation_url = 'https://example.test/docs#ran-booster-credential-storage';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		$settings_html = (string) ob_get_clean();

		foreach ( array(
			'overview' => $overview_html,
			'settings' => $settings_html,
		) as $surface => $html ) {
			$document = new \DOMDocument();
			$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );
			$hosts = $xpath->query( '//span[@data-ran-booster-storage-status]' );
			self::assertInstanceOf( \DOMNodeList::class, $hosts, $surface );
			self::assertCount( 1, $hosts, $surface );
			$host = $hosts->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $host, $surface );
			self::assertSame( $expected_label, $xpath->evaluate( 'string(.)', $host ), $surface );
			self::assertSame( $expected_intent, $host->getAttribute( 'data-ran-booster-badge-intent' ), $surface );
		}
	}

	/**
	 * @param list<array{label: string, url: string}>|null $provider_links
	 * @param array<string, mixed>                         $extra
	 */
	private function render_overview( ?array $provider_links, array $extra ): string {
		$onboarding = array_merge(
			array(
				'provider_links'      => $provider_links ?? array(
					array(
						'label' => 'GitHub',
						'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					),
				),
				'install_plugin_url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
				'install_theme_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create',
				'portability_url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability',
				'documentation_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
				'troubleshooting_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
			),
			$extra
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		return (string) ob_get_clean();
	}
}
