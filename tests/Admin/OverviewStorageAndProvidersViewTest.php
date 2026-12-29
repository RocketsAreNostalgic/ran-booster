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
use RAN\Tests\Support\DomXPathTrait;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class OverviewStorageAndProvidersViewTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_recovery_capability_links_and_storage_badge_intent_parity(): void {
		$base = array(
			'view'               => 'dashboard',
			'plugins_url'        => '/p',
			'themes_url'         => '/t',
			'activity_url'       => '/a',
			'provider_summaries' => array(),
		);

		// Empty provider fallback gates troubleshooting installation link on manage_options.
		unset( $GLOBALS['ran_booster_test_capabilities'] );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=installation', $this->render_overview( array(), $base ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertStringNotContainsString( 'tab=troubleshooting&amp;panel=installation', $this->render_overview( array(), $base ) );

		// Bundled GitHub recovery links gate Plugins link on activate_plugins and troubleshooting on manage_options.
		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $registry, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $registry, true );
		$notice = new GitHubSupplierNotice( $registry );
		self::assertNotNull( $notice->sentence() );

		foreach ( array(
			'manage and activate'     => array( true, true, array( 'plugins.php?s=RAN%20Booster' ), array( 'panel=support-report' ) ),
			'manage without activate' => array( true, false, array( 'in Plugins, or run' ), array( 'plugins.php?s=RAN%20Booster' ) ),
			'activate without manage' => array( false, true, array( 'plugins.php?s=RAN%20Booster' ), array( 'panel=installation' ) ),
		) as $case => [ $manage, $activate, $expected, $forbidden ] ) {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => $manage,
				'activate_plugins' => $activate,
			);
			$html                                     = $this->render_overview( array(), $base );
			self::assert_contains_all( $html, $expected, $case );
			self::assert_omits_all( $html, $forbidden, $case );
		}

		// Unadmitted provider surfaces in attention disclosure with recovery link.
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
		$xpath                                    = self::dom_xpath( $unadmitted );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"]//a[@href="/gh"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"]//a[contains(@href,"plugins.php?s=RAN%20Booster")])' ) );

		// Storage badge intent parity across Overview and Settings for every status code.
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
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		foreach ( array(
			'path_configured'         => 'none',
			'storage_healthy'         => 'stable',
			'storage_needs_attention' => 'medium',
			'setup_available'         => 'none',
			'manual_required'         => 'medium',
			'unsupported'             => 'high',
			'pending_verification'    => 'informational',
			'unrecognized'            => 'none',
		) as $status => $expected_intent ) {
			$overview_html   = $this->render_overview( null, $base + array( 'storage_summary' => array( 'status' => $status ) ) );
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
				$hosts   = self::dom_xpath( $html )->query( '//span[@data-ran-booster-storage-status]' );
				self::assertInstanceOf( \DOMNodeList::class, $hosts, $context );
				self::assertCount( 1, $hosts, $context );
				$host = $hosts->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $host, $context );
				self::assertSame( $expected_intent, $host->getAttribute( 'data-ran-booster-badge-intent' ), $context );
			}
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
