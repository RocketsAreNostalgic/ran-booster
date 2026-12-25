<?php
/**
 * Security, escaping, nonce, capability, and buffer-safety view tests for Overview and Onboarding.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\OnboardingPresenter;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OnboardingViewTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_test_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_test_capabilities']
		);
		parent::tearDown();
	}

	public function test_escapes_untrusted_provider_activity_attention_and_storage_values_and_caps_activity(): void {
		$links_html = $this->render_view(
			array(
				array(
					'label' => 'GitLab <script>alert(1)</script>',
					'url'   => 'https://example.test/?unsafe="value"',
				),
			)
		);
		self::assertStringNotContainsString( '<script>', $links_html );
		self::assertStringContainsString( 'GitLab &lt;script&gt;alert(1)&lt;/script&gt;', $links_html );
		self::assertStringContainsString( 'unsafe=&quot;value&quot;', $links_html );

		$onboarding_html = $this->render_view(
			null,
			array(
				'provider_summaries' => array(
					array_combine(
						array( 'code', 'label', 'url', 'admitted', 'message' ),
						array( 'gh', '<GitHub>', '/github', false, 'Failed because <alpha>.' )
					),
				),
				'storage_summary'    => array(
					'status'  => 'storage_needs_attention',
					'message' => '<storage failure>',
				),
			)
		);
		self::assertStringNotContainsString( '<GitHub>', $onboarding_html );
		self::assertStringNotContainsString( '<alpha>', $onboarding_html );
		self::assertStringNotContainsString( '<storage failure>', $onboarding_html );
		self::assertStringContainsString( '&lt;GitHub&gt;</a>: Failed because &lt;alpha&gt;.', $onboarding_html );
		self::assertStringContainsString( '&lt;storage failure&gt;', $onboarding_html );

		$records              = array_fill(
			0,
			6,
			array(
				'operation' => '<operation>',
				'status'    => '<status>',
				'sort_at'   => '<time>',
			)
		);
		$records[0]['status'] = 'failed';
		$credential_expiry    = array(
			'status' => 'captured',
			'total'  => 1,
			'items'  => array(
				array_combine(
					array( 'provider', 'provider_label', 'label', 'badge_label', 'stage', 'effective_expires_at', 'source', 'observed_at', 'url' ),
					array( 'gh', '<GitHub>', '<credential>', '<Expires soon>', 'warning', '<2026-11-02>', 'private-source-canary', 'observed-canary', '/credentials' )
				),
			),
		);
		$attention            = self::attention_for( $credential_expiry );
		$attention['items'][] = array_combine(
			array( 'type', 'label', 'badge', 'time', 'url', 'critical' ),
			array( 'failed', 'Attention <script>alert("attn")</script>', 'Failed', '"><img src=x onerror=alert("time")>', '/activity', true )
		);
		$attention['total']   = count( $attention['items'] );

		$dashboard_html = $this->render_view(
			null,
			array(
				'view'               => 'dashboard',
				'plugins_url'        => '/plugins',
				'themes_url'         => '/themes',
				'activity_url'       => '/activity',
				'provider_summaries' => array(
					array_combine(
						array( 'code', 'label', 'url', 'admitted', 'message', 'source_kind', 'source_name' ),
						array( 'gh', 'GitHub "><img src=x onerror=alert("dash")>', '/github', true, null, 'replacement', '<Selected Plugin>' )
					),
					array_combine(
						array( 'code', 'label', 'url', 'admitted', 'message' ),
						array( 'bb', 'Bitbucket <script>alert("prov")</script>', '/bitbucket', false, 'Failed "><img src=x onerror=alert("msg")>' )
					),
				),
				'activity'           => array(
					'available' => true,
					'records'   => $records,
				),
				'credential_expiry'  => $credential_expiry,
				'attention'          => $attention,
			)
		);
		self::assertSame( 5, substr_count( $dashboard_html, '&lt;operation&gt;' ) );
		foreach ( array( '<operation>', '<Selected Plugin>', '<GitHub>', '<credential>', '<script>', '"><img', 'private-source-canary', 'observed-canary' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $dashboard_html );
		}
		self::assertStringContainsString( 'Provider extension: &lt;Selected Plugin&gt;', $dashboard_html );
		self::assertStringContainsString( '&quot;&gt;&lt;img src=x onerror=alert(&quot;time&quot;)&gt;', $dashboard_html );
	}

	public function test_presentations_enforce_manage_options_nonces_omit_inline_storage_mutations_and_gate_completion(): void {
		foreach ( array( 'onboarding', 'dashboard' ) as $view ) {
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
			$html                                     = $this->render_view(
				null,
				array(
					'view'            => $view,
					'plugins_url'     => '/plugins',
					'themes_url'      => '/themes',
					'activity_url'    => '/activity',
					'storage_summary' => array_combine(
						array( 'status', 'message', 'url', 'file_mods_disabled' ),
						array( 'setup_available', 'Pathless status.', '/settings#ran-booster-storage', false )
					),
				)
			);
			foreach ( array( 'create-secure-storage', 'adopt-secure-storage', 'reset-empty-storage', '/private/canary' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $html, $view );
			}
			self::assertStringContainsString( 'value="ran-booster-overview-presentation"', $html, $view );
			self::assertStringContainsString( 'href="/settings#ran-booster-storage"', $html, $view );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			self::assertStringNotContainsString(
				'ran-booster-overview-presentation',
				$this->render_view(
					null,
					array(
						'view'         => $view,
						'plugins_url'  => '/p',
						'themes_url'   => '/t',
						'activity_url' => '/a',
					)
				),
				$view
			);
		}
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );

		foreach ( array( 'pending_verification', 'manual_required', 'storage_needs_attention', 'unsupported' ) as $status ) {
			$xpath = $this->xpath(
				$this->render_view(
					null,
					array(
						'view'            => 'onboarding',
						'storage_summary' => array(
							'status'  => $status,
							'message' => 'Status.',
							'url'     => '/settings#ran-booster-storage',
						),
					)
				)
			);
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-status="storage_healthy" or @data-ran-booster-storage-status="path_configured"])' ), $status );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="storage" and contains(@class,"is-complete")])' ), $status );
		}
		$onboarding_attn = $this->xpath(
			$this->render_view(
				null,
				array(
					'view'            => 'onboarding',
					'storage_summary' => array(
						'status'  => 'storage_needs_attention',
						'message' => 'Broken',
					),
				)
			)
		);
		self::assertSame( 0.0, $onboarding_attn->evaluate( 'count(//*[@id="ran-booster-overview-attention"])' ) );
		$missing_storage = $this->render_view(
			null,
			array(
				'view'            => 'dashboard',
				'inventory'       => array(
					'plugins'  => 0,
					'themes'   => 0,
					'complete' => true,
				),
				'storage_summary' => null,
				'plugins_url'     => '/p',
				'themes_url'      => '/t',
				'activity_url'    => '/a',
			)
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a> status is unavailable.',
			$missing_storage
		);
		self::assertStringNotContainsString( 'Review storage</a>', $missing_storage );
		self::assertSame( 2, substr_count( $this->render_view( array() ), '<span>Browse extensions</span></a>' ) );

		$degraded = $this->render_view(
			null,
			$this->degraded_dashboard_payload(
				array(
					'storage_summary' => array(
						'status'  => 'storage_needs_attention',
						'message' => 'Encrypted credential storage is unreadable <script>x</script>.',
					),
				)
			)
		);
		self::assertStringContainsString( 'Activity is <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">unavailable</a>.', $degraded );
		self::assertStringContainsString( 'Credential expiry reminders are unavailable. Review <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">secure credential storage</a>.', $degraded );
		self::assertStringContainsString( 'Provider is <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">not admitted</a>.', $degraded );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Credential storage</a>: Encrypted credential storage is unreadable &lt;script&gt;x&lt;/script&gt;.', $degraded );
		self::assertStringContainsString( 'Package status breakdown is <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">unavailable</a>.', $degraded );
		self::assertStringNotContainsString( '<script>', $degraded );

		$empty_storage_message = $this->render_view(
			null,
			$this->degraded_dashboard_payload(
				array(
					'storage_summary' => array(
						'status'  => 'storage_needs_attention',
						'message' => '',
					),
				)
			)
		);
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a> needs attention.', $empty_storage_message );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => false,
		);
		$unauthorized                             = $this->render_view( null, $this->degraded_dashboard_payload() );
		self::assertStringContainsString( 'Activity is unavailable.', $unauthorized );
		self::assertStringContainsString( 'Credential expiry reminders are unavailable. Review secure credential storage.', $unauthorized );
		self::assertStringContainsString( 'Secure credential storage status is unavailable.', $unauthorized );
		self::assertStringContainsString( 'Provider is not admitted.', $unauthorized );
		self::assertStringContainsString( 'Package status breakdown is unavailable.', $unauthorized );
		self::assertStringNotContainsString( 'panel=installation', $unauthorized );

		$unauthorized_storage_problem = $this->render_view(
			null,
			$this->degraded_dashboard_payload(
				array(
					'storage_summary' => array(
						'status'  => 'storage_needs_attention',
						'message' => 'Encrypted credential storage is unreadable.',
					),
				)
			)
		);
		self::assertStringContainsString( 'Credential storage: Encrypted credential storage is unreadable.', $unauthorized_storage_problem );
	}

	public function test_throwing_migration_prompt_discards_partial_output_and_dev_notice_toggles(): void {
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] = array(
			static function (): void {
				echo 'overview-secret-canary';
				throw new \RuntimeException( 'fixture failure' );
			},
		);
		try {
			self::assertStringNotContainsString( 'overview-secret-canary', $this->render_view() );
		} finally {
			unset( $GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] );
		}

		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_view() );
		$onboarding_local_development_notice = true;
		$onboarding                          = $this->base_onboarding( array() );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		self::assertStringContainsString( 'data-ran-booster-development-safety', (string) ob_get_clean() );
	}

	/**
	 * Shared helper used by CredentialExpiryReminderTest to build presenter attention rows.
	 *
	 * @param array{status:string,total:?int,items:list<array{provider_label:string,label:string,badge_label:string,stage:string,url:string}>} $credential_expiry
	 * @return array<string, mixed>
	 */
	public static function attention_for( array $credential_expiry ): array {
		$tabs = array();
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}
		$plugins = new class() extends PluginRepository {
			public function __construct() {}
			public function all_booster_plugins(): array {
				return array();
			}
		};
		$themes  = new class() extends ThemeRepository {
			public function __construct() {}
			public function all_booster_themes(): array {
				return array();
			}
		};
		return ( new OnboardingPresenter() )->build_overview( $tabs, '', '', $plugins, $themes, null, null, array(), $credential_expiry )['attention'];
	}

	private function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		return new \DOMXPath( $document );
	}

	/**
	 * @param list<array{label: string, url: string}>|null $provider_links
	 * @return array<string, mixed>
	 */
	private function base_onboarding( ?array $provider_links ): array {
		return array(
			'provider_links'      => $provider_links ?? array(
				array(
					'label' => 'GitHub',
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
				),
				array(
					'label' => 'Bitbucket',
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb',
				),
			),
			'install_plugin_url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			'install_theme_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create',
			'portability_url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability',
			'documentation_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
			'troubleshooting_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function degraded_dashboard_payload( array $overrides = array() ): array {
		return array_merge(
			array(
				'view'               => 'dashboard',
				'inventory'          => array(
					'plugins'  => null,
					'themes'   => null,
					'complete' => false,
				),
				'attention'          => array(
					'updates_available' => false,
					'items'             => array(),
					'total'             => 0,
				),
				'credential_expiry'  => array(
					'status' => 'unavailable',
					'total'  => null,
					'items'  => array(),
				),
				'provider_summaries' => array(
					array(
						'code'     => 'gh',
						'label'    => 'GitHub',
						'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
						'admitted' => false,
						'message'  => null,
					),
				),
				'storage_summary'    => null,
				'plugins_url'        => '/p',
				'themes_url'         => '/t',
				'activity_url'       => '/a',
			),
			$overrides
		);
	}

	public function test_overview_renders_site_origin_mismatch_warning_only_when_active(): void {
		foreach ( array( 'dashboard', 'onboarding' ) as $view ) {
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
			$healthy                                  = $this->xpath(
				$this->render_view(
					null,
					array(
						'view'            => $view,
						'plugins_url'     => '/p',
						'themes_url'      => '/t',
						'activity_url'    => '/a',
						'storage_summary' => array(
							'status'               => 'storage_healthy',
							'message'              => 'Healthy.',
							'url'                  => '/settings#ran-booster-storage',
							'site_origin_mismatch' => false,
						),
					)
				)
			);
			self::assertSame( 0.0, $healthy->evaluate( 'count(//*[@id="ran-booster-overview-storage-site-origin-warning"])' ), $view );

			$mismatch_html = $this->render_view(
				null,
				array(
					'view'            => $view,
					'plugins_url'     => '/p',
					'themes_url'      => '/t',
					'activity_url'    => '/a',
					'storage_summary' => array(
						'status'               => 'storage_healthy',
						'message'              => 'Healthy.',
						'url'                  => '/settings#ran-booster-storage',
						'site_origin_mismatch' => true,
					),
				)
			);
			$mismatch      = $this->xpath( $mismatch_html );
			self::assertSame( 1.0, $mismatch->evaluate( 'count(//div[@id="ran-booster-overview-storage-site-origin-warning" and @data-ran-booster-storage-site-origin-warning="overview" and not(@role)])' ), $view );
			self::assertSame( 1.0, $mismatch->evaluate( 'count(//div[@id="ran-booster-overview-storage-site-origin-warning"]//a[@href="/settings#ran-booster-storage"])' ), $view );
			self::assertStringNotContainsString( 'confirm-storage-site-origin', $mismatch_html, $view );
		}
	}

	/**
	 * @param list<array{label: string, url: string}>|null $provider_links
	 * @param array<string, mixed>                         $extra
	 */
	private function render_view( ?array $provider_links = null, array $extra = array() ): string {
		$onboarding = array_merge( $this->base_onboarding( $provider_links ), $extra );
		if ( isset( $extra['credential_expiry'] ) && ! isset( $extra['attention'] ) ) {
			$onboarding['attention'] = self::attention_for( $extra['credential_expiry'] );
		}
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		return (string) ob_get_clean();
	}
}
