<?php
/**
 * Security, escaping, nonce, capability, and buffer-safety view tests for Overview and Onboarding.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\OnboardingPresenter;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\DomXPathTrait;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OnboardingViewTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;

	private const array DASHBOARD_URLS = array(
		'plugins_url'  => '/plugins',
		'themes_url'   => '/themes',
		'activity_url' => '/activity',
	);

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
		self::assert_contains_all( $links_html, array( 'GitLab &lt;script&gt;alert(1)&lt;/script&gt;', 'unsafe=&quot;value&quot;' ) );

		$onboarding_html = $this->render_view(
			null,
			array(
				'provider_summaries' => array( self::provider_summary( 'gh', '<GitHub>', '/github', false, 'Failed because <alpha>.' ) ),
				'storage_summary'    => self::storage_summary( 'storage_needs_attention', '<storage failure>' ),
			)
		);
		self::assert_omits_all( $onboarding_html, array( '<GitHub>', '<alpha>', '<storage failure>' ) );
		self::assert_contains_all( $onboarding_html, array( '&lt;GitHub&gt;</a>: Failed because &lt;alpha&gt;.', '&lt;storage failure&gt;' ) );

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
				array(
					'provider'             => 'gh',
					'provider_label'       => '<GitHub>',
					'label'                => '<credential>',
					'badge_label'          => '<Expires soon>',
					'stage'                => 'warning',
					'effective_expires_at' => '<2026-11-02>',
					'source'               => 'private-source-canary',
					'observed_at'          => 'observed-canary',
					'url'                  => '/credentials',
				),
			),
		);
		$attention            = self::attention_for( $credential_expiry );
		$attention['items'][] = array(
			'type'     => 'failed',
			'label'    => 'Attention <script>alert("attn")</script>',
			'badge'    => 'Failed',
			'time'     => '"><img src=x onerror=alert("time")>',
			'url'      => '/activity',
			'critical' => true,
		);
		$attention['total']   = count( $attention['items'] );

		$dashboard_html = $this->render_view(
			null,
			self::DASHBOARD_URLS + array(
				'view'               => 'dashboard',
				'provider_summaries' => array(
					self::provider_summary( 'gh', 'GitHub "><img src=x onerror=alert("dash")>', '/github', true, null, 'replacement', '<Selected Plugin>' ),
					self::provider_summary( 'bb', 'Bitbucket <script>alert("prov")</script>', '/bitbucket', false, 'Failed "><img src=x onerror=alert("msg")>' ),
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
		self::assert_omits_all(
			$dashboard_html,
			array( '<operation>', '<Selected Plugin>', '<GitHub>', '<credential>', '<script>', '"><img', 'private-source-canary', 'observed-canary' )
		);
		self::assert_contains_all(
			$dashboard_html,
			array( 'Provider extension: &lt;Selected Plugin&gt;', '&quot;&gt;&lt;img src=x onerror=alert(&quot;time&quot;)&gt;' )
		);
		self::assert_omits_all( $dashboard_html, array( 'Release updates aren’t shown here yet.', 'ran-booster-overview-attention__footnote' ) );
		$onboarding_xpath = self::dom_xpath( $onboarding_html );
		self::assertGreaterThanOrEqual(
			6.0,
			$onboarding_xpath->evaluate( 'count(//p[contains(@class, "ran-booster-onboarding__actions")]//a/*[local-name()="svg" and @width="16" and @height="16" and @aria-hidden="true" and @focusable="false"])' )
		);
		self::assert_xpath_count(
			0,
			$onboarding_xpath,
			'//*[local-name()="svg" and (@width="14" or @width="15" or @height="14" or @height="15")]'
		);
		$dashboard_xpath = self::dom_xpath( $dashboard_html );
		self::assert_xpath_count(
			0,
			$dashboard_xpath,
			'//*[local-name()="svg" and (@width="14" or @width="15" or @height="14" or @height="15")]'
		);

		$release_attention_html = $this->render_view(
			null,
			self::DASHBOARD_URLS + array(
				'view'      => 'dashboard',
				'attention' => array(
					'updates_available' => true,
					'total'             => 1,
					'items'             => array(
						array(
							'type'          => 'plugin',
							'label'         => 'Release <Demo>',
							'badge'         => 'Update failed',
							'time'          => 'Dec 5, 2026 12:15',
							'time_datetime' => '2026-12-05T12:15:00Z',
							'url'           => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo/demo.php',
							'critical'      => true,
						),
					),
				),
			)
		);
		$release_xpath          = self::dom_xpath( $release_attention_html );
		self::assertSame( 1.0, $release_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="overview-attention" and @data-ran-booster-ui-disclosure-tone="danger" and @class="ran-booster-overview-attention"])' ) );
		self::assertSame( 1.0, $release_xpath->evaluate( 'count(//span[@id="ran-booster-overview-attention"]/*[@class="ran-booster-inline-label"]/*[local-name()="svg" and contains(@class,"ran-booster-icon--danger") and @width="16" and @height="16"])' ) );
		self::assertSame( 0.0, $release_xpath->evaluate( 'count(//span[@id="ran-booster-overview-attention"]//*[contains(@class,"ran-booster-status-icon")])' ) );
		self::assertSame( 1.0, $release_xpath->evaluate( 'count(//li[@data-ran-booster-attention-severity="critical"]//*[contains(@class,"ran-booster-status-icon") and contains(@class,"is-error")])' ) );
		self::assertSame( 1.0, $release_xpath->evaluate( 'count(//li[@data-ran-booster-attention-severity="critical"]//time[@datetime="2026-12-05T12:15:00Z"])' ) );
		self::assertSame( 1.0, $release_xpath->evaluate( 'count(//li[@data-ran-booster-attention-severity="critical"]//a[@aria-describedby="ran-booster-overview-attention-item-0-title ran-booster-overview-attention-item-0-condition" and contains(@href,"page=ran-booster-plugins&package=demo/demo.php")])' ) );
		self::assertStringContainsString( 'Release &lt;Demo&gt;', $release_attention_html );
		self::assertStringNotContainsString( 'Release <Demo>', $release_attention_html );
		self::assertStringNotContainsString( 'ran-booster-overview-attention--warning', $release_attention_html );
	}

	public function test_presentations_enforce_manage_options_nonces_omit_inline_storage_mutations_and_gate_completion(): void {
		foreach ( array( 'onboarding', 'dashboard' ) as $view ) {
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
			$html                                     = $this->render_view(
				null,
				self::DASHBOARD_URLS + array(
					'view'            => $view,
					'storage_summary' => self::storage_summary( 'setup_available', 'Pathless status.', '/settings#ran-booster-storage', false ),
				)
			);
			self::assert_omits_all( $html, array( 'create-secure-storage', 'adopt-secure-storage', 'reset-empty-storage', '/private/canary' ), $view );
			self::assert_contains_all( $html, array( 'value="ran-booster-overview-presentation"', 'href="/settings#ran-booster-storage"' ), $view );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			self::assertStringNotContainsString(
				'ran-booster-overview-presentation',
				$this->render_view( null, self::DASHBOARD_URLS + array( 'view' => $view ) ),
				$view
			);
		}
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );

		foreach ( array( 'pending_verification', 'manual_required', 'storage_needs_attention', 'unsupported' ) as $status ) {
			$xpath = self::dom_xpath(
				$this->render_view(
					null,
					array(
						'view'            => 'onboarding',
						'storage_summary' => self::storage_summary( $status, 'Status.', '/settings#ran-booster-storage' ),
					)
				)
			);
			self::assertSame(
				0.0,
				$xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="storage" and contains(@class,"is-complete")])' ),
				$status
			);
		}

		$render_degraded = fn ( ?array $storage = null ): string => $this->render_view(
			null,
			$this->degraded_dashboard_payload( null === $storage ? array() : array( 'storage_summary' => $storage ) )
		);
		$degraded_html   = $render_degraded( self::storage_summary( 'storage_needs_attention', 'Unreadable <script>x</script>.' ) );
		self::assert_contains_all(
			$degraded_html,
			array(
				'tab=troubleshooting&amp;panel=installation',
				'page=ran-booster-settings#ran-booster-storage',
				'Unreadable &lt;script&gt;x&lt;/script&gt;.',
			)
		);
		self::assertStringNotContainsString( '<script>', $degraded_html );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => false,
		);
		$unauthorized                             = $render_degraded( self::storage_summary( 'storage_needs_attention', 'Unreadable.' ) );
		self::assertStringNotContainsString( 'panel=installation', $unauthorized );
		self::assertStringContainsString( 'Credential storage: Unreadable.', $unauthorized );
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
		self::assertStringContainsString( 'data-ran-booster-development-safety', $this->render_view( array(), array(), true ) );
	}

	public function test_overview_renders_site_origin_mismatch_warning_only_when_active(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		foreach ( array( 'dashboard', 'onboarding' ) as $view ) {
			$render = fn ( bool $mismatch ): string => $this->render_view(
				null,
				self::DASHBOARD_URLS + array(
					'view'            => $view,
					'storage_summary' => self::storage_summary( 'storage_healthy', 'Healthy.', '/settings#ran-booster-storage', site_origin_mismatch: $mismatch ),
				)
			);
			self::assertSame( 0.0, self::dom_xpath( $render( false ) )->evaluate( 'count(//*[@id="ran-booster-overview-storage-site-origin-warning"])' ), $view );

			$mismatch_html = $render( true );
			$mismatch      = self::dom_xpath( $mismatch_html );
			self::assertSame( 1.0, $mismatch->evaluate( 'count(//div[@id="ran-booster-overview-storage-site-origin-warning" and @data-ran-booster-storage-site-origin-warning="overview" and not(@role)]//a[@href="/settings#ran-booster-storage"])' ), $view );
			self::assertStringNotContainsString( 'confirm-storage-site-origin', $mismatch_html, $view );
		}
	}

	public function test_overview_surfaces_unavailable_managed_packages_with_capability_gated_recovery_links_and_storage_resilience(): void {
		$tabs         = array_map(
			static fn ( string $key ): array => array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			),
			array( 'portability', 'documentation', 'troubleshooting' )
		);
		$record       = static fn ( string $id ): array => array(
			'identifier' => $id,
			'repository' => 'org/broken',
			'provider'   => 'gh',
			'source'     => 'release_asset',
		);
		$plugins_stub = function ( array|\Throwable $unavailable ): PluginRepository {
			$repo = $this->createStub( PluginRepository::class );
			$repo->method( 'all_booster_plugins' )->willReturn( array() );
			if ( $unavailable instanceof \Throwable ) {
				$repo->method( 'unavailable_managed_records' )->willThrowException( $unavailable );
			} else {
				$repo->method( 'unavailable_managed_records' )->willReturn( $unavailable );
			}
			return $repo;
		};
		$themes_stub  = function ( array|\Throwable $unavailable ): ThemeRepository {
			$repo = $this->createStub( ThemeRepository::class );
			$repo->method( 'all_booster_themes' )->willReturn( array() );
			if ( $unavailable instanceof \Throwable ) {
				$repo->method( 'unavailable_managed_records' )->willThrowException( $unavailable );
			} else {
				$repo->method( 'unavailable_managed_records' )->willReturn( $unavailable );
			}
			return $repo;
		};

		// Zero healthy packages + 1 unavailable plugin must stay on dashboard (not empty onboarding) and link directly to recovery when permitted.
		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'automatic';
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		try {
			$presenter = new OnboardingPresenter();
			$single    = $presenter->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins_stub( array( $record( 'broken-plugin/broken-plugin.php' ) ) ), $themes_stub( array() ), null );
			self::assertSame( 'dashboard', $single['view'] );
			self::assertSame( 1, $single['attention']['total'] );
			self::assertSame( '1 managed plugin', $single['attention']['items'][0]['label'] );
			self::assertSame( 'Missing or unreadable', $single['attention']['items'][0]['badge'] );
			self::assertFalse( $single['attention']['items'][0]['critical'] );
			self::assertStringEndsWith( 'page=ran-booster-plugins&package=broken-plugin%2Fbroken-plugin.php', $single['attention']['items'][0]['url'] );

			$rendered = $this->render_view( null, $single );
			$xpath    = self::dom_xpath( $rendered );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="overview-attention" and @data-ran-booster-ui-disclosure-tone="warning" and @class="ran-booster-overview-attention"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//span[@id="ran-booster-overview-attention"]/*[@class="ran-booster-inline-label"]/*[local-name()="svg" and contains(@class,"ran-booster-icon--warning") and @width="16" and @height="16"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//span[@id="ran-booster-overview-attention"]//*[contains(@class,"ran-booster-status-icon")])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-attention-severity="warning"]//*[contains(@class,"ran-booster-status-icon") and contains(@class,"is-warning")])' ) );
			self::assertStringNotContainsString( 'ran-booster-overview-attention--warning', $rendered );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-attention-severity="warning"]//a[@aria-describedby="ran-booster-overview-attention-item-0-title ran-booster-overview-attention-item-0-condition" and contains(@href,"page=ran-booster-plugins&package=broken-plugin%2Fbroken-plugin.php")])' ) );
			self::assert_contains_all( $rendered, array( '1 managed plugin', 'Missing or unreadable' ) );

			// Without update_plugins / update_themes, single unavailable records fall back to the list view rather than recovery.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options' => true,
				'update_plugins' => false,
				'update_themes'  => false,
			);
			$unprivileged                             = $presenter->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins_stub( array( $record( 'broken-plugin/broken-plugin.php' ) ) ), $themes_stub( array( $record( 'broken-theme' ) ) ), null );
			self::assertSame( 'dashboard', $unprivileged['view'] );
			self::assertSame( 2, $unprivileged['attention']['total'] );
			self::assertStringEndsWith( 'page=ran-booster-plugins', $unprivileged['attention']['items'][0]['url'] );
			self::assertStringEndsWith( 'page=ran-booster-themes', $unprivileged['attention']['items'][1]['url'] );

			// Multiple unavailable themes link to the Themes list while a single unavailable theme with update_themes links to encoded recovery.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options' => true,
				'update_plugins' => true,
				'update_themes'  => true,
			);
			$multi_themes                             = $presenter->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins_stub( array() ), $themes_stub( array( $record( 'theme-a' ), $record( 'theme-b' ) ) ), null );
			self::assertSame( '2 managed themes', $multi_themes['attention']['items'][0]['label'] );
			self::assertStringEndsWith( 'page=ran-booster-themes', $multi_themes['attention']['items'][0]['url'] );

			$single_theme = $presenter->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins_stub( array() ), $themes_stub( array( $record( 'my theme' ) ) ), null );
			self::assertStringEndsWith( 'page=ran-booster-themes&package=my%20theme', $single_theme['attention']['items'][0]['url'] );

			// Storage failures on unavailable_managed_records() never fatal Overview and preserve clean fallback.
			$storage_failure = $presenter->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins_stub( PackageStorageFailure::query_failed() ), $themes_stub( new InvalidArgumentException( 'Malformed record' ) ), null );
			self::assertSame( 'onboarding', $storage_failure['view'] );
			self::assertSame( 0, $storage_failure['inventory']['plugins'] );
			self::assertSame( 0, $storage_failure['inventory']['themes'] );
			self::assertSame( array(), $storage_failure['attention']['items'] );
		} finally {
			unset( $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] );
		}
	}

	/**
	 * Shared helper used by CredentialExpiryReminderTest to build presenter attention rows.
	 *
	 * @param array{status:string,total:?int,items:list<array{provider_label:string,label:string,badge_label:string,stage:string,url:string}>} $credential_expiry
	 * @return array<string, mixed>
	 */
	public static function attention_for( array $credential_expiry ): array {
		$tabs    = array_map(
			static fn ( string $key ): array => array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			),
			array( 'portability', 'documentation', 'troubleshooting' )
		);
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

	/** @return array<string, mixed> */
	private static function provider_summary(
		string $code,
		string $label,
		string $url,
		bool $admitted,
		?string $message,
		?string $source_kind = null,
		?string $source_name = null
	): array {
		$summary = array(
			'code'     => $code,
			'label'    => $label,
			'url'      => $url,
			'admitted' => $admitted,
			'message'  => $message,
		);
		if ( null !== $source_kind ) {
			$summary['source_kind'] = $source_kind;
			$summary['source_name'] = $source_name;
		}
		return $summary;
	}

	/** @return array<string, mixed> */
	private static function storage_summary(
		string $status,
		string $message,
		?string $url = null,
		?bool $file_mods_disabled = null,
		?bool $site_origin_mismatch = null
	): array {
		$summary = array(
			'status'  => $status,
			'message' => $message,
		);
		if ( null !== $url ) {
			$summary['url'] = $url;
		}
		if ( null !== $file_mods_disabled ) {
			$summary['file_mods_disabled'] = $file_mods_disabled;
		}
		if ( null !== $site_origin_mismatch ) {
			$summary['site_origin_mismatch'] = $site_origin_mismatch;
		}
		return $summary;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function degraded_dashboard_payload( array $overrides = array() ): array {
		return array_merge(
			self::DASHBOARD_URLS,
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
					self::provider_summary( 'gh', 'GitHub', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', false, null ),
				),
				'storage_summary'    => null,
			),
			$overrides
		);
	}

	/**
	 * @param list<array{label: string, url: string}>|null $provider_links
	 * @param array<string, mixed>                         $extra
	 */
	private function render_view( ?array $provider_links = null, array $extra = array(), ?bool $onboarding_local_development_notice = null ): string {
		$onboarding = array_merge(
			array(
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
			),
			$extra
		);
		if ( isset( $extra['credential_expiry'] ) && ! isset( $extra['attention'] ) ) {
			$onboarding['attention'] = self::attention_for( $extra['credential_expiry'] );
		}
		if ( null === $onboarding_local_development_notice ) {
			unset( $onboarding_local_development_notice );
		}
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		return (string) ob_get_clean();
	}
}
