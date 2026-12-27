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
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_contexts'], $GLOBALS['ran_booster_test_capabilities'] );
		parent::tearDown();
	}

	public function test_escapes_untrusted_provider_activity_attention_and_storage_values_and_caps_activity(): void {
		$links_html = $this->render_view( array( self::link( 'GitLab <script>alert(1)</script>', 'https://example.test/?unsafe="value"' ) ) );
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

		$records              = array_fill( 0, 6, array_combine( array( 'operation', 'status', 'sort_at' ), array( '<operation>', '<status>', '<time>' ) ) );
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
		$attention['items'][] = array_combine( array( 'type', 'label', 'badge', 'time', 'url', 'critical' ), array( 'failed', 'Attention <script>alert("attn")</script>', 'Failed', '"><img src=x onerror=alert("time")>', '/activity', true ) );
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
		self::assert_omits_all( $dashboard_html, array( '<operation>', '<Selected Plugin>', '<GitHub>', '<credential>', '<script>', '"><img', 'private-source-canary', 'observed-canary' ) );
		self::assert_contains_all( $dashboard_html, array( 'Provider extension: &lt;Selected Plugin&gt;', '&quot;&gt;&lt;img src=x onerror=alert(&quot;time&quot;)&gt;' ) );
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
			self::assertStringNotContainsString( 'ran-booster-overview-presentation', $this->render_view( null, self::DASHBOARD_URLS + array( 'view' => $view ) ), $view );
		}
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );

		foreach ( array( 'pending_verification', 'manual_required', 'storage_needs_attention', 'unsupported' ) as $status ) {
			$xpath = $this->xpath(
				$this->render_view(
					null,
					array(
						'view'            => 'onboarding',
						'storage_summary' => self::storage_summary( $status, 'Status.', '/settings#ran-booster-storage' ),
					)
				)
			);
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-status="storage_healthy" or @data-ran-booster-storage-status="path_configured"])' ), $status );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="storage" and contains(@class,"is-complete")])' ), $status );
			if ( 'storage_needs_attention' === $status ) {
				self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-overview-attention"])' ) );
			}
		}

		$storage_link    = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
		$install_link    = 'https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation';
		$missing_storage = $this->render_view(
			null,
			self::DASHBOARD_URLS + array(
				'view'            => 'dashboard',
				'inventory'       => array_combine( array( 'plugins', 'themes', 'complete' ), array( 0, 0, true ) ),
				'storage_summary' => null,
			)
		);
		self::assertStringContainsString( '<a href="' . $storage_link . '">Secure credential storage</a> status is unavailable.', $missing_storage );
		self::assertStringNotContainsString( 'Review storage</a>', $missing_storage );
		self::assertSame( 2, substr_count( $this->render_view( array() ), '<span>Browse extensions</span></a>' ) );

		$render_degraded = fn ( ?array $storage = null ): string => $this->render_view( null, $this->degraded_dashboard_payload( null === $storage ? array() : array( 'storage_summary' => $storage ) ) );
		$degraded_html   = $render_degraded( self::storage_summary( 'storage_needs_attention', 'Encrypted credential storage is unreadable <script>x</script>.' ) );
		self::assert_contains_all(
			$degraded_html,
			array(
				'Activity is <a href="' . $install_link . '">unavailable</a>.',
				'Credential expiry reminders are unavailable. Review <a href="' . $storage_link . '">secure credential storage</a>.',
				'Provider is <a href="' . $install_link . '">not admitted</a>.',
				'<a href="' . $storage_link . '">Credential storage</a>: Encrypted credential storage is unreadable &lt;script&gt;x&lt;/script&gt;.',
				'Package status breakdown is <a href="' . $install_link . '">unavailable</a>.',
			)
		);
		self::assertStringNotContainsString( '<script>', $degraded_html );
		self::assertStringContainsString( '<a href="' . $storage_link . '">Secure credential storage</a> needs attention.', $render_degraded( self::storage_summary( 'storage_needs_attention', '' ) ) );

		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'activate_plugins' ), false );
		$unauthorized                             = $render_degraded();
		self::assert_contains_all(
			$unauthorized,
			array(
				'Activity is unavailable.',
				'Credential expiry reminders are unavailable. Review secure credential storage.',
				'Secure credential storage status is unavailable.',
				'Provider is not admitted.',
				'Package status breakdown is unavailable.',
			)
		);
		self::assertStringNotContainsString( 'panel=installation', $unauthorized );
		self::assertStringContainsString( 'Credential storage: Encrypted credential storage is unreadable.', $render_degraded( self::storage_summary( 'storage_needs_attention', 'Encrypted credential storage is unreadable.' ) ) );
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
			self::assertSame( 0.0, $this->xpath( $render( false ) )->evaluate( 'count(//*[@id="ran-booster-overview-storage-site-origin-warning"])' ), $view );

			$mismatch_html = $render( true );
			$mismatch      = $this->xpath( $mismatch_html );
			self::assertSame( 1.0, $mismatch->evaluate( 'count(//div[@id="ran-booster-overview-storage-site-origin-warning" and @data-ran-booster-storage-site-origin-warning="overview" and not(@role)])' ), $view );
			self::assertSame( 1.0, $mismatch->evaluate( 'count(//div[@id="ran-booster-overview-storage-site-origin-warning"]//a[@href="/settings#ran-booster-storage"])' ), $view );
			self::assertStringNotContainsString( 'confirm-storage-site-origin', $mismatch_html, $view );
		}
	}

	/**
	 * Shared helper used by CredentialExpiryReminderTest to build presenter attention rows.
	 *
	 * @param array{status:string,total:?int,items:list<array{provider_label:string,label:string,badge_label:string,stage:string,url:string}>} $credential_expiry
	 * @return array<string, mixed>
	 */
	public static function attention_for( array $credential_expiry ): array {
		$tabs    = array_map( static fn ( string $key ): array => array_combine( array( 'key', 'label', 'url', 'active', 'provider' ), array( $key, $key, '/' . $key, false, false ) ), array( 'portability', 'documentation', 'troubleshooting' ) );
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

	/** @return array{label: string, url: string} */
	private static function link( string $label, string $url ): array {
		return array(
			'label' => $label,
			'url'   => $url,
		);
	}

	/** @return array<string, mixed> */
	private static function provider_summary( string $code, string $label, string $url, bool $admitted, ?string $message, ?string $source_kind = null, ?string $source_name = null ): array {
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
	private static function storage_summary( string $status, string $message, ?string $url = null, ?bool $file_mods_disabled = null, ?bool $site_origin_mismatch = null ): array {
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

	/** @param list<string> $needles */
	private static function assert_contains_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack, $message );
		}
	}

	/** @param list<string> $needles */
	private static function assert_omits_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack, $message );
		}
	}

	private function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		return new \DOMXPath( $document );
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
				'inventory'          => array_combine( array( 'plugins', 'themes', 'complete' ), array( null, null, false ) ),
				'attention'          => array_combine( array( 'updates_available', 'items', 'total' ), array( false, array(), 0 ) ),
				'credential_expiry'  => array_combine( array( 'status', 'total', 'items' ), array( 'unavailable', null, array() ) ),
				'provider_summaries' => array( self::provider_summary( 'gh', 'GitHub', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', false, null ) ),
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
					self::link( 'GitHub', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh' ),
					self::link( 'Bitbucket', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb' ),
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
