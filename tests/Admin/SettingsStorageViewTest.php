<?php
/**
 * Security, nonce, escaping, path-redaction, typed-reset, and file-mods view tests for Secure Storage settings.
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
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class SettingsStorageViewTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts']
		);
		parent::tearDown();
	}

	public function test_storage_forms_enforce_nonces_pathless_tokens_typed_reset_and_escaping(): void {
		// 1. Setup form: nonce-bound, escapes snippets & discarded candidates, hides unconfirmed Storage file row.
		$setup_html = $this->render_storage(
			array(
				'status'               => 'setup_available',
				'message'              => 'Booster can create secure storage.',
				'candidate_path'       => '/private/<canary>/ran-booster-store.json',
				'path_source'          => 'automatic',
				'can_provision'        => true,
				'action_url'           => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
				'manual_preflight'     => 'Verify components.',
				'directory_commands'   => array( "mkdir -p -- '/private/<canary>'", "test ! -L '/private/</textarea><script>'" ),
				'config_alternatives'  => array(
					'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/<canary>' );",
					'wp_cli' => "wp config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/private/<canary>'",
				),
				'discarded_candidates' => array(
					array(
						'directory' => '/var/www/<account>/.ran-booster/01',
						'code'      => 'rule',
						'reason'    => 'Blocked.',
						'component' => '/var/www/<shared>',
					),
				),
			)
		);
		self::assertStringContainsString( 'name="ran_booster[action]" value="create-secure-storage"', $setup_html );
		self::assertStringContainsString( 'value="ran-booster-create-secure-storage"', $setup_html );
		self::assertStringNotContainsString( '<canary>', $setup_html );
		self::assertStringNotContainsString( '<script>', $setup_html );
		self::assertStringNotContainsString( '<account>', $setup_html );
		self::assertStringNotContainsString( '<shared>', $setup_html );
		self::assertStringNotContainsString( '<dt>Storage file</dt>', $setup_html );
		self::assertStringContainsString( 'test ! -L &#039;/private/&lt;/textarea&gt;&lt;script&gt;&#039;</textarea>', $setup_html );
		self::assertStringContainsString( '/var/www/&lt;account&gt;/.ran-booster/01', $setup_html );
		self::assertStringContainsString( '/var/www/&lt;shared&gt;', $setup_html );

		// 2. Unconfirmed storage states never expose candidate paths or setup controls.
		foreach ( array( 'pending_verification', 'unsupported' ) as $status ) {
			$unconfirmed = $this->render_storage(
				array(
					'status'              => $status,
					'reason_code'         => $status,
					'message'             => 'Pathless.',
					'candidate_path'      => '/private/canary/ran-booster-store.json',
					'path_source'         => 'automatic',
					'can_provision'       => false,
					'action_url'          => '/admin',
					'manual_preflight'    => null,
					'directory_commands'  => array(),
					'config_alternatives' => null,
				)
			);
			self::assertStringNotContainsString( '/private/canary/ran-booster-store.json', $unconfirmed, $status );
			self::assertStringNotContainsString( 'Set up default storage', $unconfirmed, $status );
		}

		// 3. Adoption form uses pathless recovery token + nonce and never submits candidate_path.
		$token      = str_repeat( 'b', 64 );
		$adopt_html = $this->render_storage(
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_directory_unavailable',
				'message'             => 'Missing.',
				'candidate_path'      => '/private/.ran-booster/01/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'available',
					'message'             => 'Prior storage found.',
					'candidate_path'      => '/private/.ran-booster/02/ran-booster-store.json',
					'candidate_directory' => '/private/.ran-booster/02',
					'token'               => $token,
					'can_adopt'           => true,
				),
			)
		);
		self::assertStringContainsString( 'name="ran_booster[action]" value="adopt-secure-storage"', $adopt_html );
		self::assertStringContainsString( 'value="ran-booster-adopt-secure-storage"', $adopt_html );
		self::assertStringContainsString( 'name="ran_booster[recovery_token]" value="' . $token . '"', $adopt_html );
		self::assertStringNotContainsString( 'name="ran_booster[candidate_path]"', $adopt_html );

		// 4. Permanent reset requires typed confirmation pattern; blocked custom-path recovery omits reset controls.
		$reset_html = $this->render_storage(
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_file_missing',
				'message'             => 'File missing.',
				'candidate_path'      => '/private/.ran-booster/01/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'              => 'reset_available',
					'message'            => 'Orphaned key.',
					'can_adopt'          => false,
					'can_reset'          => true,
					'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
				),
			)
		);
		self::assertStringContainsString( 'name="ran_booster[action]" value="reset-empty-storage"', $reset_html );
		self::assertStringContainsString( 'value="ran-booster-reset-empty-storage"', $reset_html );
		self::assertStringContainsString( 'pattern="' . SecretsStorageProvisioner::RESET_CONFIRMATION . '"', $reset_html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $reset_html );

		$blocked_html = $this->render_storage(
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_file_missing',
				'message'             => 'Custom missing.',
				'candidate_path'      => '/private/custom/ran-booster-store.json',
				'path_source'         => 'manual',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'              => 'blocked',
					'message'            => 'Blocked.',
					'can_adopt'          => false,
					'can_reset'          => false,
					'reset_confirmation' => null,
				),
			)
		);
		self::assertStringContainsString( 'Storage recovery required', $blocked_html );
		self::assertStringNotContainsString( 'reset-empty-storage', $blocked_html );
	}

	public function test_key_without_path_renders_confirmation_gated_reset_database_key_errors_and_file_mods_gate(): void {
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
		$service     = new GeneralSettingsAdminService( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), secrets_storage: $provisioner );
		$status      = $provisioner->status();

		$html  = $this->render_storage( $service->storage_setup_payload( $status, '/admin', $root, true ) );
		$xpath = $this->xpath( $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@novalidate and @data-ran-booster-storage-reset-form and input[@name="ran_booster[action]" and @value="reset-database-key"] and input[@name="ran_booster[reset_confirmation]" and @required and @pattern="' . SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION . '"]]/button[@type="submit" and .="Reset database key"])' ) );
		self::assertStringContainsString( 'value="ran-booster-reset-database-key"', $html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $html );

		$invalid = $this->xpath( $this->render_storage( $service->storage_setup_payload( SecretsStorageProvisioningResult::manual_required( 'storage_reset_request_invalid', 'Invalid.' ), '/admin', $root, true ) ) );
		self::assertSame( 1.0, $invalid->evaluate( 'count(//input[@id="ran-booster-reset-confirmation" and @aria-invalid="true" and @autofocus])' ) );

		$failed = $this->xpath(
			$this->render_storage(
				$service->storage_setup_payload( SecretsStorageProvisioningResult::manual_required( 'storage_reset_failed', 'Failed.' ), '/admin', $root, true ),
				array(
					'key'     => 'storage_reset_failed',
					'message' => 'Failed <script>x</script>.',
				)
			)
		);
		self::assertSame( 1.0, $failed->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]//*[@id="ran-booster-storage-error" and @data-feedback-key="storage_reset_failed" and @role="alert"])' ) );
		self::assertStringNotContainsString( '<script>', (string) $failed->document->saveHTML() );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled = $this->xpath( $this->render_storage( $service->storage_setup_payload( $status, '/admin', $root, true ) ) );
		self::assertSame( 1.0, $disabled->evaluate( 'count(//button[@disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and .="Reset database key"])' ) );
		self::assertSame( 0.0, $disabled->evaluate( 'count(//form[input[@value="reset-database-key"]])' ) );
	}

	/** @return array<string, array{array<string, mixed>, string, list<string>}> */
	public static function file_mods_disabled_cases(): array {
		$base = array(
			'can_provision'       => false,
			'file_mods_disabled'  => true,
			'action_url'          => '/admin',
			'manual_preflight'    => null,
			'directory_commands'  => array(),
			'config_alternatives' => null,
		);
		return array(
			'setup' => array(
				$base + array(
					'status'         => 'setup_available',
					'reason_code'    => 'setup_available',
					'message'        => 'Setup.',
					'candidate_path' => '/private/c/ran-booster-store.json',
					'path_source'    => 'automatic',
				),
				'Set up default storage',
				array( 'create-secure-storage', 'ran-booster-create-secure-storage' ),
			),
			'adopt' => array(
				$base + array(
					'status'         => 'storage_needs_attention',
					'reason_code'    => 'storage_directory_unavailable',
					'message'        => 'Missing.',
					'candidate_path' => '/private/c/ran-booster-store.json',
					'path_source'    => 'automatic',
					'recovery'       => array(
						'state'               => 'available',
						'message'             => 'Found.',
						'candidate_path'      => '/private/p/ran-booster-store.json',
						'candidate_directory' => '/private/p',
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
				$base + array(
					'status'         => 'storage_needs_attention',
					'reason_code'    => 'storage_file_missing',
					'message'        => 'Missing.',
					'candidate_path' => '/private/c/ran-booster-store.json',
					'path_source'    => 'automatic',
					'recovery'       => array(
						'state'              => 'reset_available',
						'message'            => 'Missing half.',
						'can_adopt'          => false,
						'can_reset'          => false,
						'reset_confirmation' => 'RESET STORAGE',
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
	#[DataProvider( 'file_mods_disabled_cases' )]
	public function test_storage_view_omits_mutation_forms_and_nonces_when_file_mods_disabled( array $payload, string $button_label, array $forbidden ): void {
		$html  = $this->render_storage( $payload );
		$xpath = $this->xpath( $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="' . $button_label . '"])' ) );
		foreach ( $forbidden as $token ) {
			self::assertStringNotContainsString( $token, $html );
		}
	}

	/** @return array<string, array{string, string, bool, bool}> */
	public static function cli_cron_storage_path_warning_cases(): array {
		return array(
			'storage_healthy unknown'         => array( 'storage_healthy', 'unknown', true, true ),
			'path_configured unknown'         => array( 'path_configured', 'unknown', true, true ),
			'storage_healthy automatic'       => array( 'storage_healthy', 'automatic', false, false ),
			'storage_healthy manual'          => array( 'storage_healthy', 'manual', false, false ),
			'path_configured automatic'       => array( 'path_configured', 'automatic', false, true ),
			'path_configured manual'          => array( 'path_configured', 'manual', false, true ),
			'storage_needs_attention unknown' => array( 'storage_needs_attention', 'unknown', false, true ),
			'manual_required unknown'         => array( 'manual_required', 'unknown', false, true ),
		);
	}

	#[DataProvider( 'cli_cron_storage_path_warning_cases' )]
	public function test_storage_view_warns_and_opens_card_for_unknown_provenance_working_paths(
		string $status,
		string $path_source,
		bool $expect_warning,
		bool $expect_card_open
	): void {
		$html  = $this->render_storage(
			array(
				'status'              => $status,
				'reason_code'         => 'storage_needs_attention' === $status ? 'configured_path_unsafe' : '',
				'message'             => 'Secure storage status.',
				'candidate_path'      => '/private/canary-cli-cron/ran-booster-store.json',
				'path_source'         => $path_source,
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => null,
			)
		);
		$xpath = $this->xpath( $html );

		self::assertSame(
			$expect_card_open ? 1.0 : 0.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open])' )
		);

		if ( ! $expect_warning ) {
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-storage-cli-cron-warning"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-cli-cron-warning])' ) );
			if ( 'storage_needs_attention' === $status ) {
				$manual_text = trim( (string) $xpath->evaluate( 'string(//div[contains(@class,"ran-booster-onboarding__storage-manual")])' ) );
				self::assertStringContainsString( 'A server cron job that runs wp-cron.php directly with PHP will refuse a getenv() path when PHP has no document root', $manual_text );
				self::assertStringContainsString( 'before any require, computed definition, or custom PHP', $manual_text );
			}
			return;
		}

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage-cli-cron-warning" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="warning" and @data-ran-booster-storage-cli-cron-warning and not(@role)])' )
		);
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-popover-content]//*[@id="ran-booster-storage-cli-cron-warning"])' ) );
		$warning_text = trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-storage-cli-cron-warning"])' ) );
		self::assertStringContainsString( 'Some server cron jobs will refuse this storage path', $warning_text );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $warning_text );
		self::assertStringContainsString( 'wp-config.php', $warning_text );
		self::assertStringContainsString( 'wp-cron.php', $warning_text );
		self::assertStringContainsString( 'plain text', $warning_text );
		self::assertStringContainsString( 'before any require, computed definition, or custom PHP', $warning_text );
		self::assertStringNotContainsString( 'WP-CLI', $warning_text );
		self::assertStringNotContainsString( 'canary-cli-cron', $warning_text );

		// Ensure no duplicate id attributes exist anywhere in the rendered card (including alongside the pre-deletion warning).
		$id_nodes = $xpath->query( '//*[@id]' );
		self::assertInstanceOf( \DOMNodeList::class, $id_nodes );
		$seen_ids = array();
		foreach ( $id_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			$id = $node->getAttribute( 'id' );
			self::assertArrayNotHasKey( $id, $seen_ids, 'Duplicate id attribute rendered: ' . $id );
			$seen_ids[ $id ] = true;
		}
	}

	public function test_settings_view_links_unavailable_storage_status_only_for_authorized_admins(): void {
		$render = static function ( array $capabilities ): string {
			$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
			$secrets_storage                          = null;
			$credential_storage_documentation_url     = 'https://example.test/docs#ran-booster-credential-storage';
			$general_settings                         = array();
			$general_token                            = 'tok';
			$general_feedback                         = null;
			$general_errors                           = array();
			$general_attempted                        = array();
			$github_visibility                        = array(
				'hidden'   => false,
				'eligible' => false,
				'reason'   => '',
			);
			$core_update_status                       = array();
			$check_available                          = false;
			$native_update_url                        = null;
			$development_site                         = false;
			$site_address                             = 'https://example.test';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/settings.php';
			return (string) ob_get_clean();
		};
		try {
			$allowed = $render( array( 'manage_options' => true ) );
			self::assertStringContainsString( 'Storage status is unavailable. No setup or recovery action has been performed. Check <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation#ran-booster-installation-storage">Troubleshooting → Installation</a> for storage details and next steps.', $allowed );
			$denied = $render( array( 'manage_options' => false ) );
			self::assertStringContainsString( 'Storage status is unavailable. No setup or recovery action has been performed. Check Troubleshooting → Installation for storage details and next steps.', $denied );
			self::assertStringNotContainsString( 'panel=installation', $denied );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	private function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		return new \DOMXPath( $document );
	}

	/**
	 * @param array<string, mixed>                     $secrets_storage
	 * @param array{key: string, message: string}|null $secrets_storage_error
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Caller-bound variables read by views/settings-storage.php.
	private function render_storage( array $secrets_storage, ?array $secrets_storage_error = null ): string {
		$credential_storage_documentation_url = 'https://example.test/docs#ran-booster-credential-storage';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		return (string) ob_get_clean();
	}
}
