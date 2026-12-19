<?php
/**
 * Compact security, escaping, nonce, file-mods, and repository-attention view tests for Overview and Secure Storage.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\OnboardingPresenter;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OnboardingViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_test_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts']
		);

		parent::tearDown();
	}

	public function test_escapes_untrusted_provider_activity_attention_expiry_and_storage_values(): void {
		$provider_links_html = $this->render_view(
			array(
				array(
					'label' => 'GitLab <script>alert(1)</script>',
					'url'   => 'https://example.test/?unsafe="value"',
				),
			)
		);
		self::assertStringNotContainsString( '<script>', $provider_links_html );
		self::assertStringContainsString( 'GitLab &lt;script&gt;alert(1)&lt;/script&gt;', $provider_links_html );
		self::assertStringContainsString( 'unsafe=&quot;value&quot;', $provider_links_html );

		$onboarding_html = $this->render_view(
			null,
			null,
			array(
				'provider_summaries' => array(
					array(
						'code'     => 'gh',
						'label'    => '<GitHub>',
						'url'      => '/github',
						'admitted' => false,
						'message'  => 'GitHub is unavailable because <alpha> could not load.',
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
		self::assertStringContainsString( '&lt;GitHub&gt;</a>: GitHub is unavailable because &lt;alpha&gt; could not load.', $onboarding_html );
		self::assertStringContainsString( '&lt;storage failure&gt;', $onboarding_html );

		$records                        = array_fill(
			0,
			6,
			array(
				'operation' => '<operation>',
				'status'    => '<status>',
				'sort_at'   => '<time>',
			)
		);
		$records[0]['status']           = 'failed';
		$credential_expiry              = array(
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
		$dashboard_attention            = self::attention_for( $credential_expiry );
		$dashboard_attention['items'][] = array(
			'type'     => 'failed',
			'label'    => 'Attention <script>alert("attn")</script>',
			'badge'    => 'Failed',
			'time'     => '"><img src=x onerror=alert("time")>',
			'url'      => '/activity',
			'critical' => true,
		);
		$dashboard_attention['total']   = count( $dashboard_attention['items'] );
		$dashboard_html                 = $this->render_view(
			null,
			null,
			array(
				'view'               => 'dashboard',
				'plugins_url'        => '/plugins',
				'themes_url'         => '/themes',
				'activity_url'       => '/activity',
				'provider_summaries' => array(
					array(
						'code'        => 'gh',
						'label'       => 'GitHub "><img src=x onerror=alert("dash")>',
						'url'         => '/github',
						'admitted'    => true,
						'message'     => null,
						'source_kind' => 'replacement',
						'source_name' => '<Selected Plugin>',
					),
					array(
						'code'     => 'bb',
						'label'    => 'Bitbucket <script>alert("prov")</script>',
						'url'      => '/bitbucket',
						'admitted' => false,
						'message'  => 'Provider failed "><img src=x onerror=alert("msg")>',
					),
				),
				'activity'           => array(
					'available' => true,
					'records'   => $records,
				),
				'credential_expiry'  => $credential_expiry,
				'attention'          => $dashboard_attention,
			)
		);

		self::assertSame( 5, substr_count( $dashboard_html, '&lt;operation&gt;' ), 'Recent activity must stay bounded to 5 escaped rows.' );
		foreach ( array( '<operation>', '<Selected Plugin>', '<GitHub>', '<credential>', '<script>', '"><img', 'private-source-canary', 'observed-canary' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $dashboard_html );
		}
		self::assertStringContainsString( 'GitHub &quot;&gt;&lt;img src=x onerror=alert(&quot;dash&quot;)&gt;', $dashboard_html );
		self::assertStringContainsString( 'Provider extension: &lt;Selected Plugin&gt;', $dashboard_html );
		self::assertStringContainsString( 'Bitbucket &lt;script&gt;alert(&quot;prov&quot;)&lt;/script&gt;</a>: Provider failed &quot;&gt;&lt;img src=x onerror=alert(&quot;msg&quot;)&gt;', $dashboard_html );
		self::assertStringContainsString( '&quot;&gt;&lt;img src=x onerror=alert(&quot;time&quot;)&gt;', $dashboard_html );
		self::assertStringContainsString( '&lt;time&gt;', $dashboard_html );

		$discarded_html = $this->render_view(
			null,
			array(
				'status'               => 'manual_required',
				'reason_code'          => 'location_unavailable',
				'message'              => 'Booster could not determine a safe private storage location.',
				'candidate_path'       => null,
				'path_source'          => null,
				'discarded_candidates' => array(
					array(
						'directory' => '/var/www/<account>/.ran-booster/0123456789abcdef',
						'code'      => 'php_accessible_group_writable_ancestor',
						'reason'    => 'PHP can modify the blocking component.',
						'component' => '/var/www/<shared>',
					),
				),
				'can_provision'        => false,
				'action_url'           => '/admin',
				'manual_preflight'     => null,
				'directory_commands'   => array(),
				'config_alternatives'  => null,
			)
		);

		self::assertStringNotContainsString( '/var/www/<account>', $discarded_html );
		self::assertStringNotContainsString( '/var/www/<shared>', $discarded_html );
		self::assertStringContainsString( '/var/www/&lt;account&gt;/.ran-booster/0123456789abcdef', $discarded_html );
		self::assertStringContainsString( '/var/www/&lt;shared&gt;', $discarded_html );
	}

	public function test_provides_aprovider_fallback_and_uses_the_plugin_text_domain(): void {
		$html = $this->render_view( array() );

		self::assertSame( 2, substr_count( $html, '<span>Browse extensions</span></a>' ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source is inspected without a WordPress runtime.
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/onboarding.php' );

		self::assertStringContainsString(
			"esc_html_e( 'Install plugins and themes straight from Git', 'ran-booster' )",
			$source
		);
		self::assertStringContainsString( "esc_html_e( 'Browse extensions', 'ran-booster' )", $source );
		self::assertStringNotContainsString( 'credential_profiles', $source );
		self::assertStringNotContainsString( 'webhook_profiles', $source );
	}

	public function test_storage_forms_enforce_nonces_pathless_tokens_typed_reset_confirmation_and_escaping(): void {
		// 1. Setup form: nonce-bound, escapes manual snippets, hides unconfirmed candidate facts.
		$setup_html = $this->render_view(
			null,
			array(
				'status'              => 'setup_available',
				'message'             => 'Booster can create secure encrypted secrets storage.',
				'candidate_path'      => '/private/<canary>/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => true,
				'action_url'          => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
				'manual_preflight'    => 'Verify that existing components are not symbolic links.',
				'directory_commands'  => array(
					"mkdir -p -- '/private/<canary>'",
					"test ! -L '/private/</textarea><script>'",
				),
				'config_alternatives' => array(
					'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/<canary>' );",
					'wp_cli' => "wp --path='/wordpress' config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/private/<canary>' --type=constant",
				),
			)
		);
		self::assertStringContainsString( 'name="ran_booster[action]" value="create-secure-storage"', $setup_html );
		self::assertStringContainsString( 'value="ran-booster-create-secure-storage"', $setup_html );
		self::assertStringNotContainsString( '<canary>', $setup_html );
		self::assertStringNotContainsString( '<script>', $setup_html );
		self::assertStringNotContainsString( '<dt>Storage file</dt>', $setup_html );
		self::assertStringContainsString( 'test ! -L &#039;/private/&lt;/textarea&gt;&lt;script&gt;&#039;</textarea>', $setup_html );

		// 2. Adoption form: pathless recovery token + nonce, never submits raw candidate_path.
		$token      = str_repeat( 'b', 64 );
		$adopt_html = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_directory_unavailable',
				'message'             => 'Current storage is missing.',
				'candidate_path'      => '/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'available',
					'message'             => 'Authenticated prior storage found.',
					'candidate_path'      => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
					'candidate_directory' => '/private/.ran-booster/abcdef0123456789',
					'token'               => $token,
					'can_adopt'           => true,
				),
			)
		);
		self::assertStringContainsString( 'name="ran_booster[action]" value="adopt-secure-storage"', $adopt_html );
		self::assertStringContainsString( 'value="ran-booster-adopt-secure-storage"', $adopt_html );
		self::assertStringContainsString( 'name="ran_booster[recovery_token]" value="' . $token . '"', $adopt_html );
		self::assertStringNotContainsString( 'name="ran_booster[candidate_path]"', $adopt_html );

		// 3. Permanent reset form: nonce + required pattern confirmation, no adoption form.
		$reset_html = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_file_missing',
				'message'             => 'The database key exists but the file is missing.',
				'candidate_path'      => '/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'reset_available',
					'message'             => 'An orphaned database key was found.',
					'candidate_path'      => null,
					'candidate_directory' => null,
					'token'               => null,
					'can_adopt'           => false,
					'can_reset'           => true,
					'reset_confirmation'  => SecretsStorageProvisioner::RESET_CONFIRMATION,
				),
			)
		);
		self::assertStringContainsString( 'name="ran_booster[action]" value="reset-empty-storage"', $reset_html );
		self::assertStringContainsString( 'value="ran-booster-reset-empty-storage"', $reset_html );
		self::assertStringContainsString( 'name="ran_booster[reset_confirmation]"', $reset_html );
		self::assertStringContainsString( 'pattern="' . SecretsStorageProvisioner::RESET_CONFIRMATION . '"', $reset_html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $reset_html );

		// 4. Custom-path blocked recovery never renders reset controls.
		$blocked_html = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_file_missing',
				'message'             => 'Custom path file missing.',
				'candidate_path'      => '/private/custom/ran-booster-store.json',
				'path_source'         => 'manual',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'blocked',
					'message'             => 'No encrypted file at configured path.',
					'candidate_path'      => null,
					'candidate_directory' => null,
					'token'               => null,
					'can_adopt'           => false,
					'can_reset'           => false,
					'reset_confirmation'  => null,
				),
			)
		);
		self::assertStringContainsString( 'Storage recovery required', $blocked_html );
		self::assertStringNotContainsString( 'reset-empty-storage', $blocked_html );
		self::assertStringNotContainsString( 'Reset credential storage', $blocked_html );
	}

	public function test_key_without_path_renders_confirmation_gated_reset_database_key_without_adopt(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$root        = (string) realpath( dirname( __DIR__, 2 ) );
		$provisioner = new class() extends SecretsStorageProvisioner {
			protected function configured_path(): string|false|null {
				return null;
			}

			protected function has_database_site_key(): bool {
				return true;
			}
		};
		$service     = new GeneralSettingsAdminService(
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			secrets_storage: $provisioner
		);

		$status = $provisioner->status();
		$html   = $this->render_view( null, $service->storage_setup_payload( $status, '/admin', $root, true ) );
		$xpath  = $this->storage_xpath( $html );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//form[@novalidate and @data-ran-booster-storage-reset-form and input[@name="ran_booster[action]" and @value="reset-database-key"] and input[@name="ran_booster[reset_confirmation]" and @required and @pattern="' . SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION . '"]]/button[@type="submit" and .="Reset database key"])' )
		);
		self::assertStringContainsString( 'value="ran-booster-reset-database-key"', $html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $html );
		self::assertStringNotContainsString( 'do not copy or reset only one half', $html );
		self::assertStringContainsString( 'use Reset database key above to start fresh with isolated storage', $html );

		$invalid_html  = $this->render_view(
			null,
			$service->storage_setup_payload(
				SecretsStorageProvisioningResult::manual_required( 'storage_reset_request_invalid', 'Invalid confirmation.' ),
				'/admin',
				$root,
				true
			)
		);
		$invalid_xpath = $this->storage_xpath( $invalid_html );
		self::assertSame( 1.0, $invalid_xpath->evaluate( 'count(//input[@id="ran-booster-reset-confirmation" and @aria-invalid="true" and @autofocus and @aria-describedby="ran-booster-reset-confirmation-error ran-booster-reset-confirmation-help"])' ) );
		self::assertStringContainsString( 'Type ' . SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION . ' exactly to confirm resetting the database key.', $invalid_html );

		$failed_html  = $this->render_view(
			null,
			$service->storage_setup_payload(
				SecretsStorageProvisioningResult::manual_required( 'storage_reset_failed', 'The database encryption key could not be reset safely.' ),
				'/admin',
				$root,
				true
			),
			array(),
			array(
				'key'     => 'storage_reset_failed',
				'message' => 'The database encryption key could not be reset safely.',
			)
		);
		$failed_xpath = $this->storage_xpath( $failed_html );
		self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="reset-database-key"]]/button[@type="submit" and .="Reset database key"])' ) );
		self::assertSame( 0.0, $failed_xpath->evaluate( 'count(//input[@id="ran-booster-reset-confirmation" and @aria-invalid="true"])' ) );
		self::assertSame(
			1.0,
			$failed_xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-storage-error" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="error" and @data-feedback-key="storage_reset_failed" and @role="alert"])' )
		);

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled_html  = $this->render_view( null, $service->storage_setup_payload( $status, '/admin', $root, true ) );
		$disabled_xpath = $this->storage_xpath( $disabled_html );
		self::assertSame( 1.0, $disabled_xpath->evaluate( 'count(//button[@disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and .="Reset database key"])' ) );
		self::assertSame( 0.0, $disabled_xpath->evaluate( 'count(//form[input[@value="reset-database-key"]])' ) );
	}

	/** @return array<string, array{array<string, mixed>, string, list<string>}> */
	public static function file_mods_disabled_storage_cases(): array {
		return array(
			'setup' => array(
				array(
					'status'              => 'setup_available',
					'reason_code'         => 'setup_available',
					'message'             => 'Booster can create secure encrypted secrets storage.',
					'candidate_path'      => '/private/canary/ran-booster-store.json',
					'path_source'         => 'automatic',
					'can_provision'       => false,
					'file_mods_disabled'  => true,
					'action_url'          => '/admin',
					'manual_preflight'    => 'Verify path components.',
					'directory_commands'  => array( "install -d -m 700 -- '/private/canary'" ),
					'config_alternatives' => array(
						'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/canary' );",
						'wp_cli' => '',
					),
				),
				'Set up default storage',
				array( 'create-secure-storage', 'ran-booster-create-secure-storage' ),
			),
			'adopt' => array(
				array(
					'status'              => 'storage_needs_attention',
					'reason_code'         => 'storage_directory_unavailable',
					'message'             => 'Current storage is missing.',
					'candidate_path'      => '/private/current/ran-booster-store.json',
					'path_source'         => 'automatic',
					'can_provision'       => false,
					'file_mods_disabled'  => true,
					'action_url'          => '/admin',
					'manual_preflight'    => null,
					'directory_commands'  => array(),
					'config_alternatives' => null,
					'recovery'            => array(
						'state'               => 'available',
						'message'             => 'Authenticated prior storage found.',
						'candidate_path'      => '/private/prior/ran-booster-store.json',
						'candidate_directory' => '/private/prior',
						'token'               => str_repeat( 'b', 64 ),
						'can_adopt'           => false,
						'can_reset'           => false,
						'reset_confirmation'  => null,
					),
				),
				'Reconnect existing storage',
				array( 'adopt-secure-storage', 'recovery_token' ),
			),
			'reset' => array(
				array(
					'status'              => 'storage_needs_attention',
					'reason_code'         => 'storage_file_missing',
					'message'             => 'Storage file is missing.',
					'candidate_path'      => '/private/current/ran-booster-store.json',
					'path_source'         => 'automatic',
					'can_provision'       => false,
					'file_mods_disabled'  => true,
					'action_url'          => '/admin',
					'manual_preflight'    => null,
					'directory_commands'  => array(),
					'config_alternatives' => null,
					'recovery'            => array(
						'state'               => 'reset_available',
						'message'             => 'One storage half is missing.',
						'candidate_path'      => null,
						'candidate_directory' => null,
						'token'               => null,
						'can_adopt'           => false,
						'can_reset'           => false,
						'reset_confirmation'  => 'RESET STORAGE',
					),
				),
				'Reset credential storage',
				array( 'reset-empty-storage', 'reset_confirmation' ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param list<string>         $forbidden
	 */
	#[DataProvider( 'file_mods_disabled_storage_cases' )]
	public function test_storage_view_omits_mutation_forms_and_nonces_when_file_mods_disabled(
		array $payload,
		string $disabled_button_label,
		array $forbidden
	): void {
		$html  = $this->render_view( null, $payload );
		$xpath = $this->storage_xpath( $html );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="' . $disabled_button_label . '"])' )
		);
		foreach ( $forbidden as $token ) {
			self::assertStringNotContainsString( $token, $html );
		}
	}

	public function test_overview_presentations_never_render_inline_storage_mutations_or_leak_unconfirmed_paths(): void {
		foreach ( array( 'onboarding', 'dashboard' ) as $view ) {
			$html = $this->render_view(
				null,
				null,
				array(
					'view'            => $view,
					'plugins_url'     => '/plugins',
					'themes_url'      => '/themes',
					'activity_url'    => '/activity',
					'storage_summary' => array(
						'status'             => 'setup_available',
						'message'            => 'Pathless storage status.',
						'url'                => '/settings#ran-booster-storage',
						'file_mods_disabled' => false,
					),
				)
			);
			foreach ( array( 'create-secure-storage', 'adopt-secure-storage', 'reset-empty-storage', '/private/canary' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $html, $view );
			}
			self::assertStringContainsString( 'value="ran-booster-overview-presentation"', $html, $view );
			self::assertStringContainsString( 'href="/settings#ran-booster-storage"', $html, $view );
		}

		// Unconfirmed storage states on Settings never expose candidate paths or setup controls.
		foreach ( array( 'pending_verification', 'unsupported' ) as $status ) {
			$html = $this->render_storage_status( $status, 'automatic' );
			self::assertStringNotContainsString( '/private/canary/ran-booster-store.json', $html, $status );
			self::assertStringNotContainsString( 'Set up default storage', $html, $status );
		}

		// Failed or pending storage on Onboarding never renders a premature success state.
		foreach ( array( 'pending_verification', 'manual_required', 'storage_needs_attention', 'unsupported' ) as $status ) {
			$xpath = $this->storage_xpath(
				$this->render_view(
					null,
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

		// Missing storage status renders unavailable even with complete inventory; attention is dashboard-only.
		$onboarding_attention = $this->storage_xpath(
			$this->render_view(
				null,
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
		self::assertSame( 0.0, $onboarding_attention->evaluate( 'count(//*[@id="ran-booster-overview-attention"])' ) );

		$missing_storage = $this->render_view(
			null,
			null,
			array(
				'view'            => 'dashboard',
				'inventory'       => array(
					'plugins'  => 0,
					'themes'   => 0,
					'complete' => true,
				),
				'storage_summary' => null,
				'plugins_url'     => '/plugins',
				'themes_url'      => '/themes',
				'activity_url'    => '/activity',
			)
		);
		self::assertStringContainsString( 'Secure credential storage status is unavailable.', $missing_storage );
	}

	public function test_overview_providers_card_surfaces_bundled_github_recovery_guidance_and_preserves_clean_empty_state(): void {
		$clean_empty = $this->render_view(
			array(),
			null,
			array(
				'view'               => 'dashboard',
				'plugins_url'        => '/plugins',
				'themes_url'         => '/themes',
				'activity_url'       => '/activity',
				'provider_summaries' => array(),
			)
		);
		self::assertStringContainsString( 'No provider settings are currently available.', $clean_empty );
		self::assertStringNotContainsString( '<code>composer install</code>', $clean_empty );

		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $registry, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $registry, true );
		$notice = new GitHubSupplierNotice( $registry );
		self::assertTrue( GitHubSupplierNotice::bundled_failure_active() );

		$bundled_empty = $this->render_view(
			array(),
			null,
			array(
				'view'               => 'dashboard',
				'plugins_url'        => '/plugins',
				'themes_url'         => '/themes',
				'activity_url'       => '/activity',
				'provider_summaries' => array(),
			)
		);
		self::assertStringContainsString( 'No Git provider is available because Booster’s GitHub module could not load.', $bundled_empty );
		self::assertStringContainsString( 'published release archive', $bundled_empty );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/plugins.php?s=RAN%20Booster">WordPress → Plugins</a>', $bundled_empty );
		self::assertStringContainsString( '<code>composer install</code>', $bundled_empty );
		self::assertStringContainsString( '<code>vendor/</code>', $bundled_empty );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Troubleshooting → Installation</a>', $bundled_empty );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=support-report">Diagnostic report</a>', $bundled_empty );
		self::assertStringNotContainsString( 'No provider settings are currently available.', $bundled_empty );

		$unadmitted_only = $this->render_view(
			null,
			null,
			array(
				'view'               => 'dashboard',
				'plugins_url'        => '/plugins',
				'themes_url'         => '/themes',
				'activity_url'       => '/activity',
				'provider_summaries' => array(
					array(
						'code'        => 'gh',
						'label'       => 'GitHub',
						'url'         => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
						'admitted'    => false,
						'message'     => $notice->sentence(),
						'source_kind' => null,
						'source_name' => null,
					),
				),
			)
		);
		self::assertStringContainsString( 'id="ran-booster-overview-attention"', $unadmitted_only );
		self::assertStringContainsString( 'Unavailable', $unadmitted_only );
		self::assertStringNotContainsString( 'Provider source unknown', $unadmitted_only );
		self::assertStringContainsString( '<code>composer install</code>', $unadmitted_only );
		self::assertStringContainsString( 'panel=installation', $unadmitted_only );
		self::assertStringContainsString( 'panel=support-report', $unadmitted_only );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => false,
		);
		try {
			$restricted = $this->render_view(
				array(),
				null,
				array(
					'view'               => 'dashboard',
					'plugins_url'        => '/plugins',
					'themes_url'         => '/themes',
					'activity_url'       => '/activity',
					'provider_summaries' => array(),
				)
			);
			self::assertStringContainsString( '<code>composer install</code>', $restricted );
			self::assertStringNotContainsString( 'panel=installation', $restricted );
			self::assertStringNotContainsString( 'plugins.php?s=RAN%20Booster', $restricted );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_repository_identity_attention_detects_conflicts_missing_ids_and_sorts_critical_first(): void {
		$conflict_attention = $this->identity_attention(
			array(
				$this->identity_package( 'gh', '/Owner/Split/', '01', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				$this->identity_package( 'gh', 'owner/split', '1', \RAN\PackageSource::RELEASE_ASSET, \RAN\Deployment\DeploymentPolicy::MANUAL ),
				$this->identity_package( 'gh', 'owner/old-name', '7', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL ),
				$this->identity_package( 'gh', 'owner/new-name', '7', \RAN\PackageSource::RELEASE_ASSET, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				$this->identity_package( 'gh', 'owner/fine', 'id ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				$this->identity_package( 'gh', 'OWNER/fine/', 'id ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				$this->identity_package( 'bb', 'owner/split', '2', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
			)
		);
		self::assertSame( 3, $conflict_attention['total'] );
		self::assertSame( array( true, false, false ), array_column( $conflict_attention['items'], 'critical' ) );
		self::assertSame(
			'/gh?panel=repositories#' . \RAN\Admin\Component\RepositoryTableRenderer::anchor( '01' ),
			$conflict_attention['items'][0]['url']
		);

		self::assertSame( 0, $this->identity_attention( array( $this->identity_package( 'gh', 'owner/repo', '1', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ) ) )['total'] );

		$missing = $this->identity_attention( array( $this->identity_package( 'gh', 'owner/legacy', ' ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL ) ) );
		self::assertSame( 'No repository ID', $missing['items'][0]['badge'] );
		self::assertFalse( $missing['items'][0]['critical'] );

		$packages    = array(
			$this->identity_package( 'gh', 'owner/manual', ' ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL ),
			$this->identity_package( 'bb', 'team/split', '1', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
			$this->identity_package( 'bb', 'team/split', '2', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL ),
			$this->identity_package( 'bb', 'team/legacy', ' ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
		);
		$prioritized = $this->identity_attention( $packages );
		self::assertSame( array( true, true, false ), array_column( $prioritized['items'], 'critical' ) );
		self::assertStringStartsWith( '/bb?panel=repositories#ran-booster-repository-', $prioritized['items'][0]['url'] );
		self::assertSame( '/gh?panel=repositories', $prioritized['items'][2]['url'] );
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
	public function test_storage_badge_projects_each_status_on_both_surfaces(
		string $status,
		string $expected_label,
		string $expected_intent
	): void {
		foreach ( array( 'overview', 'settings' ) as $surface ) {
			$html  = 'overview' === $surface
				? $this->render_view(
					null,
					null,
					array(
						'view'            => 'dashboard',
						'plugins_url'     => '/plugins',
						'themes_url'      => '/themes',
						'activity_url'    => '/activity',
						'storage_summary' => array( 'status' => $status ),
					)
				)
				: $this->render_storage_status( $status, 'automatic' );
			$xpath = $this->storage_xpath( $html );
			$hosts = $xpath->query( '//span[@data-ran-booster-storage-status]' );
			self::assertInstanceOf( \DOMNodeList::class, $hosts );
			self::assertCount( 1, $hosts );
			$host = $hosts->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $host );
			self::assertSame( $expected_label, $xpath->evaluate( 'string(.)', $host ), $surface );
			self::assertSame( $expected_intent, $host->getAttribute( 'data-ran-booster-badge-intent' ), $surface );
		}
	}

	public function test_throwing_migration_prompt_hook_discards_partial_output(): void {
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
	}

	/**
	 * The presenter's Needs attention list for credential reminders alone, with no managed packages.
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

	/**
	 * @param list<\RAN\Package> $packages
	 * @return array<string, mixed>
	 */
	private function identity_attention( array $packages ): array {
		$tabs = array(
			array(
				'key'      => 'gh',
				'label'    => 'GitHub',
				'url'      => '/gh',
				'active'   => false,
				'provider' => true,
			),
			array(
				'key'      => 'bb',
				'label'    => 'Bitbucket',
				'url'      => '/bb',
				'active'   => false,
				'provider' => true,
			),
		);
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( $packages );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_booster_themes' )->willReturn( array() );
		return ( new OnboardingPresenter() )->build_overview( $tabs, '', '', $plugins, $themes, null )['attention'];
	}

	private function identity_package( string $provider, string $repository, string $id, \RAN\PackageSource $source, \RAN\Deployment\DeploymentPolicy $policy ): \RAN\Package {
		$package = $this->createStub( \RAN\Package::class );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_provider_repository_id' )->willReturn( $id );
		$package->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( $provider, $repository, $id, 'main', false, null ) );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );

		return $package;
	}

	public function test_local_development_notice_renders_launchpad_cream_callout_with_rocket_mark(): void {
		$onboarding_local_development_notice = true;
		$onboarding                          = array(
			'provider_links'      => array(),
			'install_plugin_url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			'install_theme_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create',
			'portability_url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability',
			'documentation_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
			'troubleshooting_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		$html = (string) ob_get_clean();

		$xpath   = $this->storage_xpath( $html );
		$callout = '//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-onboarding__launchpad-callout ") and @data-ran-booster-development-safety]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $callout . ')' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $callout . '//span[contains(concat(" ", normalize-space(@class), " "), " ran-wp-ui-notice__icon ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $callout . '//span[contains(concat(" ", normalize-space(@class), " "), " ran-booster-onboarding__launchpad-mark ")]/svg[contains(concat(" ", normalize-space(@class), " "), " ran-booster-onboarding__launchpad-rocket ") and @width="20" and @height="20" and @aria-hidden="true"])' ) );
		self::assertStringContainsString( 'Nice, looks like you’re building the next big thing.', $html );
	}

	private function storage_xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		return new \DOMXPath( $document );
	}

	private function render_storage_status( string $status, string $source, string $message = 'Pathless storage status.' ): string {
		return $this->render_view(
			null,
			array(
				'status'              => $status,
				'reason_code'         => $status,
				'message'             => $message,
				'candidate_path'      => '/private/canary/ran-booster-store.json',
				'path_source'         => $source,
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
			)
		);
	}

	/**
	 * @param list<array{label: string, url: string}>|null $provider_links Provider settings links.
	 * @param array<string, mixed>|null                    $secrets_storage Protected storage setup payload.
	 * @param array<string, mixed>                         $extra Additional Overview fixture payload.
	 * @param array{key: string, message: string}|null     $secrets_storage_error Inline storage action error.
	 */
	private function render_view( ?array $provider_links = null, ?array $secrets_storage = null, array $extra = array(), ?array $secrets_storage_error = null ): string {
		$onboarding = array(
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
		$onboarding = array_merge( $onboarding, $extra );
		if ( isset( $extra['credential_expiry'] ) && ! isset( $extra['attention'] ) ) {
			$onboarding['attention'] = self::attention_for( $extra['credential_expiry'] );
		}
		if ( null !== $secrets_storage ) {
			$onboarding['secrets_storage'] = $secrets_storage;
		}
		if ( null !== $secrets_storage_error ) {
			$onboarding['secrets_storage_error'] = $secrets_storage_error;
		}

		ob_start();
		if ( null !== $secrets_storage ) {
			$credential_storage_documentation_url = $onboarding['documentation_url'] . '#ran-booster-credential-storage';
			require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		} else {
			require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		}

		return (string) ob_get_clean();
	}
}
