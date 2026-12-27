<?php
/**
 * Bundled GitHub recovery capability gating and storage-badge parity view tests for Overview and Settings.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GitHubSupplierNotice;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Tests\Support\AssertsMarkupStrings;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class OverviewStorageAndProvidersViewTest extends TestCase {
	use AssertsMarkupStrings;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_providers_card_shows_bundled_github_recovery_with_isolated_capability_links(): void {
		$base = array(
			'view'               => 'dashboard',
			'plugins_url'        => '/p',
			'themes_url'         => '/t',
			'activity_url'       => '/a',
			'provider_summaries' => array(),
		);
		unset( $GLOBALS['ran_booster_test_capabilities'] );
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

		foreach ( array(
			'manage and activate'     => array( true, true, array( 'plugins.php?s=RAN%20Booster">Plugins</a>' ), array( 'panel=support-report', 'No provider settings are currently' ) ),
			'manage without activate' => array( true, false, array( 'in Plugins, or run' ), array( 'plugins.php?s=RAN%20Booster' ) ),
			'activate without manage' => array( false, true, array( 'plugins.php?s=RAN%20Booster">Plugins</a>' ), array( 'panel=installation' ) ),
		) as $case => [ $manage, $activate, $expected, $forbidden ] ) {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => $manage,
				'activate_plugins' => $activate,
			);
			$html                                     = $this->render_overview( array(), $base );
			self::assert_contains_all( $html, $expected, $case );
			self::assert_omits_all( $html, $forbidden, $case );
		}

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
		$xpath                                    = self::xpath( $unadmitted );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"]//p[contains(@class,"ran-booster-overview-attention__system")]/a[@href="/gh" and normalize-space(.)="GitHub"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"]//p[contains(@class,"ran-booster-overview-attention__system")]//a[contains(@href,"plugins.php?s=RAN%20Booster")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[contains(@class,"ran-booster-overview-provider-origin") and contains(normalize-space(.),"Unavailable")])' ) );
		self::assertStringNotContainsString( 'Provider source unknown', $unadmitted );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_storage_badge_projects_each_status_on_overview_and_settings(): void {
		$base_settings                        = array(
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
		foreach ( array(
			'path_configured'         => array( 'Path configured', 'none' ),
			'storage_healthy'         => array( 'Healthy', 'stable' ),
			'storage_needs_attention' => array( 'Storage needs attention', 'medium' ),
			'setup_available'         => array( 'Setup available', 'none' ),
			'manual_required'         => array( 'Needs attention', 'medium' ),
			'unsupported'             => array( 'Unavailable', 'high' ),
			'pending_verification'    => array( 'Verification pending', 'informational' ),
			'unrecognized'            => array( 'Status unknown', 'none' ),
		) as $status => [ $expected_label, $expected_intent ] ) {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			$overview_html   = $this->render_overview(
				null,
				array(
					'view'            => 'dashboard',
					'plugins_url'     => '/p',
					'themes_url'      => '/t',
					'activity_url'    => '/a',
					'storage_summary' => array( 'status' => $status ),
				)
			);
			$secrets_storage = $base_settings + array(
				'status'      => $status,
				'reason_code' => $status,
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
			$settings_html = (string) ob_get_clean();

			foreach ( array(
				'overview' => $overview_html,
				'settings' => $settings_html,
			) as $surface => $html ) {
				$context = "{$status} ({$surface})";
				$xpath   = self::xpath( $html );
				$hosts   = $xpath->query( '//span[@data-ran-booster-storage-status]' );
				self::assertInstanceOf( \DOMNodeList::class, $hosts, $context );
				self::assertCount( 1, $hosts, $context );
				$host = $hosts->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $host, $context );
				self::assertSame( $expected_label, $xpath->evaluate( 'string(.)', $host ), $context );
				self::assertSame( $expected_intent, $host->getAttribute( 'data-ran-booster-badge-intent' ), $context );
			}
		}
	}

	private static function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );

		return new \DOMXPath( $document );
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
