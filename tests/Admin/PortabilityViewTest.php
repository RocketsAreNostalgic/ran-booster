<?php
/**
 * Compact security, secret-redaction, escaping, nonce, and safe-default view tests for Transporter.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Extension\ExtensionMetadata;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionMethod;

#[RunTestsInSeparateProcesses]
final class PortabilityViewTest extends TestCase {
	use AssertsMarkupStrings;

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
							'available'  => false,
							'reason'     => 'self_destruct',
							'destroy_on' => '2026-08-31',
						),
						array(
							'id'        => 'constant',
							'label'     => 'Configuration credential',
							'available' => false,
							'reason'    => 'configuration',
						),
					),
				),
			)
		);

		self::assert_contains_all(
			$html,
			array( 'name="action" value="ran_booster_export_blueprint"', 'name="action" value="ran_booster_preview_blueprint"', 'data-portability-apply-nonce=', 'name="credentials[gh][]" value="eligible-profile"', 'Deployment &lt;PAT&gt;', 'Example &lt;Plugin&gt;' )
		);
		self::assert_omits_all( $html, array( '<PAT>', '<Plugin>', 'value="temporary-profile"', 'value="constant"', 'configuration-canary', 'secret-canary', 'expiry-canary' ) );
	}

	public function test_import_review_escapes_untrusted_values_redacts_secrets_and_enforces_safe_defaults(): void {
		$html = $this->render_view(
			array(
				$this->row( 'Install "><img src=x onerror=alert("pkg")>', 'plugin/"><script>alert("id")</script>.php', 'install', 'Not installed' ),
				$this->row( 'Adopt me', 'plugin/adopt.php', 'adopt', 'Installed outside Booster' ),
				$this->row( '<Private & Forms>', 'private/<forms>.php', 'blocked', 'Repository <access> required' ) + array(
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
		self::assert_contains_all(
			$html,
			array(
				'data-portability-select value="0" checked',
				'data-portability-select value="1">',
				'Install &quot;&gt;&lt;img src=x onerror=alert(&quot;pkg&quot;)&gt;',
				'plugin/&quot;&gt;&lt;script&gt;alert(&quot;id&quot;)&lt;/script&gt;.php',
				'Provider &lt;script&gt;alert(&quot;pl&quot;)&lt;/script&gt;',
				'&lt;Private &amp; Forms&gt;',
				'Repository &lt;access&gt; required',
				'Imported &lt;Credential&gt;',
				'Saved &lt;Profile&gt;',
			)
		);
		self::assert_omits_all(
			$html,
			array( 'data-portability-select value="1" checked', '"><img', '<script>', '<Private & Forms>', '<Credential>', 'view-secret-canary', 'choice-secret-canary', 'credential-secret-canary', 'cred-row-secret-canary', 'configuration-canary', 'source-id-canary' )
		);

		// Credential decision requires explicit choice (no pre-checked radio).
		self::assertSame( 1, preg_match( '/<fieldset class="ran-booster-portability__credential-row ran-booster-portability__credential-card"[\s\S]+?<\/fieldset>/', $html, $card ) );
		self::assertStringNotContainsString( ' checked=', $card[0] ?? '' );
		self::assertStringContainsString( 'ran-booster-icon', $card[0] ?? '' );
	}

	public function test_credential_review_scopes_and_deduplicates_non_bundled_provider_trust_notices(): void {
		$notice      = 'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';
		$row         = $this->row( 'Package', 'pkg/pkg.php', 'install', 'Ready' );
		$with_notice = $this->render_view( array( $row ), provider_trust_notices: array( $notice, $notice ) );

		self::assertSame( 1, substr_count( $with_notice, $notice ) );
		self::assertStringContainsString( 'data-ran-booster-provider-trust-notice', $with_notice );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $this->render_view( array( $row ) ) );
	}

	public function test_native_no_js_form_carries_nonces_escapes_errors_and_blocks_unavailable_storage_imports(): void {
		$storage_url     = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
		$review_rows     = array(
			$this->row( 'Example Plugin', 'example/example.php', 'install', 'Ready to install.' ) + array( 'review_nonce' => 'nonce-row-0' ),
			$this->row( 'Private Plugin', 'private/plugin.php', 'blocked', 'Storage unavailable.' ) + array( 'storage_settings_url' => $storage_url ),
		);
		$credential_rows = array(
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
		$xpath           = $this->render_native_review_xpath(
			$review_rows,
			$this->render_review_fragment( $review_rows, $credential_rows ),
			array( 'portability_native_review_lookups' => array( 0 => 'current-lookup' ) )
		);

		$form   = '//form[@data-portability-native-apply-form]';
		$lookup = '//fieldset[@id="ran-booster-portability-credentials-lookup-0"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '//input[@type="hidden" and @name="preview_nonce" and string-length(@value) > 0])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '//input[@type="hidden" and @name="nonce" and string-length(@value) > 0])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '//input[@name="row_review_nonces[0]" and @value="nonce-row-0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form . '//input[@type="hidden" and @name="lookup_decisions[0][review_nonce]" and @value="nonce-lookup-0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//div[@class="ran-booster-portability__credential-heading"]/*[contains(@class,"ran-booster-icon")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//input[@name="lookup_decisions[0][action]" and @value="import" and @disabled and not(@checked)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//input[@name="lookup_decisions[0][action]" and @value="leave" and @checked and not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup . '//a[@href="' . $storage_url . '"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[@data-portability-row="1"]//input[@data-portability-select])' ) );

		$error_html = $this->render_view( native_state: array( 'portability_native_preview_error' => 'Choose a valid <Blueprint> ZIP.' ) );
		self::assertStringNotContainsString( '<Blueprint>', $error_html );
		self::assertStringContainsString( 'Choose a valid &lt;Blueprint&gt; ZIP.', $error_html );
	}

	public function test_review_renders_the_complete_bounded_blueprint_and_preserves_empty_selection(): void {
		$rows = array_map( fn ( int $i ): array => $this->row( 'Package ' . $i, 'package-' . $i . '/package.php', 'install', 'Ready' ), range( 0, 127 ) );
		self::assertSame( 128, substr_count( $this->render_view( $rows ), 'data-portability-row="' ) );

		$xpath = $this->xpath( $this->render_review_fragment( array_slice( $rows, 0, 2 ), selected_rows: array() ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@name="selected_rows[]" and @checked])' ) );
	}

	public function test_unavailable_adopt_row_disables_control_escapes_reason_and_excludes_from_selection(): void {
		$rows        = array(
			$this->row( 'Adopt Plugin', 'adopt/plugin.php', 'adopt', 'Verified.' ) + array( 'adopt_unavailable_reason' => 'Missing <script>update</script> permission.' ),
		);
		$review_html = $this->render_review_fragment( $rows, selected_rows: array( 0 ) );
		$xpath       = $this->render_native_review_xpath( $rows, $review_html );

		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@data-portability-select or @name="selected_rows[]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@type="checkbox" and @disabled and not(@checked) and @aria-describedby="ran-booster-portability-review-adopt-unavailable-0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@data-portability-select-all and @disabled])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@data-portability-native-apply-submit and @disabled])' ) );
		self::assertSame( '0 selected', trim( (string) $xpath->evaluate( 'string(//*[@data-portability-selected-count])' ) ) );
		self::assert_contains_all( $review_html, array( 'Cannot connect', 'Missing &lt;script&gt;update&lt;/script&gt; permission.' ) );
		self::assert_omits_all( $review_html, array( 'Available to connect', '<script>' ) );
	}

	public function test_review_escapes_exact_selections_comparison_diffs_source_labels_and_requirement_dependencies(): void {
		$html = $this->render_review_fragment(
			array(
				$this->row( 'Demo', 'demo/demo.php', 'adopt', 'Repository owner/<script>repo</script> verified.' ) + array(
					'source'              => array(
						'provider_label' => 'Git<Hub>',
						'repository'     => 'owner/<script>repo</script>',
						'kind'           => 'branch',
						'branch'         => 'feat/<img src=x>',
						'subdirectory'   => 'sub/<b>dir</b>',
						'channel'        => null,
					),
					'repository_conflict' => true,
					'comparison'          => array(
						'state'               => 'different',
						'differences'         => array( 'repository', 'source' ),
						'current'             => array(
							'repository' => '<script>current</script>',
							'source'     => array(
								'kind'   => 'branch',
								'branch' => 'old<branch>',
							),
						),
						'requested'           => array(
							'repository' => '<img src=x>',
							'source'     => array(
								'kind'    => 'release_asset',
								'channel' => 'stable',
							),
						),
						'requested_selection' => array(
							'commit'          => str_repeat( 'a', 40 ),
							'release_id'      => 'release<id>',
							'tag'             => 'tag<script>',
							'version'         => '1.0.0<version>',
							'artifact_id'     => 'artifact<id>',
							'artifact_sha256' => str_repeat( 'b', 64 ),
							'artifact_size'   => 1234,
						),
					),
					'requirements'        => array(
						'basis'        => 'installed_headers',
						'checks'       => array(
							'requires_php'       => 'failed',
							'requires_wordpress' => 'not_supplied',
						),
						'dependencies' => array(
							'<script>parent</script>' => 'missing',
							'included'                => 'selected',
						),
					),
				),
				$this->row( 'Rel', 'rel/rel.php', 'install', 'Ready.' ) + array(
					'source' => array(
						'provider_label' => 'GitHub',
						'repository'     => 'owner/rel',
						'kind'           => 'release_asset',
						'branch'         => null,
						'subdirectory'   => null,
						'channel'        => 'nightly<script>',
					),
				),
			),
			requirements_summary: array(
				'requires_php' => array(
					'minimum'      => '99.0',
					'declared'     => 1,
					'not_declared' => 0,
					'missing'      => 1,
				),
			)
		);

		self::assert_contains_all(
			$html,
			array(
				'Git&lt;Hub&gt;: owner/&lt;script&gt;repo&lt;/script&gt; · Branch: feat/&lt;img src=x&gt; · Subdirectory: sub/&lt;b&gt;dir&lt;/b&gt;',
				'GitHub: owner/rel · Releases (nightly&lt;script&gt;)',
				'&lt;script&gt;current&lt;/script&gt;',
				'&lt;img src=x&gt;',
				'<code>' . str_repeat( 'a', 40 ) . '</code>',
				'<code>release&lt;id&gt;</code>',
				'<code>tag&lt;script&gt;</code>',
				'<code>1.0.0&lt;version&gt;</code>',
				'<code>artifact&lt;id&gt;</code>',
				'<code>' . str_repeat( 'b', 64 ) . '</code>',
				'<code>1234</code>',
				'<strong>PHP minimum</strong>: <code>99.0</code>.',
				'&lt;script&gt;parent&lt;/script&gt;',
			)
		);
		self::assert_omits_all( $html, array( '<script>', '<img src=x>', '<b>dir</b>', 'Releases (Stable)' ) );
	}

	public function test_controller_render_review_forwards_provider_extension_icons(): void {
		$brand_path = 'M2 2h12v12H2z';
		$providers  = new ProviderRegistry();
		$providers->register(
			self::createConfiguredStub(
				RepositoryProvider::class,
				array(
					'get_metadata' => new ProviderMetadata(
						ProviderCode::parse( 'gh' ),
						'GitHub',
						'https://github.com',
						'Owner',
						null,
						1,
						new ExtensionMetadata( icon_paths: array( $brand_path ), icon_view_box: '0 0 16 16' )
					),
				)
			)
		);

		$plugins    = $this->createStub( PluginRepository::class );
		$themes     = $this->createStub( ThemeRepository::class );
		$secrets    = $this->createStub( SecretsFile::class );
		$lock       = $this->createStub( WordPressUpdaterLock::class );
		$operations = new PackageOperationService(
			$plugins,
			$themes,
			$this->createStub( DeploymentCoordinator::class ),
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock
		);
		$controller = new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService( new BlueprintReviewer( $plugins, $themes ), new BlueprintRepositoryVerifier( $providers, $secrets ), $operations, $secrets ),
			new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader() )
		);

		$html = (string) ( new ReflectionMethod( PortabilityController::class, 'render_review' ) )->invoke(
			$controller,
			array( $this->row( 'Example Plugin', 'example/example.php', 'install', 'Ready.' ) ),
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
		self::assert_contains_all( $html, array( 'd="' . $brand_path . '"', 'Deploy token' ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @param list<array<string, mixed>>       $export_credential_groups
	 * @param list<array<string, mixed>>       $credential_rows
	 * @param list<string>                     $provider_trust_notices
	 * @param array<string, mixed>             $native_state
	 */
	private function render_view(
		array $rows = array(),
		array $export_credential_groups = array(),
		array $credential_rows = array(),
		array $provider_trust_notices = array(),
		array $native_state = array()
	): string {
		$defaults = array(
			'portability_review_rows'              => $rows,
			'portability_credential_rows'          => $credential_rows,
			'non_bundled_provider_trust_notices'   => $provider_trust_notices,
			'portability_export_rows'              => array(
				array(
					'name'       => 'Example <Plugin>',
					'identifier' => 'example/example.php',
					'type'       => 'plugin',
				),
			),
			'portability_export_credential_groups' => $export_credential_groups,
		);
		return $this->render_template( 'portability.php', array_merge( $defaults, $native_state ) );
	}

	/**
	 * @param list<array<string, mixed>>   $rows
	 * @param list<array<string, mixed>>   $credential_rows
	 * @param list<int>|null               $selected_rows
	 * @param array<string, mixed>         $requirements_summary
	 */
	private function render_review_fragment( array $rows, array $credential_rows = array(), ?array $selected_rows = null, array $requirements_summary = array() ): string {
		$vars = array(
			'portability_review_rows'          => $rows,
			'portability_credential_rows'      => $credential_rows,
			'portability_requirements_summary' => $requirements_summary,
		) + ( null !== $selected_rows ? array( 'portability_selected_rows' => $selected_rows ) : array() );
		return $this->render_template( 'portability-review.php', $vars );
	}

	/** @param array<string, mixed> $ran_vars */
	private function render_template( string $ran_template, array $ran_vars ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind fixed view locals mirroring PortabilityController output.
		extract( $ran_vars, EXTR_SKIP );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/' . $ran_template;
		return (string) ob_get_clean();
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		return new DOMXPath( $document );
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @param array<string, mixed>       $extra
	 */
	private function render_native_review_xpath( array $rows, string $review_html, array $extra = array() ): DOMXPath {
		return $this->xpath(
			$this->render_view(
				native_state: array(
					'portability_native_review_html'     => $review_html,
					'portability_native_review_rows'     => $rows,
					'portability_native_preview_message' => 'Blueprint reviewed.',
				) + $extra
			)
		);
	}

	/** @return array<string, string> */
	private function row( string $name, string $identifier, string $action, string $reason ): array {
		return array(
			'name'       => $name,
			'identifier' => $identifier,
			'action'     => $action,
			'reason'     => $reason,
			'type'       => 'Plugin',
		);
	}
}
