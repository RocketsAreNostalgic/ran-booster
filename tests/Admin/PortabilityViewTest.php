<?php
/**
 * Compact security, secret-redaction, escaping, nonce, and safe-default view tests for Transporter.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class PortabilityViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	}

	public function test_export_excludes_unavailable_credentials_redacts_secrets_and_escapes_labels(): void {
		$html = $this->render_view(
			export_credential_groups: array(
				array(
					'code'        => 'gh',
					'label'       => 'GitHub',
					'credentials' => array(
						array(
							'id'            => 'eligible-profile',
							'label'         => 'Deployment <PAT>',
							'kind_label'    => 'Personal access token (classic)',
							'available'     => true,
							'reason'        => '',
							'destroy_on'    => null,
							'configuration' => 'configuration-canary',
							'secret'        => 'secret-canary',
							'expiry'        => 'expiry-canary',
							'packages'      => array(
								array(
									'index' => 0,
									'name'  => 'Example <Plugin>',
									'type'  => 'plugin',
								),
							),
						),
						array(
							'id'         => 'temporary-profile',
							'label'      => 'Temporary administrator token',
							'kind_label' => 'Fine-grained token',
							'available'  => false,
							'reason'     => 'self_destruct',
							'destroy_on' => '2026-08-31',
							'packages'   => array(),
						),
						array(
							'id'         => 'constant',
							'label'      => 'Configuration credential',
							'kind_label' => 'Classic token',
							'available'  => false,
							'reason'     => 'configuration',
							'destroy_on' => null,
							'packages'   => array(),
						),
					),
				),
			)
		);

		self::assertStringContainsString( 'name="action" value="ran_booster_export_blueprint"', $html );
		self::assertStringContainsString( 'name="action" value="ran_booster_preview_blueprint"', $html );
		self::assertStringContainsString( 'data-portability-apply-nonce=', $html );
		self::assertStringContainsString( 'name="credentials[gh][]" value="eligible-profile"', $html );
		self::assertStringContainsString( 'Deployment &lt;PAT&gt;', $html );
		self::assertStringContainsString( 'Example &lt;Plugin&gt;', $html );
		foreach ( array( '<PAT>', '<Plugin>', 'value="temporary-profile"', 'value="constant"', 'configuration-canary', 'secret-canary', 'expiry-canary' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}
	}

	public function test_import_review_escapes_untrusted_values_redacts_secrets_and_enforces_safe_defaults(): void {
		$html = $this->render_view(
			array(
				$this->row( 'Install "><img src=x onerror=alert("pkg")>', 'plugin/"><script>alert("id")</script>.php', 'install', 'Not installed' ),
				$this->row( 'Adopt me', 'plugin/adopt.php', 'adopt', 'Installed outside Booster' ),
				array(
					'name'               => '<Private & Forms>',
					'identifier'         => 'private/<forms>.php',
					'type'               => 'Plugin',
					'action'             => 'blocked',
					'reason'             => 'Repository <access> required',
					'credential_ordinal' => 0,
					'secret'             => 'view-secret-canary',
					'credential'         => array(
						'choices'      => array(
							array(
								'id'     => 'classic-pat',
								'label'  => 'GitHub <Classic PAT>',
								'source' => 'file',
								'secret' => 'choice-secret-canary',
							),
						),
						'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
						'secret'       => 'credential-secret-canary',
					),
				),
			),
			credential_rows: array(
				array(
					'ordinal'           => 0,
					'provider_label'    => 'Provider <script>alert("pl")</script>',
					'label'             => 'Imported <Credential>',
					'kind'              => 'token',
					'decision_required' => true,
					'proposed_count'    => 1,
					'packages'          => array(
						array(
							'name' => '<Private & Forms>',
							'type' => 'Plugin',
						),
					),
					'target_choices'    => array(
						array(
							'id'     => 'saved-profile',
							'label'  => 'Saved <Profile>',
							'source' => 'file',
						),
					),
					'settings_url'      => 'https://example.test/settings',
					'secret'            => 'cred-row-secret-canary',
					'configuration'     => 'configuration-canary',
					'source_id'         => 'source-id-canary',
				),
			)
		);

		// Install checked by default, Adopt unchecked by default, Blocked non-selectable.
		self::assertSame( 2, substr_count( $html, 'data-portability-select value=' ) );
		self::assertStringContainsString( 'data-portability-select value="0" checked', $html );
		self::assertStringContainsString( 'data-portability-select value="1">', $html );
		self::assertStringNotContainsString( 'data-portability-select value="1" checked', $html );

		// Credential decision requires explicit choice (no pre-checked radio).
		self::assertSame( 1, preg_match( '/<fieldset class="ran-booster-portability__credential-row ran-booster-portability__credential-card"[\s\S]+?<\/fieldset>/', $html, $card ) );
		self::assertTrue( array_key_exists( 0, $card ) );
		self::assertStringNotContainsString( ' checked=', $card[0] );
		self::assertStringContainsString( 'ran-booster-icon', $card[0] );

		self::assertStringContainsString( 'Install &quot;&gt;&lt;img src=x onerror=alert(&quot;pkg&quot;)&gt;', $html );
		self::assertStringContainsString( 'plugin/&quot;&gt;&lt;script&gt;alert(&quot;id&quot;)&lt;/script&gt;.php', $html );
		self::assertStringContainsString( 'Provider &lt;script&gt;alert(&quot;pl&quot;)&lt;/script&gt;', $html );
		self::assertStringContainsString( '&lt;Private &amp; Forms&gt;', $html );
		self::assertStringContainsString( 'Repository &lt;access&gt; required', $html );
		self::assertStringContainsString( 'Imported &lt;Credential&gt;', $html );
		self::assertStringContainsString( 'Saved &lt;Profile&gt;', $html );
		foreach ( array( '"><img', '<script>', '<Private & Forms>', '<Credential>', 'view-secret-canary', 'choice-secret-canary', 'credential-secret-canary', 'cred-row-secret-canary', 'configuration-canary', 'source-id-canary' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}
	}

	public function test_credential_review_scopes_and_deduplicates_non_bundled_provider_trust_notices(): void {
		$notice = 'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';
		$row    = $this->row( 'Package', 'pkg/pkg.php', 'install', 'Ready' );

		$with_notice = $this->render_view( array( $row ), provider_trust_notices: array( $notice, $notice ) );
		self::assertSame( 1, substr_count( $with_notice, $notice ) );
		self::assertStringContainsString( 'data-ran-booster-provider-trust-notice', $with_notice );

		$bundled_only = $this->render_view( array( $row ) );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $bundled_only );
	}

	public function test_native_no_js_form_carries_nonces_escapes_errors_and_blocks_unavailable_storage_imports(): void {
		$storage_url                 = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
		$review_rows                 = array(
			array(
				'name'         => 'Example Plugin',
				'identifier'   => 'example/example.php',
				'type'         => 'Plugin',
				'action'       => 'install',
				'reason'       => 'Ready to install.',
				'review_nonce' => 'nonce-row-0',
			),
			$this->row( 'Private Plugin', 'private/plugin.php', 'blocked', 'Storage unavailable.' ) + array( 'storage_settings_url' => $storage_url ),
		);
		$credential_rows             = array(
			array(
				'ordinal'              => 0,
				'role'                 => 'lookup',
				'provider'             => 'gh',
				'provider_label'       => 'GitHub',
				'label'                => 'Unset Lookup Token',
				'decision_required'    => true,
				'import_unavailable'   => true,
				'storage_settings_url' => $storage_url,
				'current_id'           => 'current-lookup',
				'current_label'        => 'Current lookup',
				'action'               => 'import',
				'target_id'            => null,
				'review_nonce'         => 'nonce-lookup-0',
				'target_choices'       => array(),
			),
		);
		$portability_review_rows     = $review_rows;
		$portability_credential_rows = $credential_rows;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability-review.php';
		$review_html = (string) ob_get_clean();

		$html     = $this->render_view(
			native_state: array(
				'portability_native_review_html'     => $review_html,
				'portability_native_review_rows'     => $review_rows,
				'portability_native_review_lookups'  => array( 0 => 'current-lookup' ),
				'portability_native_preview_message' => 'Blueprint reviewed.',
			)
		);
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		// Native form carries preview_nonce, apply nonce, row review nonces, and lookup review nonce.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="preview_nonce" and string-length(@value) > 0])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="nonce" and string-length(@value) > 0])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@name="row_review_nonces[0]" and @value="nonce-row-0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="lookup_decisions[0][review_nonce]" and @value="nonce-lookup-0"])' ) );

		// Storage-unavailable lookup disables import even if submitted as 'import', forces leave checked, and links to Settings.
		$lookup = '//fieldset[@id="ran-booster-portability-credentials-lookup-0"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//div[@class="ran-booster-portability__credential-heading"]/*[contains(@class,"ran-booster-icon")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//input[@name="lookup_decisions[0][action]" and @value="import" and @disabled and not(@checked)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//input[@name="lookup_decisions[0][action]" and @value="leave" and @checked and not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//a[@href="' . $storage_url . '"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[@data-portability-row="1"]//input[@data-portability-select])' ) );

		$error_html = $this->render_view(
			native_state: array(
				'portability_native_preview_error' => 'Choose a valid <Blueprint> ZIP.',
			)
		);
		self::assertStringNotContainsString( '<Blueprint>', $error_html );
		self::assertStringContainsString( 'Choose a valid &lt;Blueprint&gt; ZIP.', $error_html );
	}

	public function test_review_renders_the_complete_bounded_blueprint_and_preserves_empty_selection(): void {
		$rows = array_map(
			fn( int $index ): array => $this->row( 'Package ' . $index, 'package-' . $index . '/package.php', 'install', 'Ready' ),
			range( 0, 127 )
		);
		$html = $this->render_view( $rows );
		self::assertSame( 128, substr_count( $html, 'data-portability-row="' ) );

		$portability_review_rows   = array_slice( $rows, 0, 2 );
		$portability_selected_rows = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability-review.php';
		$empty_selection_html = (string) ob_get_clean();
		$document             = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $empty_selection_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@name="selected_rows[]" and @checked])' ) );
	}

	public function test_unavailable_adopt_row_disables_control_escapes_reason_and_excludes_from_selection(): void {
		$portability_review_rows   = array(
			$this->row( 'Adopt Plugin', 'adopt/plugin.php', 'adopt', 'Verified.' ) + array(
				'adopt_unavailable_reason' => 'Missing <script>update</script> permission.',
			),
		);
		$portability_selected_rows = array( 0 );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability-review.php';
		$review_html = (string) ob_get_clean();

		$page_html = $this->render_view(
			native_state: array(
				'portability_native_review_html'     => $review_html,
				'portability_native_review_rows'     => $portability_review_rows,
				'portability_native_preview_message' => 'Blueprint reviewed.',
			)
		);

		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $page_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@data-portability-select or @name="selected_rows[]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@type="checkbox" and @disabled and not(@checked) and @aria-describedby="ran-booster-portability-review-adopt-unavailable-0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@data-portability-select-all and @disabled])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@data-portability-native-apply-submit and @disabled])' ) );
		self::assertSame( '0 selected', trim( (string) $xpath->evaluate( 'string(//*[@data-portability-selected-count])' ) ) );
		self::assertStringContainsString( 'Connect unavailable', $review_html );
		self::assertStringNotContainsString( 'Available to connect', $review_html );
		self::assertStringNotContainsString( '<script>', $review_html );
		self::assertStringContainsString( 'Missing &lt;script&gt;update&lt;/script&gt; permission.', $review_html );
	}

	public function test_controller_render_review_forwards_provider_extension_icons(): void {
		$brand_path = 'M2 2h12v12H2z';
		$providers  = new \RAN\RepositoryProvider\ProviderRegistry();
		$providers->register(
			new class( $brand_path ) implements \RAN\RepositoryProvider\RepositoryProvider {
				public function __construct( private readonly string $brand_path ) {}

				public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
					return new \RAN\RepositoryProvider\ProviderMetadata(
						\RAN\RepositoryProvider\ProviderCode::parse( 'gh' ),
						'GitHub',
						'https://github.com',
						'Owner',
						null,
						1,
						new \RAN\Extension\ExtensionMetadata(
							icon_paths: array( $this->brand_path ),
							icon_view_box: '0 0 16 16',
						)
					);
				}

				public function get_provider_diagnostics(): \RAN\RepositoryProvider\ProviderDiagnostics {
					return new class() implements \RAN\RepositoryProvider\ProviderDiagnostics {
						// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Interface stub method intentionally ignores $request.
						public function diagnose( \RAN\RepositoryProvider\ProviderDiagnosticRequest $request ): array {
							return array();
						}
					};
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Interface stub method intentionally ignores $request.
				public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
					throw new \RuntimeException( 'Not used in render test.' );
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Interface stub method intentionally ignores $request.
				public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
					throw new \RuntimeException( 'Not used in render test.' );
				}
			}
		);

		$plugins     = $this->createStub( \RAN\Storage\PluginRepository::class );
		$themes      = $this->createStub( \RAN\Storage\ThemeRepository::class );
		$secrets     = $this->createStub( \RAN\Secrets\SecretsFile::class );
		$lock        = $this->createStub( \RAN\WordPress\WordPressUpdaterLock::class );
		$operations  = new \RAN\PackageOperationService(
			$plugins,
			$themes,
			$this->createStub( \RAN\Deployment\DeploymentCoordinator::class ),
			new \RAN\PackageRemoval\PackageRemovalService(
				$plugins,
				$themes,
				$this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ),
				null,
				$lock
			),
			$lock
		);
		$application = new \RAN\Portability\PortabilityApplicationService(
			new \RAN\Portability\BlueprintReviewer( $plugins, $themes ),
			new \RAN\Portability\BlueprintRepositoryVerifier( $providers, $secrets ),
			$operations,
			$secrets
		);
		$presenter   = new \RAN\Admin\ProviderSettingsPresenter(
			$providers,
			$secrets,
			new \RAN\Storage\CredentialUsageReader()
		);
		$controller  = new \RAN\Admin\PortabilityController(
			new \RAN\Portability\ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new \RAN\Portability\BlueprintArchive(),
			$application,
			$presenter
		);

		$render = new \ReflectionMethod( \RAN\Admin\PortabilityController::class, 'render_review' );
		$html   = (string) $render->invoke(
			$controller,
			array(
				$this->row( 'Example Plugin', 'example/example.php', 'install', 'Ready.' ),
			),
			array(
				array(
					'provider'       => 'gh',
					'provider_label' => 'GitHub',
					'label'          => 'Deploy token',
					'kind_label'     => 'Personal access token (classic)',
					'status'         => 'ready',
				),
			)
		);

		self::assertStringContainsString( 'd="' . $brand_path . '"', $html );
		self::assertStringContainsString( 'Deploy token', $html );
	}

	/**
	 * @param array<int, array<string, mixed>> $rows Review rows.
	 * @param list<array<string, mixed>>|null  $export_rows Export rows.
	 * @param list<array<string, mixed>>       $export_credential_groups Credential groups.
	 * @param list<array<string, mixed>>       $credential_rows Credential review rows.
	 * @param list<string>                     $provider_trust_notices Non-bundled provider trust notices for the import.
	 * @param array<string, mixed>             $native_state Optional native POST review/apply view locals.
	 */
	private function render_view(
		array $rows = array(),
		?array $export_rows = null,
		bool $export_unavailable = false,
		array $export_credential_groups = array(),
		bool $export_credentials_unavailable = false,
		array $credential_rows = array(),
		array $provider_trust_notices = array(),
		array $native_state = array()
	): string {
		$portability_review_rows                    = $rows;
		$portability_credential_rows                = $credential_rows;
		$non_bundled_provider_trust_notices         = $provider_trust_notices;
		$portability_export_rows                    = $export_rows ?? array(
			array(
				'name'       => 'Example <Plugin>',
				'identifier' => 'example/example.php',
				'type'       => 'plugin',
			),
		);
		$portability_export_unavailable             = $export_unavailable;
		$portability_export_credential_groups       = $export_credential_groups;
		$portability_export_credentials_unavailable = $export_credentials_unavailable;
		$portability_native_review_html             = $native_state['portability_native_review_html'] ?? '';
		$portability_native_review_rows             = $native_state['portability_native_review_rows'] ?? array();
		$portability_native_review_lookups          = $native_state['portability_native_review_lookups'] ?? array();
		$portability_native_preview_message         = $native_state['portability_native_preview_message'] ?? '';
		$portability_native_preview_error           = $native_state['portability_native_preview_error'] ?? '';
		$portability_native_apply_results           = $native_state['portability_native_apply_results'] ?? array();
		$portability_native_apply_error             = $native_state['portability_native_apply_error'] ?? '';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability.php';

		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, string>
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- compact() reads all four parameters to construct the expected row model.
	private function row( string $name, string $identifier, string $action, string $reason ): array {
		return compact( 'name', 'identifier', 'action', 'reason' ) + array( 'type' => 'Plugin' );
	}
}
