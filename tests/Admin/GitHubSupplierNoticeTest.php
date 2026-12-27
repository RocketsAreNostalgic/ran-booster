<?php
/**
 * Tests for the GitHub module supplier and conflict notices.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GitHubSupplierNotice;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\Support\AssertsMarkupStrings;

/** One notice per change of GitHub supplier, recorded only once a capable administrator has been shown it. */
final class GitHubSupplierNoticeTest extends TestCase {
	use AssertsMarkupStrings;

	#[Before]
	public function set_up_supplier_notice_stubs(): void {
		require_once __DIR__ . '/GitHubSupplierNoticeWordPressFunctions.php';
		$this->reset_supplier_state();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_github_supplier_transitions_recovery_guidance_and_render_eligibility(): void {
		$opt = GitHubSupplierNotice::OPTION;

		// Bundled module needs no notice and writes no option.
		self::assertSame( '', $this->render( ProviderRegistry::GITHUB_BUNDLED ), 'bundled' );
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'], 'bundled options' );

		// New supplier is named once, recorded without autoload, and suppressed on repeat renders.
		$this->reset_supplier_state();
		self::assert_contains_all( $this->render( 'alpha', array( 'alpha' ) ), array( 'notice-info', '<p>GitHub is provided by Alpha Provider.</p>' ), 'new supplier' );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ $opt ] );
		self::assertFalse( $GLOBALS['ran_booster_supplier_autoload'][ $opt ] );
		self::assertSame( '', $this->render( 'alpha', array( 'alpha' ) ), 'new supplier repeat' );

		// Return to bundled module is announced and clears the persisted option.
		$this->reset_supplier_state();
		$GLOBALS['ran_booster_supplier_options'][ $opt ] = 'alpha';
		self::assertStringContainsString( '<p>GitHub is provided by Booster again.</p>', $this->render( ProviderRegistry::GITHUB_BUNDLED ), 'return to bundled' );
		self::assertArrayNotHasKey( $opt, $GLOBALS['ran_booster_supplier_options'] );

		// Supersede failure and conflict warnings name, omit, and escape claimants accurately.
		$prefix = '<p>GitHub is unavailable because ';
		$link   = '<a href="https://example.test/wp-admin/plugins.php">WordPress → Plugins</a>';
		$resume = ' so Booster&#039;s built-in GitHub module can resume.</p>';
		foreach ( array(
			'two-claimant conflict'     => array( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'alpha', 'beta' ), null, 'more than one plugin provides it: Alpha Provider, beta. Deactivate or update them in ' ),
			'unidentified failed claim' => array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array(), null, 'the plugin that provides it could not load. Deactivate or update that plugin in ' ),
			'escaped named fail claim'  => array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( 'alpha' ), array( 'alpha/alpha.php' => array( 'Name' => 'Alpha <b>"Provider"</b>' ) ), 'Alpha &lt;b&gt;&quot;Provider&quot;&lt;/b&gt; could not load. Deactivate or update it in ' ),
			'single-claimant conflict'  => array( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'alpha' ), null, 'more than one plugin provides it. Deactivate or update the conflicting plugins in ' ),
		) as $label => list( $supplier, $claimants, $plugins, $body ) ) {
			$this->reset_supplier_state();
			if ( null !== $plugins ) {
				$GLOBALS['ran_booster_supplier_plugins'] = $plugins;
			}
			self::assert_contains_all( $this->render( $supplier, $claimants ), array( 'notice-warning', $prefix . $body . $link . $resume ), $label );
			self::assertSame( $supplier, $GLOBALS['ran_booster_supplier_options'][ $opt ], $label );
		}

		// Failed bundled module persists across loads, preserves prior record, and matches sentence().
		$this->reset_supplier_state();
		$GLOBALS['ran_booster_supplier_options'][ $opt ] = 'alpha';
		$bundled_fail                                    = new GitHubSupplierNotice( self::failed_bundled_registry() );
		self::assertTrue( $bundled_fail->should_render() );
		$first = $this->render_notice( $bundled_fail );
		self::assertSame( $first, $this->render_notice( $bundled_fail ), 'Bundled GitHub failure notice must stay persistently visible across loads.' );
		self::assert_contains_all(
			$first,
			array(
				'notice-warning',
				'<p>GitHub is unavailable because Booster&#039;s GitHub module could not load. Reinstall RAN Booster from a published release archive in <a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster">Plugins</a>, or run <code>composer install</code> to update <code>vendor/</code> in a source checkout, so its bundled GitHub module matches this version of Booster.</p>',
			),
			'failed bundled'
		);
		self::assert_omits_all( $first, array( 'GitHub is provided by Booster again.', 'panel=installation', 'panel=support-report' ), 'failed bundled omits' );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ $opt ] );
		self::assertSame(
			"GitHub is unavailable because Booster's GitHub module could not load. Reinstall RAN Booster from a published release archive in WordPress → Plugins, or run composer install to update vendor/ in a source checkout, so its bundled GitHub module matches this version of Booster.",
			$bundled_fail->sentence()
		);

		// Invalid or empty admin URLs omit anchor tags and javascript: schemes.
		$this->reset_supplier_state();
		$GLOBALS['ran_booster_supplier_admin_url'] = 'javascript:alert(1)//';
		$invalid_url                               = $this->render_notice( new GitHubSupplierNotice( self::failed_bundled_registry() ) );
		self::assert_contains_all( $invalid_url, array( '<code>composer install</code>', '<code>vendor/</code>' ), 'invalid url' );
		self::assert_omits_all( $invalid_url, array( '<a ', 'javascript:' ), 'invalid url omits' );

		$this->reset_supplier_state();
		$GLOBALS['ran_booster_supplier_admin_url'] = '';
		$empty_url                                 = $this->render( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( 'alpha' ) );
		self::assertStringContainsString( 'Deactivate or update it in WordPress → Plugins' . $resume, $empty_url );
		self::assertStringNotContainsString( '<a ', $empty_url );

		// recovery_html() enforces capability gates and rejects path-like claimants.
		$this->reset_supplier_state();
		$bundled = new GitHubSupplierNotice( self::failed_bundled_registry() );
		foreach ( array(
			'no plugins cap' => array( array( 'manage_options' ), 'in Plugins, or run', array( 'plugins.php', 'panel=installation', 'panel=support-report' ) ),
			'no options cap' => array( array( 'activate_plugins' ), 'plugins.php?s=RAN%20Booster">Plugins</a>', array( 'panel=installation', 'panel=support-report' ) ),
		) as $case => list( $caps, $must_contain, $must_omit ) ) {
			$GLOBALS['ran_booster_supplier_caps'] = $caps;
			$html                                 = (string) $bundled->recovery_html();
			self::assertStringContainsString( $must_contain, $html, $case );
			self::assert_omits_all( $html, $must_omit, $case );
		}

		$this->reset_supplier_state();
		$path_html = (string) $this->notice( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( '/var/www/evil-plugin' ) )->recovery_html();
		self::assertStringNotContainsString( '/var/www/evil-plugin', $path_html );
		self::assertStringContainsString( 'the plugin that provides it could not load', $path_html );

		// Unowned registry has no sentence; missing capabilities or out-of-scope screens emit and write nothing.
		self::assertNull( ( new GitHubSupplierNotice( new ProviderRegistry() ) )->sentence() );

		$this->reset_supplier_state();
		$GLOBALS['ran_booster_supplier_caps'] = array( 'manage_options' );
		self::assertSame( '', $this->render( 'alpha', array( 'alpha' ) ), 'missing activate_plugins' );
		$GLOBALS['ran_booster_supplier_caps']   = array( 'manage_options', 'activate_plugins' );
		$GLOBALS['ran_booster_supplier_screen'] = 'dashboard';
		self::assertSame( '', $this->render( 'alpha', array( 'alpha' ) ), 'outside screen scope' );
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'] );

		// should_render() is read-only and matches render eligibility across all states.
		$this->reset_supplier_state();
		$notice = $this->notice( 'alpha', array( 'alpha' ) );
		self::assertTrue( $notice->should_render() );
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'], 'should_render() must not consume the one-shot option.' );
		self::assertStringContainsString( '<p>GitHub is provided by Alpha Provider.</p>', $this->render_notice( $notice ) );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ $opt ] );
		self::assertFalse( $notice->should_render() );

		self::assertTrue( $this->notice( ProviderRegistry::GITHUB_BUNDLED )->should_render() );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_supplier_options'][ $opt ] );

		$GLOBALS['ran_booster_supplier_options'] = array();
		self::assertFalse( $this->notice( ProviderRegistry::GITHUB_BUNDLED )->should_render() );
		$failed_bundled = new GitHubSupplierNotice( self::failed_bundled_registry() );
		self::assertTrue( $failed_bundled->should_render() );

		foreach ( array(
			'missing cap'   => array( array( 'manage_options' ), null ),
			'outside scope' => array( array( 'manage_options', 'activate_plugins' ), 'dashboard' ),
		) as $case => list( $caps, $screen ) ) {
			$GLOBALS['ran_booster_supplier_caps'] = $caps;
			if ( null === $screen ) {
				unset( $GLOBALS['ran_booster_supplier_screen'] );
			} else {
				$GLOBALS['ran_booster_supplier_screen'] = $screen;
			}
			self::assertFalse( $notice->should_render(), $case . ' notice' );
			self::assertFalse( $failed_bundled->should_render(), $case . ' failed bundled' );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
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
		self::assertSame( 'Provider "gl" is unavailable because more than one plugin provides it: Alpha Provider, beta.', $notice->conflict_sentence( 'gl' ) );
		self::assertNull( $notice->conflict_sentence( 'bb' ) );
		self::assert_contains_all(
			$this->render_notice( $notice ),
			array(
				'notice-warning',
				'Provider &quot;gl&quot; is unavailable because <a href="https://example.test/wp-admin/plugins.php">more than one plugin</a> provides it: Alpha Provider, beta.',
			),
			'non-github conflict'
		);
		self::assertSame( array(), $GLOBALS['ran_booster_supplier_options'] );

		$GLOBALS['ran_booster_supplier_caps'] = array( 'manage_options' );
		self::assertFalse( $notice->should_render() );
		self::assertSame( '', $this->render_notice( $notice ) );
	}

	private function reset_supplier_state(): void {
		$GLOBALS['ran_booster_supplier_caps']    = array( 'manage_options', 'activate_plugins' );
		$GLOBALS['ran_booster_supplier_options'] = array();
		foreach ( array( 'autoload', 'plugins', 'admin_url', 'network_admin_url', 'screen', 'multisite' ) as $suffix ) {
			unset( $GLOBALS[ 'ran_booster_supplier_' . $suffix ] );
		}
	}

	/** @param array<string, mixed> $properties */
	private static function registry_with( array $properties ): ProviderRegistry {
		$registry = new ProviderRegistry();
		foreach ( $properties as $name => $value ) {
			( new \ReflectionProperty( ProviderRegistry::class, $name ) )->setValue( $registry, $value );
		}
		return $registry;
	}

	/** A sealed registry whose bundled GitHub module failed to build. */
	private static function failed_bundled_registry(): ProviderRegistry {
		return self::registry_with(
			array(
				'bundled_github_factory' => static fn (): null => null,
				'sealed'                 => true,
			)
		);
	}

	/** @param list<string> $claimants */
	private function notice( ?string $supplier, array $claimants = array() ): GitHubSupplierNotice {
		return new GitHubSupplierNotice(
			self::registry_with(
				array(
					'github_supplier' => $supplier,
					'github_claims'   => array_map(
						static fn ( string $plugin ): array => array(
							'plugin'  => $plugin,
							'factory' => null,
						),
						$claimants
					),
				)
			)
		);
	}

	/** @param list<string> $claimants */
	private function render( ?string $supplier, array $claimants = array() ): string {
		ob_start();
		$this->notice( $supplier, $claimants )->render();
		return (string) ob_get_clean();
	}

	private function render_notice( GitHubSupplierNotice $notice ): string {
		ob_start();
		$notice->render();
		return (string) ob_get_clean();
	}
}
