<?php
/**
 * Rendered-DOM tests for the Settings secure credential storage view across states.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

final class SettingsStorageViewTest extends TestCase {

	private const DOCUMENTATION_URL  = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage';
	private const OVERRIDE_URL       = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-manual-storage-override';
	private const ACTION_URL         = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
	private const PLACEMENT_GUIDANCE = 'Automatic placement supports standard hosting layouts outside DOCUMENT_ROOT, ABSPATH, and standard webroot names (public_html, htdocs, www, httpdocs, public, web, html). On custom-named nested virtual hosts, set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR explicitly in wp-config.php.';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts']
		);

		parent::tearDown();
	}

	public function test_setup_available_renders_calm_neutral_card_in_ordered_sequence_with_single_manual_route(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$root    = (string) realpath( dirname( __DIR__, 2 ) );
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			self::ACTION_URL,
			$root
		);
		$html    = $this->render_storage( $payload );
		$xpath   = $this->xpath( $html );

		// State: heading + neutral badge (intent="none"), open card, matching Onboarding wording.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="setup_available"]/details[@open])' ) );
		self::assertSame(
			'Secure credential storage',
			$xpath->evaluate( 'string(//div[@id="ran-booster-storage"]/details/summary//span[@class="ran-booster-troubleshooting__entry-title"])' )
		);
		self::assertSame(
			'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.',
			$xpath->evaluate( 'string(//div[@id="ran-booster-storage"]/details/summary//span[@class="ran-booster-troubleshooting__entry-description"])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/summary//span[@data-ran-booster-storage-status="setup_available" and @data-ran-booster-badge-intent="none" and contains(@class,"is-none-intent") and .="Setup available"])' )
		);

		// Clean body sequence: primary action -> visible placement guidance -> optional manual disclosure -> learn-more link.
		$children = $xpath->query( '//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/*' );
		self::assertInstanceOf( \DOMNodeList::class, $children );
		self::assertCount( 4, $children );

		$first  = $children->item( 0 );
		$second = $children->item( 1 );
		$third  = $children->item( 2 );
		$fourth = $children->item( 3 );
		self::assertInstanceOf( \DOMElement::class, $first );
		self::assertInstanceOf( \DOMElement::class, $second );
		self::assertInstanceOf( \DOMElement::class, $third );
		self::assertInstanceOf( \DOMElement::class, $fourth );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes tagName.
		self::assertSame( 'form', $first->tagName );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes tagName.
		self::assertSame( 'p', $second->tagName );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes tagName.
		self::assertSame( 'div', $third->tagName );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes tagName.
		self::assertSame( 'p', $fourth->tagName );

		// Primary action with non-blocking background popover (zero IDs inside popover).
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/form[1][input[@name="ran_booster[action]" and @value="create-secure-storage"]]/button[@type="submit" and .="Set up default storage"])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]//form[1]//div[@data-ran-booster-popover-content]/p[starts-with(.,"Booster checks a private location")])' )
		);
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]//form[1]//div[@data-ran-booster-popover-content]//*[contains(.,"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR")])' )
		);
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]//div[@data-ran-booster-popover-content]//*[@id])' )
		);

		// Decision-affecting custom-vhost placement guidance renders once, visibly outside both closed disclosures.
		self::assertSame( 1, substr_count( $html, self::PLACEMENT_GUIDANCE ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]/div[@data-ran-booster-ui-disclosure-content]/p[@class="description" and @data-ran-booster-storage-placement-guidance and .="' . self::PLACEMENT_GUIDANCE . '" and not(ancestor::details[not(@open)])])' )
		);

		// Optional manual route: closed Custom setup instructions disclosure carrying privacy guidance and copy-paste snippets.
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/div[1][@data-ran-booster-ui-disclosure="settings-storage"]/details[not(@open) and summary[.="Custom setup instructions"]])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/p[@class="description" and contains(.,"When you configure credential storage yourself, you are responsible for keeping it private.")])' )
		);
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/p[@data-ran-booster-storage-placement-guidance])' )
		);
		self::assertStringContainsString( 'define( &#039;RAN_BOOSTER_ENCRYPTED_SECRETS_DIR&#039;, &#039;/private/.ran-booster/0123456789abcdef&#039; );', $html );
		self::assertStringContainsString( 'aria-label="Copy WP-CLI command"', $html );

		// One manual route, not two: learn-more link only, no Manual storage override docs link.
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' )
		);
		self::assertSame(
			self::DOCUMENTATION_URL,
			$xpath->evaluate( 'string(//p[@class="ran-booster-onboarding__storage-documentation"]/a[1]/@href)' )
		);
		self::assertSame(
			'Learn how Booster manages credentials and keys',
			$xpath->evaluate( 'string(//p[@class="ran-booster-onboarding__storage-documentation"]/a[1])' )
		);
		self::assertStringNotContainsString( 'Manual storage override', $html );
		self::assertStringNotContainsString( self::OVERRIDE_URL, $html );
		self::assertStringNotContainsString( 'Diagnostic code:', $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"])' ) );
	}

	public function test_setup_available_with_file_mods_disabled_disables_button_and_keeps_truthful_copy(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$root    = (string) realpath( dirname( __DIR__, 2 ) );
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			self::ACTION_URL,
			$root
		);
		$html    = $this->render_storage( $payload );
		$xpath   = $this->xpath( $html );

		self::assertSame(
			'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.',
			$xpath->evaluate( 'string(//div[@id="ran-booster-storage"]/details/summary//span[@class="ran-booster-troubleshooting__entry-description"])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//span[@data-ran-booster-storage-status="setup_available" and @data-ran-booster-badge-intent="none"])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//p[@id="ran-booster-storage-file-mods-reason" and @data-ran-booster-storage-file-mods-reason and .="This site does not allow file changes, so Booster cannot change its secure storage."])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and .="Set up default storage"])' )
		);
		self::assertStringNotContainsString( 'create-secure-storage', $html );
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/p[@class="description" and contains(.,"When you configure credential storage yourself, you are responsible for keeping it private.")])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details[not(@open) and summary[.="Manual setup instructions"]])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/p[@class="description" and contains(.,"When you configure credential storage yourself, you are responsible for keeping it private.")])' )
		);
		self::assertSame(
			1,
			substr_count( $html, 'When you configure credential storage yourself, you are responsible for keeping it private.' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/p[@data-ran-booster-storage-placement-guidance and .="' . self::PLACEMENT_GUIDANCE . '"])' )
		);
		self::assertStringNotContainsString( 'Manual storage override', $html );
	}

	public function test_pending_verification_renders_informational_badge_without_setup_or_facts(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::pending_verification( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			self::ACTION_URL
		);
		$html    = $this->render_storage( $payload );
		$xpath   = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="pending_verification"]/details[@open])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//span[@data-ran-booster-storage-status="pending_verification" and @data-ran-booster-badge-intent="informational" and .="Verification pending"])' )
		);
		self::assertSame(
			'WordPress must reload before the encrypted secrets path can be trusted.',
			$xpath->evaluate( 'string(//span[@class="ran-booster-troubleshooting__entry-description"])' )
		);
		self::assertStringNotContainsString( 'Set up default storage', $html );
		self::assertStringNotContainsString( 'Diagnostic code:', $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' ) );
	}

	public function test_path_configured_renders_neutral_badge_open_card_and_facts_with_first_credential_note(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::path_configured(
				'/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			self::ACTION_URL
		);
		$html    = $this->render_storage( $payload );
		$xpath   = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="path_configured"]/details[@open])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//span[@data-ran-booster-storage-status="path_configured" and @data-ran-booster-badge-intent="none" and .="Path configured"])' )
		);
		self::assertSame( 1.0, $xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertStringContainsString( 'Booster default', $html );
		self::assertStringContainsString( 'The encrypted file and its separate database key are created when you save the first credential.', $html );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//p[@data-ran-booster-storage-placement-guidance and .="' . self::PLACEMENT_GUIDANCE . '"])' )
		);
		self::assertStringNotContainsString( 'Set up default storage', $html );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' ) );
	}

	public function test_storage_healthy_rests_closed_with_stable_badge_facts_and_both_docs_links(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_healthy(
				'/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			self::ACTION_URL
		);
		$html    = $this->render_storage( $payload );
		$xpath   = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="storage_healthy"]/details[not(@open)])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//span[@data-ran-booster-storage-status="storage_healthy" and @data-ran-booster-badge-intent="stable" and .="Healthy"])' )
		);
		self::assertSame( 1.0, $xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertStringContainsString( 'Credentials are encrypted in this file; the key is stored separately.', $html );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//p[@data-ran-booster-storage-placement-guidance and .="' . self::PLACEMENT_GUIDANCE . '"])' )
		);
		self::assertStringNotContainsString( 'When you configure credential storage yourself', $html );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' ) );
		self::assertStringContainsString( 'Manual storage override', $html );
	}

	public function test_manual_path_source_keeps_self_configuration_privacy_warning_visible_on_card(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_healthy(
				'/private/.ran-booster/custom/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL
			),
			self::ACTION_URL
		);
		$html    = $this->render_storage( $payload );
		$xpath   = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="storage_healthy"]/details[not(@open)])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/p[@class="description" and contains(.,"When you configure credential storage yourself, you are responsible for keeping it private.")])' )
		);
		self::assertStringContainsString( 'Configured path', $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//p[@data-ran-booster-storage-placement-guidance])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' ) );
	}

	public function test_storage_needs_attention_preserves_diagnostic_code_override_disclosure_and_recovery_safeguards(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$root   = (string) realpath( dirname( __DIR__, 2 ) );
		$result = SecretsStorageProvisioningResult::storage_needs_attention(
			'/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
			SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
			'storage_file_missing',
			'The encrypted file is missing.'
		);

		// 1. Automatic adoption recovery.
		$adopt_token = str_repeat( 'a', 64 );
		$adopt_html  = $this->render_storage(
			( new SecretsStorageSetupPresenter() )->build(
				$result,
				self::ACTION_URL,
				$root,
				true,
				array(
					'state'          => 'available',
					'message'        => 'Authenticated prior storage found.',
					'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
					'token'          => $adopt_token,
					'confirmation'   => null,
				)
			)
		);
		$adopt_xpath = $this->xpath( $adopt_html );

		self::assertSame( 1.0, $adopt_xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="storage_file_missing"]/details[@open])' ) );
		self::assertSame( 1.0, $adopt_xpath->evaluate( 'count(//span[@data-ran-booster-storage-status="storage_needs_attention" and @data-ran-booster-badge-intent="medium" and .="Storage needs attention"])' ) );
		self::assertStringContainsString( '<strong>Diagnostic code:</strong> <code>storage_file_missing</code>', $adopt_html );
		self::assertStringContainsString( 'When you configure credential storage yourself, you are responsible for keeping it private.', $adopt_html );
		self::assertSame( 1.0, $adopt_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="adopt-secure-storage"] and input[@name="ran_booster[recovery_token]" and @value="' . $adopt_token . '"]]/button[@type="submit" and .="Adopt existing storage"])' ) );
		self::assertSame( 1.0, $adopt_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details[@open and summary[.="Use a different storage location"]])' ) );
		self::assertSame( 1.0, $adopt_xpath->evaluate( 'count(//p[@data-ran-booster-storage-placement-guidance and .="' . self::PLACEMENT_GUIDANCE . '"])' ) );
		self::assertSame( 1.0, $adopt_xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertSame( 2.0, $adopt_xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' ) );

		// 2. Manual adoption copy-paste fallback when wp-config.php is not writable (#1499).
		$manual_adopt_html = $this->render_storage(
			( new SecretsStorageSetupPresenter() )->build(
				$result,
				self::ACTION_URL,
				$root,
				true,
				array(
					'state'          => 'manual_required',
					'message'        => 'wp-config.php is not writable by PHP.',
					'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
					'token'          => null,
					'confirmation'   => null,
				)
			)
		);
		self::assertStringContainsString( 'Update the constant in wp-config.php to adopt this verified storage path:', $manual_adopt_html );
		self::assertStringContainsString( 'aria-label="Copy adoption wp-config.php line"', $manual_adopt_html );
		self::assertStringContainsString( 'aria-label="Copy adoption WP-CLI command"', $manual_adopt_html );

		// 3. Permanent reset with typed confirmation.
		$reset_html  = $this->render_storage(
			( new SecretsStorageSetupPresenter() )->build(
				$result,
				self::ACTION_URL,
				$root,
				true,
				array(
					'state'          => 'reset_available',
					'message'        => 'An orphaned database key was found.',
					'candidate_path' => null,
					'token'          => null,
					'confirmation'   => SecretsStorageProvisioner::RESET_CONFIRMATION,
				)
			)
		);
		$reset_xpath = $this->xpath( $reset_html );
		self::assertSame( 1.0, $reset_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="reset-empty-storage"] and input[@name="ran_booster[reset_confirmation]" and @required and @pattern="' . SecretsStorageProvisioner::RESET_CONFIRMATION . '"]]/button[@type="submit" and .="Reset credential storage"])' ) );
		self::assertStringContainsString( 'Permanent reset:', $reset_html );
	}

	public function test_manual_required_renders_copy_paste_define_and_wp_cli_fallback_or_discarded_candidates(): void {
		$root = (string) realpath( dirname( __DIR__, 2 ) );

		// Checked private path when wp-config.php is not writable: open copy-paste define + WP-CLI.
		$with_candidate_html  = $this->render_storage(
			( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::manual_required(
					'wp_config_not_writable',
					'wp-config.php is not writable by PHP. Add the checked path manually to wp-config.php.',
					'/private/.ran-booster/0123456789abcdef/ran-booster-store.json'
				),
				self::ACTION_URL,
				$root
			)
		);
		$with_candidate_xpath = $this->xpath( $with_candidate_html );

		self::assertSame( 1.0, $with_candidate_xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="wp_config_not_writable"]/details[@open])' ) );
		self::assertSame( 1.0, $with_candidate_xpath->evaluate( 'count(//span[@data-ran-booster-storage-status="manual_required" and @data-ran-booster-badge-intent="medium" and .="Needs attention"])' ) );
		self::assertStringContainsString( '<strong>Diagnostic code:</strong> <code>wp_config_not_writable</code>', $with_candidate_html );
		self::assertStringContainsString( 'When you configure credential storage yourself, you are responsible for keeping it private.', $with_candidate_html );
		self::assertStringNotContainsString( 'Set up default storage', $with_candidate_html );
		self::assertSame( 1.0, $with_candidate_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details[@open and summary[.="Manual setup instructions"]])' ) );
		self::assertSame( 1.0, $with_candidate_xpath->evaluate( 'count(//p[@data-ran-booster-storage-placement-guidance and .="' . self::PLACEMENT_GUIDANCE . '"])' ) );
		self::assertStringContainsString( 'define( &#039;RAN_BOOSTER_ENCRYPTED_SECRETS_DIR&#039;, &#039;/private/.ran-booster/0123456789abcdef&#039; );', $with_candidate_html );
		self::assertStringContainsString( 'aria-label="Copy wp-config.php line"', $with_candidate_html );
		self::assertStringContainsString( 'aria-label="Copy WP-CLI command"', $with_candidate_html );
		self::assertSame( 2.0, $with_candidate_xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' ) );

		// No safe candidate path: open generic manual disclosure + closed discarded-candidates disclosure.
		$no_candidate_html  = $this->render_storage(
			( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::manual_required(
					'location_unavailable',
					'Booster could not determine a safe private storage location.',
					null,
					array(
						array(
							'directory' => '/var/www/site/.ran-booster/0123456789abcdef',
							'code'      => 'inside_unsafe_boundary',
							'reason'    => 'Inside public root.',
							'component' => '/var/www/site',
						),
					)
				),
				self::ACTION_URL,
				$root
			)
		);
		$no_candidate_xpath = $this->xpath( $no_candidate_html );
		self::assertSame( 1.0, $no_candidate_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details[@open and summary[.="Set a storage location manually"]])' ) );
		self::assertSame( 1.0, $no_candidate_xpath->evaluate( 'count(//p[@data-ran-booster-storage-placement-guidance and .="' . self::PLACEMENT_GUIDANCE . '"])' ) );
		self::assertSame( 1.0, $no_candidate_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="settings-storage"]/details[not(@open) and summary[.="Why automatic setup is unavailable"]])' ) );
		self::assertStringContainsString( 'inside_unsafe_boundary', $no_candidate_html );
	}

	public function test_unsupported_renders_high_intent_badge_diagnostic_code_and_no_setup_controls(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::unsupported(
				'sodium_unavailable',
				'The Sodium extension is required for encrypted secrets storage.'
			),
			self::ACTION_URL
		);
		$html    = $this->render_storage( $payload );
		$xpath   = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="sodium_unavailable"]/details[@open])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//span[@data-ran-booster-storage-status="unsupported" and @data-ran-booster-badge-intent="high" and .="Unavailable"])' )
		);
		self::assertStringContainsString( '<strong>Diagnostic code:</strong> <code>sodium_unavailable</code>', $html );
		self::assertStringNotContainsString( 'Set up default storage', $html );
		self::assertStringNotContainsString( 'Custom setup instructions', $html );
		self::assertStringNotContainsString( 'Manual setup instructions', $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//p[@class="ran-booster-onboarding__storage-documentation"]/a)' ) );
	}

	public function test_custom_path_blocked_recovery_renders_recovery_heading_without_reset_controls(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/custom/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
				'storage_file_missing',
				'The database encryption key exists, but no ran-booster-store.json file was found at the configured path.'
			),
			self::ACTION_URL,
			(string) realpath( dirname( __DIR__, 2 ) ),
			true,
			array(
				'state'          => 'blocked',
				'message'        => 'Booster found a database encryption key, but no encrypted file was found at this configured path.',
				'candidate_path' => null,
				'token'          => null,
				'confirmation'   => null,
			)
		);
		$html    = $this->render_storage( $payload );

		self::assertStringContainsString( 'Storage recovery required', $html );
		self::assertStringContainsString( 'no encrypted file was found at this configured path', $html );
		self::assertStringNotContainsString( 'Existing Booster storage found', $html );
		self::assertStringNotContainsString( 'Start over with empty credential storage', $html );
		self::assertStringNotContainsString( 'Automatic adoption remains disabled.', $html );
		self::assertStringNotContainsString( 'reset-empty-storage', $html );
		self::assertStringNotContainsString( 'Reset credential storage', $html );
	}

	public function test_storage_action_failure_renders_coded_inline_notice_inside_card_and_buttons_opt_into_busy_state(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$root = (string) realpath( dirname( __DIR__, 2 ) );

		$setup_html = $this->render_storage(
			( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
				self::ACTION_URL,
				$root
			),
			array(
				'key'     => 'storage_setup_failed',
				'message' => 'Automatic secure storage setup could not be completed.',
			)
		);
		$xpath      = $this->xpath( $setup_html );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]/div[@data-ran-booster-ui-disclosure-content]//*[@id="ran-booster-storage-error" and @data-ran-booster-ui-notice and @data-ran-booster-ui-notice-intent="error" and @data-feedback-key="storage_setup_failed" and @role="alert"])' )
		);
		self::assertStringNotContainsString(
			'Automatic secure storage setup could not be completed.',
			(string) $xpath->evaluate( 'string(//span[@class="ran-booster-troubleshooting__entry-description"])' ),
			'Action failure must render as a coded inline notice rather than replacing the card description.'
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//form[@data-ran-booster-submit-busy][input[@name="ran_booster[action]" and @value="create-secure-storage"]][button[@data-ran-booster-busy-label and @data-ran-booster-busy-message]][span[@data-ran-booster-submit-busy-status and @role="status"]])' )
		);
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
		$html   = $this->render_storage( $service->storage_setup_payload( $status, self::ACTION_URL, $root, true ) );
		$xpath  = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage" and @data-ran-booster-storage-reason="storage_key_present_without_path"]/details[@open])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h4[normalize-space(.)="Reset database encryption key"])' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//form[@novalidate and @data-ran-booster-storage-reset-form and input[@name="ran_booster[action]" and @value="reset-database-key"] and input[@name="ran_booster[reset_confirmation]" and @required and @pattern="' . SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION . '" and @aria-describedby="ran-booster-reset-confirmation-help"]]/button[@type="submit" and .="Reset database key"])' )
		);
		self::assertStringContainsString( 'value="ran-booster-reset-database-key"', $html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $html );
		self::assertStringNotContainsString( 'Adopt existing storage', $html );
		self::assertStringNotContainsString( 'do not copy or reset only one half', $html );
		self::assertStringContainsString( 'use Reset database key above to start fresh with isolated storage', $html );

		$invalid_html  = $this->render_storage(
			$service->storage_setup_payload(
				SecretsStorageProvisioningResult::manual_required( 'storage_reset_request_invalid', 'Invalid confirmation.' ),
				self::ACTION_URL,
				$root,
				true
			)
		);
		$invalid_xpath = $this->xpath( $invalid_html );
		self::assertSame( 1.0, $invalid_xpath->evaluate( 'count(//input[@id="ran-booster-reset-confirmation" and @aria-invalid="true" and @autofocus and @aria-describedby="ran-booster-reset-confirmation-error ran-booster-reset-confirmation-help"])' ) );
		self::assertStringContainsString( 'Type ' . SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION . ' exactly to confirm resetting the database key.', $invalid_html );

		$failed_html  = $this->render_storage(
			$service->storage_setup_payload(
				SecretsStorageProvisioningResult::manual_required( 'storage_reset_failed', 'The database encryption key could not be reset safely.' ),
				self::ACTION_URL,
				$root,
				true
			)
		);
		$failed_xpath = $this->xpath( $failed_html );
		self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="reset-database-key"]]/button[@type="submit" and .="Reset database key"])' ) );
		self::assertSame( 0.0, $failed_xpath->evaluate( 'count(//input[@id="ran-booster-reset-confirmation" and @aria-invalid="true"])' ) );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$disabled_html  = $this->render_storage( $service->storage_setup_payload( $status, self::ACTION_URL, $root, true ) );
		$disabled_xpath = $this->xpath( $disabled_html );
		self::assertSame( 1.0, $disabled_xpath->evaluate( 'count(//button[@disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and .="Reset database key"])' ) );
		self::assertSame( 0.0, $disabled_xpath->evaluate( 'count(//form[input[@value="reset-database-key"]])' ) );
	}

	/**
	 * @param array<string, mixed>                     $secrets_storage
	 * @param array{key: string, message: string}|null $secrets_storage_error
	 */
	private function render_storage( array $secrets_storage, ?array $secrets_storage_error = null ): string {
		// Included view reads $secrets_storage and $secrets_storage_error from the local scope.
		$secrets_storage                      = array_merge( array(), $secrets_storage );
		$secrets_storage_error                = null === $secrets_storage_error ? null : $secrets_storage_error;
		$credential_storage_documentation_url = self::DOCUMENTATION_URL;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		return (string) ob_get_clean();
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return new DOMXPath( $document );
	}
}
