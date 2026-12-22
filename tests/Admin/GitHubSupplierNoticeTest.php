<?php
/**
 * Tests for the GitHub module supplier and conflict notices.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GitHubSupplierNotice;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;

/** One notice per change of GitHub supplier, recorded only once a capable administrator has been shown it. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GitHubSupplierNoticeTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/GitHubSupplierNoticeWordPressFunctions.php';
		$GLOBALS['ran_booster_supplier_caps']    = array( 'manage_options', 'activate_plugins' );
		$GLOBALS['ran_booster_supplier_options'] = array();
	}

	public function test_the_bundled_module_needs_no_notice(): void {
		self::assertSame( '', $this->render( ProviderRegistry::GITHUB_BUNDLED ) );
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'] );
	}

	public function test_a_new_supplier_is_named_once_and_recorded_without_autoload(): void {
		$output = $this->render( 'alpha', array( 'alpha' ) );
		self::assertStringContainsString( 'notice-info', $output );
		self::assertStringContainsString( '<p>GitHub is provided by Alpha Provider.</p>', $output );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] );
		self::assertFalse( $GLOBALS['ran_booster_supplier_autoload'][ GitHubSupplierNotice::OPTION ] );
		self::assertSame( '', $this->render( 'alpha', array( 'alpha' ) ) );
	}

	public function test_the_return_to_the_bundled_module_is_announced_and_clears_the_record(): void {
		$GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] = 'alpha';
		self::assertStringContainsString( '<p>GitHub is provided by Booster again.</p>', $this->render( ProviderRegistry::GITHUB_BUNDLED ) );
		self::assertArrayNotHasKey( GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_supplier_options'] );
	}

	public function test_a_conflict_warns_and_names_each_claimant(): void {
		$output = $this->render( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'alpha', 'beta' ) );
		self::assertStringContainsString( 'notice-warning', $output );
		self::assertStringContainsString(
			'<p>GitHub is unavailable because more than one plugin provides it: Alpha Provider, beta. Deactivate or update them in <a href="https://example.test/wp-admin/plugins.php">WordPress → Plugins</a> so Booster&#039;s built-in GitHub module can resume.</p>',
			$output
		);
		self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, $GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] );
	}

	public function test_an_unidentified_failed_claim_says_so_without_a_name(): void {
		self::assertStringContainsString(
			'<p>GitHub is unavailable because the plugin that provides it could not load. Deactivate or update that plugin in <a href="https://example.test/wp-admin/plugins.php">WordPress → Plugins</a> so Booster&#039;s built-in GitHub module can resume.</p>',
			$this->render( ProviderRegistry::GITHUB_SUPERSEDE_FAILED )
		);
	}

	public function test_a_named_failed_claim_escapes_the_plugin_name(): void {
		$GLOBALS['ran_booster_supplier_plugins'] = array( 'alpha/alpha.php' => array( 'Name' => 'Alpha <b>"Provider"</b>' ) );
		$output                                  = $this->render( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( 'alpha' ) );
		self::assertStringContainsString( 'notice-warning', $output );
		self::assertStringContainsString(
			'<p>GitHub is unavailable because Alpha &lt;b&gt;&quot;Provider&quot;&lt;/b&gt; could not load. Deactivate or update it in <a href="https://example.test/wp-admin/plugins.php">WordPress → Plugins</a> so Booster&#039;s built-in GitHub module can resume.</p>',
			$output
		);
		self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, $GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] );
	}

	public function test_a_conflict_with_one_identified_claimant_names_no_one(): void {
		self::assertStringContainsString(
			'<p>GitHub is unavailable because more than one plugin provides it. Deactivate or update the conflicting plugins in <a href="https://example.test/wp-admin/plugins.php">WordPress → Plugins</a> so Booster&#039;s built-in GitHub module can resume.</p>',
			$this->render( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'alpha' ) )
		);
	}

	public function test_a_failed_bundled_module_persists_with_recovery_guidance_and_preserves_the_record(): void {
		$GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] = 'alpha';
		$notice = new GitHubSupplierNotice( self::failed_bundled_registry() );
		self::assertTrue( $notice->should_render() );

		ob_start();
		$notice->render();
		$first = (string) ob_get_clean();

		ob_start();
		$notice->render();
		$second = (string) ob_get_clean();

		self::assertSame( $first, $second, 'Bundled GitHub failure notice must stay persistently visible across loads.' );
		self::assertStringContainsString( 'notice-warning', $first );
		self::assertStringNotContainsString( 'GitHub is provided by Booster again.', $first );
		self::assertStringContainsString(
			'<p>GitHub is unavailable because Booster&#039;s GitHub module could not load. Reinstall RAN Booster from a published release archive in <a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster">Plugins</a>, or run <code>composer install</code> to update <code>vendor/</code> in a source checkout, so its bundled GitHub module matches this version of Booster.</p>',
			$first
		);
		self::assertStringNotContainsString( 'panel=installation', $first );
		self::assertStringNotContainsString( 'panel=support-report', $first );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] );
		self::assertSame(
			"GitHub is unavailable because Booster's GitHub module could not load. Reinstall RAN Booster from a published release archive in WordPress → Plugins, or run composer install to update vendor/ in a source checkout, so its bundled GitHub module matches this version of Booster.",
			$notice->sentence()
		);
	}

	public function test_recovery_notices_omit_links_when_admin_urls_are_invalid_or_unavailable(): void {
		$GLOBALS['ran_booster_supplier_admin_url'] = 'javascript:alert(1)//';
		$bundled_notice                            = new GitHubSupplierNotice( self::failed_bundled_registry() );
		ob_start();
		$bundled_notice->render();
		$bundled_output = (string) ob_get_clean();
		self::assertStringContainsString( '<code>composer install</code>', $bundled_output );
		self::assertStringContainsString( '<code>vendor/</code>', $bundled_output );
		self::assertStringNotContainsString( '<a ', $bundled_output );
		self::assertStringNotContainsString( 'javascript:', $bundled_output );

		$GLOBALS['ran_booster_supplier_admin_url'] = '';
		$supersede_output                          = $this->render( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( 'alpha' ) );
		self::assertStringContainsString( 'Deactivate or update it in WordPress → Plugins so Booster&#039;s built-in GitHub module can resume.</p>', $supersede_output );
		self::assertStringNotContainsString( '<a ', $supersede_output );
	}

	public function test_recovery_html_respects_capability_gates_and_rejects_path_like_claimants(): void {
		$bundled = new GitHubSupplierNotice( self::failed_bundled_registry() );

		$GLOBALS['ran_booster_supplier_caps'] = array( 'manage_options' );
		$no_plugins_cap                       = (string) $bundled->recovery_html();
		self::assertStringNotContainsString( 'plugins.php', $no_plugins_cap );
		self::assertStringNotContainsString( 'panel=installation', $no_plugins_cap );
		self::assertStringNotContainsString( 'panel=support-report', $no_plugins_cap );
		self::assertStringContainsString( 'in Plugins, or run', $no_plugins_cap );

		$GLOBALS['ran_booster_supplier_caps'] = array( 'activate_plugins' );
		$no_options_cap                       = (string) $bundled->recovery_html();
		self::assertStringContainsString( 'plugins.php?s=RAN%20Booster">Plugins</a>', $no_options_cap );
		self::assertStringNotContainsString( 'panel=installation', $no_options_cap );
		self::assertStringNotContainsString( 'panel=support-report', $no_options_cap );

		$GLOBALS['ran_booster_supplier_caps'] = array( 'manage_options', 'activate_plugins' );
		$path_claimant                        = $this->notice( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( '/var/www/evil-plugin' ) );
		$path_html                            = (string) $path_claimant->recovery_html();
		self::assertStringNotContainsString( '/var/www/evil-plugin', $path_html );
		self::assertStringContainsString( 'the plugin that provides it could not load', $path_html );
	}

	public function test_a_registry_that_does_not_own_github_has_no_sentence(): void {
		self::assertNull( ( new GitHubSupplierNotice( new ProviderRegistry() ) )->sentence() );
	}

	public function test_nothing_is_shown_or_recorded_without_both_capabilities_or_outside_scope(): void {
		$GLOBALS['ran_booster_supplier_caps'] = array( 'manage_options' );
		$without_capability                   = $this->render( 'alpha', array( 'alpha' ) );
		self::assertSame( '', $without_capability );
		$GLOBALS['ran_booster_supplier_caps']   = array( 'manage_options', 'activate_plugins' );
		$GLOBALS['ran_booster_supplier_screen'] = 'dashboard';
		$outside_scope                          = $this->render( 'alpha', array( 'alpha' ) );
		self::assertSame( '', $outside_scope );
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'] );
	}

	public function test_conflicted_non_github_provider_renders_warning_notice_without_writing_options(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate WP_PLUGIN_DIR in this separate process.
		define( 'WP_PLUGIN_DIR', dirname( __DIR__ ) . '/fixtures/github-supersede' );
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gl' ), 'GitLab', 'https://gitlab.com/', 'Group' ) );
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( ProviderDiagnostics::class ) );
		$GLOBALS['ran_booster_supersede_provider'] = $provider;

		$credentials = $this->createStub( ProviderCredentialStore::class );
		$evidence    = $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class );
		$registry    = new ProviderRegistry(
			credential_store_factory: static fn (): ProviderCredentialStore => $credentials,
			delivery_evidence_reader_factory: static fn (): AuthenticatedWebhookDeliveryEvidenceReader => $evidence
		);
		$alpha       = require dirname( __DIR__ ) . '/fixtures/github-supersede/alpha/factory.php';
		$registry->register_with_credential_store( 'gl', $alpha['valid'] );
		$registry->register_with_credential_store( 'gl', require dirname( __DIR__ ) . '/fixtures/github-supersede/beta/factory.php' );
		$registry->seal();

		$notice = new GitHubSupplierNotice( $registry );
		self::assertTrue( $notice->should_render() );
		self::assertSame(
			'Provider "gl" is unavailable because more than one plugin provides it: Alpha Provider, beta.',
			$notice->conflict_sentence( 'gl' )
		);
		self::assertNull( $notice->conflict_sentence( 'bb' ) );

		ob_start();
		$notice->render();
		$output = (string) ob_get_clean();

		self::assertStringContainsString( 'notice-warning', $output );
		self::assertStringContainsString( 'Provider &quot;gl&quot; is unavailable because <a href="https://example.test/wp-admin/plugins.php">more than one plugin</a> provides it: Alpha Provider, beta.', $output );
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'] );

		$GLOBALS['ran_booster_supplier_caps'] = array( 'manage_options' );
		self::assertFalse( $notice->should_render() );
		ob_start();
		$notice->render();
		self::assertSame( '', (string) ob_get_clean() );
	}

	public function test_should_render_is_read_only_and_matches_render_eligibility(): void {
		$notice = $this->notice( 'alpha', array( 'alpha' ) );

		self::assertTrue( $notice->should_render() );
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'], 'should_render() must not consume the one-shot option.' );

		ob_start();
		$notice->render();
		$output = (string) ob_get_clean();

		self::assertStringContainsString( '<p>GitHub is provided by Alpha Provider.</p>', $output );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] );
		self::assertFalse( $notice->should_render() );

		self::assertTrue( $this->notice( ProviderRegistry::GITHUB_BUNDLED )->should_render() );
		// Returning to the bundled supplier is eligible without clearing the option until render() runs.
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ GitHubSupplierNotice::OPTION ] );

		$GLOBALS['ran_booster_supplier_options'] = array();
		self::assertFalse( $this->notice( ProviderRegistry::GITHUB_BUNDLED )->should_render() );
		$failed_bundled = new GitHubSupplierNotice( self::failed_bundled_registry() );
		self::assertTrue( $failed_bundled->should_render() );

		$GLOBALS['ran_booster_supplier_caps'] = array( 'manage_options' );
		self::assertFalse( $notice->should_render() );
		self::assertFalse( $failed_bundled->should_render() );

		$GLOBALS['ran_booster_supplier_caps']   = array( 'manage_options', 'activate_plugins' );
		$GLOBALS['ran_booster_supplier_screen'] = 'dashboard';
		self::assertFalse( $notice->should_render() );
		self::assertFalse( $failed_bundled->should_render() );
	}

	/** A sealed registry whose bundled GitHub module failed to build. */
	private static function failed_bundled_registry(): ProviderRegistry {
		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $registry, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $registry, true );
		return $registry;
	}

	/** @param list<string> $claimants */
	private function notice( ?string $supplier, array $claimants = array() ): GitHubSupplierNotice {
		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'github_supplier' ) )->setValue( $registry, $supplier );
		( new \ReflectionProperty( ProviderRegistry::class, 'github_claims' ) )->setValue(
			$registry,
			array_map(
				static fn ( string $plugin ): array => array(
					'plugin'  => $plugin,
					'factory' => null,
				),
				$claimants
			)
		);
		return new GitHubSupplierNotice( $registry );
	}

	/** @param list<string> $claimants */
	private function render( ?string $supplier, array $claimants = array() ): string {
		ob_start();
		$this->notice( $supplier, $claimants )->render();
		return (string) ob_get_clean();
	}
}
