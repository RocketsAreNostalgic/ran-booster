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
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\DomXPathTrait;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

/** Nonce, escaping, path-redaction, typed-reset, DISALLOW_FILE_MODS, and capability contracts for Secure Storage views. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class SettingsStorageViewTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;

	private const array BASE_STORAGE = array(
		'candidate_path'      => '/private/.ran-booster/01/ran-booster-store.json',
		'path_source'         => 'automatic',
		'can_provision'       => false,
		'action_url'          => '/admin',
		'manual_preflight'    => null,
		'directory_commands'  => array(),
		'config_alternatives' => null,
	);

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_test_capabilities']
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
		self::assert_contains_all(
			$setup_html,
			array(
				'name="ran_booster[action]" value="create-secure-storage"',
				'value="ran-booster-create-secure-storage"',
				'test ! -L &#039;/private/&lt;/textarea&gt;&lt;script&gt;&#039;</textarea>',
				'/var/www/&lt;account&gt;/.ran-booster/01',
				'/var/www/&lt;shared&gt;',
			)
		);
		self::assert_omits_all( $setup_html, array( '<canary>', '<script>', '<account>', '<shared>', '<dt>Storage file</dt>' ) );

		// 2. Unconfirmed storage states never expose candidate paths or setup controls.
		foreach ( array( 'pending_verification', 'unsupported' ) as $status ) {
			$unconfirmed = $this->render_storage(
				array(
					'status'         => $status,
					'reason_code'    => $status,
					'message'        => 'Pathless.',
					'candidate_path' => '/private/canary/ran-booster-store.json',
				)
			);
			self::assert_omits_all( $unconfirmed, array( '/private/canary/ran-booster-store.json', 'Set up default storage' ), $status );
		}

		// 3. Adoption form uses pathless recovery token + nonce and never submits candidate_path.
		$token      = str_repeat( 'b', 64 );
		$adopt_html = $this->render_storage(
			array(
				'status'      => 'storage_needs_attention',
				'reason_code' => 'storage_directory_unavailable',
				'message'     => 'Missing.',
				'recovery'    => array(
					'state'               => 'available',
					'message'             => 'Prior storage found.',
					'candidate_path'      => '/private/.ran-booster/02/ran-booster-store.json',
					'candidate_directory' => '/private/.ran-booster/02',
					'token'               => $token,
					'can_adopt'           => true,
				),
			)
		);
		self::assert_contains_all(
			$adopt_html,
			array(
				'name="ran_booster[action]" value="adopt-secure-storage"',
				'value="ran-booster-adopt-secure-storage"',
				'name="ran_booster[recovery_token]" value="' . $token . '"',
			)
		);
		self::assertStringNotContainsString( 'name="ran_booster[candidate_path]"', $adopt_html );

		// 4. Permanent reset requires typed confirmation pattern; blocked custom-path recovery omits reset controls.
		$reset_html = $this->render_storage(
			array(
				'status'      => 'storage_needs_attention',
				'reason_code' => 'storage_file_missing',
				'message'     => 'File missing.',
				'recovery'    => array(
					'state'              => 'reset_available',
					'message'            => 'Orphaned key.',
					'can_adopt'          => false,
					'can_reset'          => true,
					'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
				),
			)
		);
		self::assert_contains_all(
			$reset_html,
			array(
				'name="ran_booster[action]" value="reset-empty-storage"',
				'value="ran-booster-reset-empty-storage"',
				'pattern="' . SecretsStorageProvisioner::RESET_CONFIRMATION . '"',
			)
		);
		self::assertStringNotContainsString( 'adopt-secure-storage', $reset_html );

		$blocked_html = $this->render_storage(
			array(
				'status'         => 'storage_needs_attention',
				'reason_code'    => 'storage_file_missing',
				'message'        => 'Custom missing.',
				'candidate_path' => '/private/custom/ran-booster-store.json',
				'path_source'    => 'manual',
				'recovery'       => array(
					'state'              => 'blocked',
					'message'            => 'Blocked.',
					'can_adopt'          => false,
					'can_reset'          => false,
					'reset_confirmation' => null,
				),
			)
		);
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
		$render      = fn ( SecretsStorageProvisioningResult $result, ?string $error_key = null, ?string $error_message = null ): string => $this->render_storage(
			$service->storage_setup_payload( $result, '/admin', $root, true ),
			null === $error_key ? null : array(
				'key'     => $error_key,
				'message' => (string) $error_message,
			)
		);

		$html  = $render( $status );
		$xpath = self::dom_xpath( $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@novalidate and @data-ran-booster-storage-reset-form and input[@name="ran_booster[action]" and @value="reset-database-key"] and input[@name="ran_booster[reset_confirmation]" and @required and @pattern="' . SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION . '"]]/button[@type="submit"])' ) );
		self::assertStringContainsString( 'value="ran-booster-reset-database-key"', $html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $html );

		$invalid = self::dom_xpath( $render( SecretsStorageProvisioningResult::manual_required( 'storage_reset_request_invalid', 'Invalid.' ) ) );
		self::assertSame( 1.0, $invalid->evaluate( 'count(//input[@id="ran-booster-reset-confirmation" and @aria-invalid="true" and @autofocus])' ) );

		$failed = self::dom_xpath( $render( SecretsStorageProvisioningResult::manual_required( 'storage_reset_failed', 'Failed.' ), 'storage_reset_failed', 'Failed <script>x</script>.' ) );
		self::assertSame( 1.0, $failed->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]//*[@id="ran-booster-storage-error" and @data-feedback-key="storage_reset_failed" and @role="alert"])' ) );
		self::assertStringNotContainsString( '<script>', (string) $failed->document->saveHTML() );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled = self::dom_xpath( $render( $status ) );
		self::assertSame( 1.0, $disabled->evaluate( 'count(//button[@disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason"])' ) );
		self::assertSame( 0.0, $disabled->evaluate( 'count(//form[input[@value="reset-database-key"]])' ) );
	}

	/** @return array<string, array{array<string, mixed>, list<string>}> */
	public static function file_mods_disabled_cases(): array {
		$base = array(
			'file_mods_disabled' => true,
			'candidate_path'     => '/private/c/ran-booster-store.json',
		);
		return array(
			'setup' => array(
				$base + array(
					'status'      => 'setup_available',
					'reason_code' => 'setup_available',
					'message'     => 'Setup.',
				),
				array( 'create-secure-storage', 'ran-booster-create-secure-storage' ),
			),
			'adopt' => array(
				$base + array(
					'status'      => 'storage_needs_attention',
					'reason_code' => 'storage_directory_unavailable',
					'message'     => 'Missing.',
					'recovery'    => array(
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
				array( 'adopt-secure-storage', 'recovery_token' ),
			),
			'reset' => array(
				$base + array(
					'status'      => 'storage_needs_attention',
					'reason_code' => 'storage_file_missing',
					'message'     => 'Missing.',
					'recovery'    => array(
						'state'              => 'reset_available',
						'message'            => 'Missing half.',
						'can_adopt'          => false,
						'can_reset'          => false,
						'reset_confirmation' => 'RESET STORAGE',
					),
				),
				array( 'reset-empty-storage', 'reset_confirmation' ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param list<string>         $forbidden
	 */
	#[DataProvider( 'file_mods_disabled_cases' )]
	public function test_storage_view_omits_mutation_forms_and_nonces_when_file_mods_disabled( array $payload, array $forbidden ): void {
		$html = $this->render_storage( $payload );
		self::assertSame( 1.0, self::dom_xpath( $html )->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason"])' ) );
		self::assert_omits_all( $html, $forbidden );
	}

	/** @return array<string, array{string, string, bool, bool}> */
	public static function cli_cron_storage_path_warning_cases(): array {
		return array(
			'storage_healthy unknown'         => array( 'storage_healthy', 'unknown', true, true ),
			'path_configured unknown'         => array( 'path_configured', 'unknown', true, true ),
			'storage_healthy automatic'       => array( 'storage_healthy', 'automatic', false, false ),
			'storage_needs_attention unknown' => array( 'storage_needs_attention', 'unknown', false, true ),
		);
	}

	#[DataProvider( 'cli_cron_storage_path_warning_cases' )]
	public function test_storage_view_warns_and_redacts_path_for_unknown_provenance_working_paths(
		string $status,
		string $path_source,
		bool $expect_warning,
		bool $expect_card_open
	): void {
		$xpath = self::dom_xpath(
			$this->render_storage(
				array(
					'status'         => $status,
					'reason_code'    => 'storage_needs_attention' === $status ? 'configured_path_unsafe' : '',
					'message'        => 'Secure storage status.',
					'candidate_path' => '/private/canary-cli-cron/ran-booster-store.json',
					'path_source'    => $path_source,
					'recovery'       => null,
				)
			)
		);
		self::assertSame( $expect_card_open ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open])' ) );
		self::assertSame( $expect_warning ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage-cli-cron-warning" and @data-ran-booster-storage-cli-cron-warning and not(@role)])' ) );
		if ( $expect_warning ) {
			self::assertStringNotContainsString( 'canary-cli-cron', trim( (string) $xpath->evaluate( 'string(//div[@id="ran-booster-storage-cli-cron-warning"])' ) ) );
		}
	}

	public function test_settings_view_links_unavailable_storage_status_only_for_authorized_admins(): void {
		$render = static function ( bool $can_manage ): string {
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => $can_manage );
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
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=installation#ran-booster-installation-storage', $render( true ) );
		self::assertStringNotContainsString( 'panel=installation', $render( false ) );
	}

	public function test_storage_guidance_popovers_inline_code_and_aria_describedby_contracts(): void {
		$assert_describedby_outside_popovers = static function ( \DOMXPath $xpath, string $context ): void {
			$nodes = $xpath->query( '//*[@aria-describedby]' );
			self::assertInstanceOf( \DOMNodeList::class, $nodes, $context );
			foreach ( $nodes as $node ) {
				self::assertInstanceOf( \DOMElement::class, $node, $context );
				$target_ids = preg_split( '/\s+/', trim( $node->getAttribute( 'aria-describedby' ) ) );
				foreach ( is_array( $target_ids ) ? $target_ids : array() as $target_id ) {
					if ( '' === $target_id ) {
						continue;
					}
					self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $target_id . '"])' ), "{$context}: missing #{$target_id}" );
					self::assertSame( 0.0, $xpath->evaluate( 'count(//details[@data-ran-booster-popover]//*[@id="' . $target_id . '"])' ), "{$context}: #{$target_id} must not live inside a Popover" );
				}
			}
		};

		// 1. Healthy automatic storage: 1-line cue + Popover, calm delete note, zero warning banner, inline <code> in Popover.
		$healthy = self::dom_xpath(
			$this->render_storage(
				array(
					'status'      => 'storage_healthy',
					'reason_code' => '',
					'message'     => 'Storage is healthy.',
				)
			)
		);
		self::assertSame( 0.0, $healthy->evaluate( 'count(//*[@data-ran-booster-ui-notice-intent="warning"])' ) );
		self::assertSame( 1.0, $healthy->evaluate( 'count(//div[@data-ran-booster-storage-placement-guidance]/p[@class="description" and normalize-space(.)="Placed automatically for standard hosting layouts."])' ) );
		self::assertSame( 1.0, $healthy->evaluate( 'count(//div[@data-ran-booster-storage-placement-guidance]/details[@data-ran-booster-popover]/summary/span[@class="screen-reader-text" and normalize-space(.)="About automatic placement"])' ) );
		self::assertSame( 4.0, $healthy->evaluate( 'count(//div[@data-ran-booster-storage-placement-guidance]//div[@data-ran-booster-popover-content]//code[@class="ran-booster-onboarding__storage-inline"])' ) );
		self::assertSame( 1.0, $healthy->evaluate( 'count(//p[@id="ran-booster-storage-shared-path-warning" and contains(@class, "ran-booster-onboarding__storage-delete-note")])' ) );
		$assert_describedby_outside_popovers( $healthy, 'healthy' );

		// 2. Setup available merges hosting layout into existing setup Popover without standalone placement paragraph.
		$setup = self::dom_xpath(
			$this->render_storage(
				array(
					'status'        => 'setup_available',
					'reason_code'   => 'setup_available',
					'message'       => 'Setup available.',
					'can_provision' => true,
				)
			)
		);
		self::assertSame( 0.0, $setup->evaluate( 'count(//*[@data-ran-booster-storage-placement-guidance])' ) );
		self::assertSame( 2.0, $setup->evaluate( 'count(//form[input[@value="create-secure-storage"]]//div[@data-ran-booster-popover-content]/p)' ) );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', (string) $setup->evaluate( 'string(//form[input[@value="create-secure-storage"]]//div[@data-ran-booster-popover-content])' ) );
		$assert_describedby_outside_popovers( $setup, 'setup' );

		// 3. Reset recovery keeps Blueprint consequence visible inline and moves transfer details to Popover.
		$reset = self::dom_xpath(
			$this->render_storage(
				array(
					'status'      => 'storage_needs_attention',
					'reason_code' => 'storage_file_missing',
					'message'     => 'Missing.',
					'recovery'    => array(
						'state'              => 'reset_available',
						'message'            => 'Orphaned key.',
						'can_adopt'          => false,
						'can_reset'          => true,
						'reset_confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
					),
				)
			)
		);
		self::assertSame( 1.0, $reset->evaluate( 'count(//p[@class="description" and normalize-space(.)="A Transporter Blueprint is not a complete credential backup and never contains webhook secrets."])' ) );
		self::assertSame( 1.0, $reset->evaluate( 'count(//details[@data-ran-booster-popover]/summary/span[@class="screen-reader-text" and normalize-space(.)="What a Blueprint transfers"])' ) );
		$assert_describedby_outside_popovers( $reset, 'reset' );

		// 4. Manual override keeps wp-cron.php caveat visible inline and moves placement mechanics into Popover.
		$manual = self::dom_xpath(
			$this->render_storage(
				array(
					'status'      => 'manual_required',
					'reason_code' => 'automatic_path_unavailable',
					'message'     => 'Manual setup required.',
				)
			)
		);
		self::assertSame( 1.0, $manual->evaluate( 'count(//details[@data-ran-booster-popover]/summary/span[@class="screen-reader-text" and normalize-space(.)="About automatic placement"])' ) );
		self::assertSame( 1.0, $manual->evaluate( 'count(//details[@data-ran-booster-popover]/summary/span[@class="screen-reader-text" and normalize-space(.)="Why wp-config.php placement matters"])' ) );
		self::assertSame( 1.0, $manual->evaluate( 'count(//p[@class="description" and contains(normalize-space(.), "If you run wp-cron.php from server cron, define a literal path near the top of wp-config.php.")])' ) );
		$assert_describedby_outside_popovers( $manual, 'manual' );
	}

	/**
	 * @param array<string, mixed>                     $secrets_storage
	 * @param array{key: string, message: string}|null $secrets_storage_error
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Caller-bound variables read by views/settings-storage.php.
	private function render_storage( array $secrets_storage, ?array $secrets_storage_error = null ): string {
		$secrets_storage                      = array_merge( self::BASE_STORAGE, $secrets_storage );
		$credential_storage_documentation_url = 'https://example.test/docs#ran-booster-credential-storage';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		return (string) ob_get_clean();
	}
}
