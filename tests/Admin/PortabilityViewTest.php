<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class PortabilityViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		// The view dispatches its migration hooks through the plugin API, so only this test's own process loads these doubles.
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	}

	public function test_renders_the_two_modes_and_an_empty_import_review(): void {
		$html = $this->render_view();

		self::assertStringContainsString( '>Transporter: Booster migration tools</h2>', $html );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-portability-export-message][@data-ran-booster-ui-notice][@data-ran-booster-ui-notice-intent="error"][@hidden]/div[@data-ran-booster-ui-notice-content]/p[@data-portability-export-message-text])' ) );
		$heading_panels = $xpath->query( '//*[@id="ran-booster-portability-heading"]/ancestor::*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-panel ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $heading_panels );
		self::assertCount( 0, $heading_panels );
		// The intro is background, so it sits in the shared Popover beside the heading (#783).
		$export_copy       = $xpath->query( '//*[@id="ran-booster-portability-export"]//header/details[@data-ran-booster-popover]/div[@data-ran-booster-popover-content]/p' );
		$export_paragraphs = $xpath->query( '//*[@id="ran-booster-portability-export"]//header/p' );
		$export_disclosure = $xpath->query( '//*[@id="ran-booster-portability-export"]//header/details' );
		$deletion_notice   = $xpath->query( '//*[@id="ran-booster-portability-export"]//header//*[contains(concat(" ", normalize-space(@class), " "), " notice ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $export_copy );
		self::assertInstanceOf( \DOMNodeList::class, $export_paragraphs );
		self::assertInstanceOf( \DOMNodeList::class, $export_disclosure );
		self::assertInstanceOf( \DOMNodeList::class, $deletion_notice );
		self::assertCount( 1, $export_copy );
		self::assertCount( 0, $export_paragraphs );
		self::assertCount( 1, $export_disclosure );
		self::assertCount( 0, $deletion_notice );
		self::assertStringContainsString( '<span class="screen-reader-text">About Blueprints</span>', $html );
		$description = $export_copy->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $description );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
		self::assertSame( 'Includes managed plugin and theme settings. Optionally add saved credentials.', trim( $description->textContent ) );
		// The deletion sentence and the sentence that repeated the intro under 'Blueprint contents' were removed by owner decision.
		self::assertStringNotContainsString( 'Deleting Booster removes its saved local credentials and records.', $html );
		self::assertStringNotContainsString( 'Review the managed plugins and themes that will be recorded in this Transporter Blueprint.', $html );
		self::assertStringContainsString( 'dashicons-database-export', $html );
		self::assertStringContainsString( 'dashicons-database-import', $html );
		self::assertStringNotContainsString( 'dashicons-upload', $html );
		self::assertStringNotContainsString( 'dashicons-download', $html );
		self::assertStringContainsString( '>Create a Blueprint</h3>', $html );
		self::assertStringContainsString( '>Open a Blueprint</h3>', $html );
		self::assertStringNotContainsString( 'Transporter Blueprint', $html );
		self::assertStringContainsString( 'class="ran-booster-page-heading__description">Create a Blueprint here or open one from another site.</p>', $html );
		self::assertStringContainsString( '<span class="ran-booster-portability__mode-description">Capture the packages Booster manages here.</span>', $html );
		self::assertStringContainsString( '<span class="ran-booster-portability__mode-description">Review a Blueprint from another site before accepting changes.</span>', $html );
		self::assertStringContainsString( '<p>Nothing changes until you review it.</p>', $html );
		self::assertStringNotContainsString( 'Choose a Blueprint</h4>', $html );
		self::assertStringContainsString( 'aria-labelledby="ran-booster-portability-import-heading"', $html );
		self::assertStringNotContainsString( 'ran-booster-portability-upload-heading', $html );
		self::assertStringContainsString( 'data-credential-singular="1 credential" data-credential-plural="%d credentials" data-protected-template="%1$s, %2$s. Credential permissions have not been assessed." data-package-only-template="%s, no repository credentials."', $html );
		self::assertStringContainsString( '>Download Blueprint</button>', $html );
		self::assertStringContainsString( 'What do you want to do on this site?', $html );
		self::assertStringNotContainsString( 'Preview-only beta', $html );
		self::assertSame( 2, substr_count( $html, 'data-portability-mode=' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//button[@data-portability-mode][@aria-expanded="false"][not(@aria-pressed)])' ) );
		self::assertStringContainsString( 'id="ran-booster-portability-export"', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-import"', $html );
		self::assertMatchesRegularExpression( '/id="ran-booster-portability-export"[^>]+hidden>/', $html );
		self::assertMatchesRegularExpression( '/id="ran-booster-portability-import"[^>]+hidden>/', $html );
		self::assertStringContainsString( '>Repository credentials<', $html );
		// Repository credentials and Packages are each a nested card; the grouping wrapper has no heading of its own.
		self::assertStringNotContainsString( 'Blueprint contents', $html );
		self::assertStringNotContainsString( 'ran-booster-portability-export-review-heading', $html );
		self::assertStringContainsString( '<div class="ran-booster-portability__export-review">', $html );
		self::assertStringContainsString( '<section class="ran-booster-portability__credential-option"', $html );
		self::assertStringContainsString( '<section class="ran-booster-portability__export-packages"', $html );
		// Apply is a plain action area: no heading, one short sentence, the summary and the button.
		self::assertStringNotContainsString( 'ran-booster-portability-apply-heading', $html );
		self::assertStringContainsString( '<div class="ran-booster-card-footer ran-booster-portability__apply">', $html );
		self::assertStringNotContainsString( 'Selected changes apply independently.', $html );
		self::assertStringContainsString( 'ran-booster-card__content ran-booster-card__content--footed', $html );
		self::assertSame( 2, substr_count( $html, 'ran-booster-card__content--footed' ) );
		self::assertStringNotContainsString( 'credential-only recovery rows are applied independently', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-export-packages-heading" class="ran-booster-portability__subsection-title ran-booster-portability__packages-title">Packages</h4>', $html );
		self::assertStringContainsString( 'data-portability-export-select-all', $html );
		self::assertStringContainsString( 'name="packages[plugin][]" value="example/example.php" type="checkbox" checked', $html );
		self::assertStringContainsString( 'Example &lt;Plugin&gt;', $html );
		self::assertStringContainsString( 'example/example.php', $html );
		self::assertStringNotContainsString( 'name="include_credentials"', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-export-credential-details" class="ran-booster-portability__credential-details"', $html );
		self::assertStringContainsString( 'name="password" type="password" minlength="20" maxlength="256"', $html );
		self::assertStringContainsString( 'name="password_confirmation" type="password" minlength="20" maxlength="256"', $html );
		self::assertStringContainsString( 'novalidate data-portability-export-form', $html );
		self::assertStringContainsString( 'data-portability-export-message hidden', $html );
		self::assertStringContainsString( '<p data-portability-preview-message hidden></p>', $html );
		self::assertStringContainsString( '<div data-portability-apply-results></div>', $html );
		self::assertStringContainsString( 'data-portability-export-message-text', $html );
		self::assertStringContainsString( 'data-portability-password', $html );
		self::assertStringContainsString( 'data-portability-password-confirmation', $html );
		self::assertStringContainsString( 'class="ran-booster-portability__password-actions"', $html );
		$field = '//span[contains(@class, "wp-pwd") and contains(@class, "ran-booster-secret-field")][input[@id="ran-booster-portability-export-password" and @type="password"]]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $field . '/button)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $field . '/button[@type="button" and contains(@class, "wp-hide-pw") and @data-portability-password-visibility and @aria-controls="ran-booster-portability-export-password"]/span[contains(@class, "dashicons-visibility") and @aria-hidden="true"])' ) );
		self::assertStringContainsString( 'data-show-label="Show password"', $html );
		self::assertStringContainsString( 'data-hide-label="Hide password"', $html );
		self::assertStringContainsString( 'aria-label="Show password" aria-pressed="false" title="Show password"', $html );
		self::assertStringContainsString( 'type="button" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline" data-portability-password-generate', $html );
		self::assertStringContainsString( 'data-copy-value-button aria-label="Copy password"', $html );
		self::assertStringContainsString( 'aria-label="Copy password" title="Copy password" disabled', $html );
		self::assertStringContainsString( 'ran-booster-copy-value__icon', $html );
		self::assertStringContainsString( 'ran-booster-copy-value__check', $html );
		self::assertStringContainsString( 'stroke-linecap="round"', $html );
		self::assertStringContainsString( '<span id="ran-booster-portability-password-guidance" class="description ran-booster-portability__password-guidance">Use 20 to 256 characters with at least 10 distinct characters, or generate a password.</span>', $html );
		self::assertStringContainsString( 'data-copy-value-status', $html );
		self::assertStringContainsString( 'role="status" aria-live="polite" aria-atomic="true"', $html );
		self::assertStringContainsString( 'data-generated-message=', $html );
		self::assertStringContainsString( 'data-copied-message=', $html );
		self::assertStringContainsString( 'data-generation-failed-message=', $html );
		self::assertStringContainsString( 'data-copy-failed-message=', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-password-validation"', $html );
		self::assertStringContainsString( 'class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid ran-booster-portability__password-validation"', $html );
		self::assertStringContainsString( 'data-required-message="Choose a Blueprint password before exporting credentials."', $html );
		self::assertStringContainsString( 'data-weak-message="Password is too short or too simple."', $html );
		self::assertStringContainsString( 'data-mismatch-message="The passwords do not match. Nothing was exported."', $html );
		self::assertStringContainsString( 'data-portability-password-validation-message', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-password-confirmation-error"', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-portability-password-guidance" data-error-target="ran-booster-portability-password-validation"', $html );
		self::assertStringContainsString( 'data-error-target="ran-booster-portability-password-confirmation-error"', $html );
		self::assertLessThan(
			strpos( $html, 'id="ran-booster-portability-password-guidance"' ),
			strpos( $html, 'id="ran-booster-portability-password-validation"' )
		);
		self::assertStringContainsString( 'Only transfer this Blueprint between sites you control.', $html );
		self::assertStringContainsString( 'Booster doesn’t store this password; without it the Blueprint cannot be opened.', $html );
		self::assertStringContainsString( 'for="ran-booster-portability-file">Blueprint ZIP (required)</label>', $html );
		self::assertStringContainsString( 'data-error-target="ran-booster-portability-file-error"', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-file-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid"', $html );
		self::assertStringContainsString( 'for="ran-booster-portability-import-password"', $html );
		self::assertStringNotContainsString( 'ran-booster-portability-import-password-error', $html );
		self::assertStringContainsString( 'accept="application/zip,application/x-zip-compressed,.zip"', $html );
		self::assertStringContainsString( 'name="action" value="ran_booster_export_blueprint"', $html );
		self::assertStringContainsString( 'name="action" value="ran_booster_preview_blueprint"', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-preview][not(@novalidate)][contains(@action, "page=ran-booster-transporter#ran-booster-portability-import")])' ) );
		self::assertStringContainsString( 'data-portability-apply-nonce=', $html );
		self::assertStringContainsString( 'type="submit" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid ran-booster-portability__progress-button" data-portability-preview-submit', $html );
		self::assertStringContainsString( 'data-idle-label="Review Blueprint"', $html );
		self::assertStringContainsString( 'data-busy-label="Reviewing…"', $html );
		self::assertStringContainsString( '<span data-portability-preview-label>Review Blueprint</span>', $html );
		self::assertStringContainsString( 'type="button" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid ran-booster-portability__progress-button" data-portability-apply', $html );
		self::assertStringContainsString( 'data-idle-label="Apply selected changes"', $html );
		self::assertStringContainsString( 'data-busy-label="Applying…" disabled', $html );
		self::assertStringContainsString( '<span data-portability-apply-label>Apply selected changes</span>', $html );
		self::assertStringContainsString( 'data-portability-apply-results', $html );
		self::assertStringNotContainsString( 'type="file" accept="application/zip,application/x-zip-compressed,.zip" disabled', $html );
		self::assertStringContainsString( 'Choose a Blueprint to review its packages.', $html );
		self::assertStringContainsString( 'Packages in this import review', $html );
		self::assertStringContainsString( '<h4 id="ran-booster-portability-review-heading" class="ran-booster-portability__review-title">Blueprint review</h4>', $html );
		self::assertStringNotContainsString( 'Choose repository access, then select the package changes to apply.', $html );
		self::assertStringNotContainsString( 'ran-booster-portability-packages-heading', $html );
		self::assertStringContainsString( 'role="region" aria-label="Package list"', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-review-progress" class="ran-booster-portability__review-progress htmx-indicator" role="status" aria-live="polite"', $html );
		self::assertStringContainsString( 'data-portability-review-error hidden', $html );
		self::assertStringNotContainsString( 'data-portability-review-error role="alert"', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-package-review" class="ran-booster-collection"', $html );
		self::assertStringNotContainsString( 'ran-booster-portability__table-scroll', $html );
		self::assertStringContainsString( 'role="region"', $html );
		self::assertStringContainsString( 'tabindex="0"', $html );
		self::assertStringNotContainsString( 'Switch mode', $html );
		self::assertStringNotContainsString( 'Example preview', $html );
		self::assertStringNotContainsString( 'illustrative rows', $html );
		self::assertStringNotContainsString( 'event-calendar', $html );
		self::assertStringNotContainsString( 'member-directory', $html );
		self::assertStringNotContainsString( 'private-forms', $html );
		self::assertStringNotContainsString( 'harbour-journal', $html );
		self::assertStringNotContainsString( 'campaign-2026', $html );
		self::assertStringNotContainsString( 'application/json', $html );
		self::assertStringNotContainsString( 'credential_id', $html );
	}

	public function test_export_renders_explicit_eligible_and_unavailable_credential_choices_without_sensitive_metadata(): void {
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
							'packages'   => array(
								array(
									'index' => 0,
									'name'  => 'Example <Plugin>',
									'type'  => 'plugin',
								),
							),
						),
						array(
							'id'         => 'constant',
							'label'      => 'Configuration credential',
							'kind_label' => 'Classic token',
							'available'  => false,
							'reason'     => 'configuration',
							'destroy_on' => null,
							'packages'   => array(
								array(
									'index' => 0,
									'name'  => 'Example <Plugin>',
									'type'  => 'plugin',
								),
							),
						),
						array(
							'id'         => 'unassociated-profile',
							'label'      => 'Unused repository token',
							'kind_label' => 'Fine-grained token',
							'available'  => false,
							'reason'     => 'unassociated',
							'destroy_on' => null,
							'packages'   => array(),
						),
					),
				),
			)
		);

		self::assertStringContainsString( 'name="credentials[gh][]" value="eligible-profile" data-portability-export-credential', $html );
		self::assertSame( 1, substr_count( $html, 'eligible-profile' ) );
		self::assertLessThan( strpos( $html, 'id="ran-booster-portability-export-packages-heading"' ), strpos( $html, 'id="ran-booster-portability-export-credentials-heading"' ) );
		self::assertStringContainsString( '<legend class="screen-reader-text">GitHub credential choices</legend>', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-row ran-booster-portability__credential-card', $html );
		self::assertStringNotContainsString( '>Available for transfer</h6>', $html );
		self::assertStringNotContainsString( '>Unavailable for transfer</h6>', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-card--unavailable', $html );
		self::assertLessThan( strpos( $html, 'Unused repository token' ), strpos( $html, 'Deployment &lt;PAT&gt;' ) );
		self::assertLessThan( strpos( $html, 'id="ran-booster-portability-export-credential-details"' ), strpos( $html, 'Unused repository token' ) );
		self::assertStringContainsString( 'ran-booster-portability__credential-name">Deployment &lt;PAT&gt;</strong>', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-provider" data-ran-booster-badge data-ran-booster-badge-intent="none">GitHub</span>', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-kind" data-ran-booster-badge data-ran-booster-badge-intent="none">Personal access token (classic)</span>', $html );
		self::assertStringContainsString( '<summary>Used by 1 package</summary>', $html );
		self::assertStringContainsString( 'Example &lt;Plugin&gt;', $html );
		self::assertStringContainsString( 'The Git provider permissions for this credential have not been assessed.', $html );
		// An unavailable credential shows a neutral Badge in its heading and the reason as help text, not a warning strip.
		self::assertMatchesRegularExpression( '/<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent"[^>]*>Unavailable for transfer<\/span>/', $html );
		self::assertStringContainsString( 'class="description ran-booster-portability__credential-reason"', $html );
		self::assertStringNotContainsString( 'ran-booster-portability__credential-decision-state--unavailable', $html );
		self::assertStringContainsString( 'Booster will automatically remove this saved credential on 2026-08-31', $html );
		self::assertStringContainsString( 'This credential is supplied by site configuration', $html );
		self::assertStringContainsString( 'Unused repository token', $html );
		self::assertStringContainsString( 'No Booster-managed plugin or theme uses this credential.', $html );
		self::assertStringContainsString( 'data-portability-export-summary', $html );
		self::assertStringNotContainsString( 'value="temporary-profile"', $html );
		self::assertStringNotContainsString( 'value="constant"', $html );
		self::assertStringNotContainsString( 'value="unassociated-profile"', $html );
		self::assertStringNotContainsString( 'configuration-canary', $html );
		self::assertStringNotContainsString( 'secret-canary', $html );
		self::assertStringNotContainsString( 'expiry-canary', $html );
	}

	public function test_export_keeps_lookup_credentials_selectable_with_role_copy(): void {
		$credential = static fn ( string $id, array $packages, bool $lookup, bool $available = true ): array => array(
			'id'            => $id,
			'label'         => $id,
			'kind_label'    => 'Classic token',
			'available'     => $available,
			'reason'        => $available ? '' : 'configuration',
			'destroy_on'    => null,
			'packages'      => $packages,
			'public_lookup' => $lookup,
		);
		$package    = array(
			'index' => 0,
			'name'  => 'Example',
			'type'  => 'plugin',
		);
		$html       = $this->render_view(
			export_credential_groups: array(
				array(
					'code'        => 'gh',
					'label'       => 'GitHub',
					'credentials' => array(
						$credential( 'lookup-only', array(), true ),
						$credential( 'dual-use', array( $package ), true ),
						$credential( 'package-only', array( $package ), false ),
						$credential( 'constant', array(), true, false ),
					),
				),
			)
		);

		self::assertSame( 2, substr_count( $html, 'data-portability-credential-lookup' ) );
		self::assertMatchesRegularExpression( '/data-portability-credential-packages=""\s+data-portability-credential-lookup>/', $html );
		self::assertSame( 1, substr_count( $html, '<p class="description">Public repository lookup</p>' ) );
		self::assertSame( 1, substr_count( $html, 'Also used for public repository lookup' ) );
		self::assertStringContainsString( 'value="lookup-only" data-portability-export-credential', $html );
		self::assertStringNotContainsString( 'value="constant"', $html );
		self::assertDoesNotMatchRegularExpression( '/<input[^>]+checked/', substr( $html, (int) strpos( $html, 'ran-booster-portability__credential-groups' ), (int) strpos( $html, 'id="ran-booster-portability-export-credential-details"' ) - (int) strpos( $html, 'ran-booster-portability__credential-groups' ) ) );
	}

	public function test_closed_package_details_hide_background_checks_but_keep_cautions_visible(): void {
		$rows = array();
		foreach ( array(
			'not_declared' => 'unmanaged',
			'failed'       => 'different',
			'not_supplied' => 'unavailable',
			'not_checked'  => 'matching',
		) as $check => $comparison ) {
			$rows[] = $this->row( 'Package', 'package/plugin.php', 'adopt', 'Action reason' ) + array(
				'requirements' => array(
					'basis'        => 'installed_headers',
					'checks'       => array(
						'requires_php'       => $check,
						'requires_wordpress' => 'not_declared',
					),
					'dependencies' => array( 'requires_php' => 'missing' ),
				),
				'comparison'   => array(
					'state'       => $comparison,
					'differences' => array(),
				),
			);
		}
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $this->render_view( $rows ), LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		foreach ( array_keys( $rows ) as $index ) {
			$row     = '//tr[@data-portability-row="' . $index . '"]';
			$details = '//tr[@data-portability-details-for="' . $index . '"]/td[@colspan="4"]/div[@data-ran-booster-ui-disclosure="transporter-package-details"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open)]';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . ')' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(' . $row . '//details)' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . '//li/strong[.="WordPress minimum"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . '//li[strong="WordPress minimum"]/code[.="No minimum declared"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . '/summary[.="Package details"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(' . $row . '//li[not(ancestor::details)][contains(.,"No minimum declared")])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . '//li[contains(.,"WordPress minimum: No minimum declared")])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(' . $details . '//p[contains(.,"Booster has not checked whether the installed files match")])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . '//p[contains(.,"The Blueprint specifies no exact version or commit")])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row . '//span[not(ancestor::details)][.="Action reason"])' ) );
			// A dependency slug may match a requirement key; both cautions must survive.
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row . '//li[not(ancestor::details)][.="requires_php: Not installed, not selected."])' ) );
		}
		foreach ( array(
			1 => 'Declared minimum not met',
			2 => 'Observation not supplied',
			3 => 'Not checked',
		) as $index => $label ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//tr[@data-portability-row="' . $index . '"]//li[not(ancestor::details)][.="PHP minimum: ' . $label . '"])' ) );
		}
		foreach ( array(
			1 => 'Settings differ from the Blueprint.',
			2 => 'Booster could not compare this site’s settings with the Blueprint.',
		) as $index => $label ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//tr[@data-portability-row="' . $index . '"]//p[not(ancestor::details)][.="' . $label . '"])' ) );
		}
	}

	public function test_renders_all_actions_and_credential_reconciliation_from_safe_rows(): void {
		$html = $this->render_view(
			array(
				$this->row( 'Install me', 'plugin/install.php', 'install', 'Not installed' ),
				$this->row( 'Adopt me', 'plugin/adopt.php', 'adopt', 'Installed outside Booster' ),
				$this->row( 'Managed', 'plugin/managed.php', 'managed', 'Configuration matches' ),
				$this->row( 'Protected', 'theme-protected', 'protected', 'Managed differently' ),
				array(
					'name'       => '<Private & Forms>',
					'identifier' => 'private/<forms>.php',
					'type'       => 'Plugin',
					'action'     => 'blocked',
					'reason'     => 'Repository <access> required',
					'secret'     => 'view-secret-canary',
					'credential' => array(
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
			)
		);

		foreach ( array( 'stable', 'informational', 'medium', 'high' ) as $intent ) {
			self::assertStringContainsString( 'ran-wp-ui-badge is-' . $intent . '-intent" data-ran-booster-badge data-ran-booster-badge-intent="' . $intent . '"', $html );
		}
		self::assertStringContainsString( 'data-portability-select-all', $html );
		self::assertSame( 2, substr_count( $html, 'data-portability-select value=' ) );
		self::assertStringContainsString( 'data-portability-select value="0" checked', $html );
		self::assertStringContainsString( 'data-portability-select value="1">', $html );
		self::assertStringNotContainsString( 'data-portability-select value="1" checked', $html );
		self::assertStringNotContainsString( 'data-portability-adopt', $html );
		self::assertStringContainsString( 'Install package<span class="screen-reader-text">: Install me</span>', $html );
		self::assertStringContainsString( 'Adopt with Booster<span class="screen-reader-text">: Adopt me</span>', $html );
		self::assertStringNotContainsString( 'aria-describedby="ran-booster-portability-review-update-uri-warning-', $html );
		self::assertStringNotContainsString( 'aria-describedby="ran-booster-portability-review-repository-conflict-', $html );
		self::assertStringContainsString( 'No change', $html );
		self::assertStringContainsString( 'Leave unchanged', $html );
		self::assertStringContainsString( 'Cannot apply', $html );
		self::assertStringNotContainsString( 'class="ran-booster-portability__reconciliation-row"', $html );
		self::assertStringContainsString( 'data-portability-row="0" data-portability-action="install"', $html );
		self::assertStringContainsString( 'data-portability-package-name="Install me"', $html );
		self::assertStringContainsString( 'data-portability-package-type="Plugin"', $html );
		self::assertStringContainsString( 'data-portability-package-identifier="plugin/install.php"', $html );
		self::assertStringContainsString( 'data-portability-package-name="&lt;Private &amp; Forms&gt;"', $html );
		self::assertStringContainsString( 'data-portability-package-identifier="private/&lt;forms&gt;.php"', $html );
		self::assertStringContainsString( '&lt;Private &amp; Forms&gt;', $html );
		self::assertStringContainsString( 'private/&lt;forms&gt;.php', $html );
		self::assertStringContainsString( 'Repository &lt;access&gt; required', $html );
		self::assertStringNotContainsString( 'view-secret-canary', $html );
		self::assertStringNotContainsString( 'choice-secret-canary', $html );
		self::assertStringNotContainsString( 'credential-secret-canary', $html );

		$warned_html = $this->render_view(
			array(
				$this->row( 'Adopt <Plugin>', 'plugin/adopt.php', 'adopt', 'Ready' ) + array(
					'repository_conflict' => true,
					'update_uri_warning'  => 'Update URI mismatch warning',
				),
			)
		);
		self::assertStringContainsString( 'id="ran-booster-portability-review-repository-conflict-0"', $warned_html );
		self::assertStringContainsString( 'id="ran-booster-portability-review-update-uri-warning-0"', $warned_html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-portability-review-repository-conflict-0 ran-booster-portability-review-update-uri-warning-0" data-portability-select value="0">', $warned_html );
		self::assertStringContainsString( 'Adopt with Booster<span class="screen-reader-text">: Adopt &lt;Plugin&gt;</span>', $warned_html );
	}

	public function test_package_only_credentials_are_explicit_and_survive_a_successful_review(): void {
		$row               = $this->row( 'Private package', 'private/package.php', 'install', 'Ready' );
		$row['credential'] = array(
			'choices'      => array(
				array(
					'id'     => 'saved-profile',
					'label'  => 'Saved <PAT>',
					'source' => 'file',
				),
			),
			'selected_id'  => 'saved-profile',
			'settings_url' => 'https://example.test/settings',
		);

		$html = $this->render_view( array( $row ) );
		self::assertStringContainsString( 'for="ran-booster-portability-target-0"', $html );
		self::assertStringContainsString( 'name="target_credentials[0]" data-portability-target-credential data-portability-row="0"', $html );
		self::assertStringContainsString( '<option value="">Choose a saved credential</option>', $html );
		self::assertStringContainsString( '<option value="saved-profile" selected="selected">Saved &lt;PAT&gt;</option>', $html );
		self::assertStringContainsString( 'Manage repository credentials', $html );

		$row['credential']['choices']     = array_map(
			static fn( int $index ): array => array(
				'id'    => 'profile-' . $index,
				'label' => 'Profile ' . $index,
			),
			range( 0, 60 )
		);
		$row['credential']['selected_id'] = 'profile-60';
		$html                             = $this->render_view( array( $row ) );
		self::assertStringContainsString( '<option value="profile-60" selected="selected">Profile 60</option>', $html );
		self::assertStringNotContainsString( 'Previously selected credential is unavailable.', $html );
		self::assertSame( 50, substr_count( $html, '<option value="profile-' ) );

		unset( $row['credential']['selected_id'] );
		self::assertStringNotContainsString( 'selected="selected"', $this->render_view( array( $row ) ) );

		$row['credential']['choices'] = array();
		$html                         = $this->render_view( array( $row ) );
		self::assertStringContainsString( 'No saved credentials are available for this Git provider.', $html );
		self::assertStringContainsString( 'Manage repository credentials', $html );
		self::assertStringNotContainsString( 'data-portability-target-credential', $html );

		$row['credential_ordinal'] = 0;
		self::assertStringNotContainsString( 'No saved credentials are available for this Git provider.', $this->render_view( array( $row ) ) );
	}

	public function test_review_renders_as_the_shared_collection_frame(): void {
		$rows     = array(
			$this->row( 'First', 'first/first.php', 'install', 'Ready' ),
			$this->row( 'Second', 'second/second.php', 'protected', 'Kept' ) + array( 'comparison' => array( 'state' => 'matching' ) ),
			$this->row( 'Third', 'third/third.php', 'adopt', 'Adopt' ),
		);
		$html     = $this->render_view( $rows );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$frame = '//*[@id="ran-booster-portability-package-review"][contains(concat(" ", normalize-space(@class), " "), " ran-booster-collection ")]';
		$wrap  = $frame . '/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-data-table-wrap ")][@role="region"][@aria-label="Package list"][@tabindex="0"]';

		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . ')' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '/*[1][contains(concat(" ", normalize-space(@class), " "), " ran-booster-collection__toolbar ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $wrap . '/table[contains(concat(" ", normalize-space(@class), " "), " ran-booster-data-table ")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $frame . '//table[contains(@class,"widefat")])' ) );
		self::assertStringNotContainsString( 'package--alternate', $html );
		self::assertSame( 3.0, $xpath->evaluate( 'count(' . $wrap . '/table/tbody)' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(' . $wrap . '/table/tbody/tr[@data-portability-row])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $wrap . '/table/tbody[tr[@data-portability-row="1"]]/tr[@data-portability-details-for="1"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '/div[contains(@class,"ran-booster-collection__toolbar")]//*[@data-portability-select-all])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $wrap . '//thead//*[@data-portability-select-all])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '/div[contains(@class,"ran-booster-collection__toolbar")]//input[@data-portability-select-all][@aria-label="Select all actionable changes"])' ) );
		self::assertMatchesRegularExpression( '/<label class="ran-booster-portability__toolbar-select" hidden><input [^>]*data-portability-select-all[^>]*> Select all actionable changes<\/label>/', $html );
		self::assertMatchesRegularExpression( '/<p class="ran-booster-portability__toolbar-count">\s*<strong>3<\/strong> packages\s*<span aria-hidden="true">&middot;<\/span>\s*<span data-portability-selected-count>1 selected<\/span>/', $html );
		self::assertSame( 'Apply plan', trim( (string) $xpath->evaluate( 'string(' . $wrap . '/table/thead/tr/th[4])' ) ) );
		foreach ( array( 'Package', 'Type', 'Target state', 'Apply plan' ) as $label ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $wrap . '/table/tbody[1]/tr[@data-portability-row]/td[@data-label="' . $label . '"])' ), $label );
		}
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $wrap . '/table/tbody/tr[@data-portability-details-for]/td[@data-label])' ) );

		$single = $this->render_view( array( $this->row( 'Only', 'only/only.php', 'install', 'Ready' ) ) );
		self::assertMatchesRegularExpression( '/<strong>1<\/strong> package\s*<span/', $single );
		self::assertStringContainsString( '<span data-portability-selected-count>1 selected</span>', $single );

		$empty = $this->render_view();
		self::assertMatchesRegularExpression( '/<tbody>\s*<tr><td colspan="4">Choose a Blueprint to review its packages\.<\/td><\/tr>\s*<\/tbody>/', $empty );
		self::assertStringContainsString( '<span data-portability-selected-count>0 selected</span>', $empty );
	}

	public function test_create_flow_packages_use_the_collection_frame_and_footer_band(): void {
		$html     = $this->render_view();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$frame = '//*[@id="ran-booster-portability-export"]//section[contains(@class,"ran-booster-portability__export-packages")]/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-collection ")]';

		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . ')' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '/div[contains(@class,"ran-booster-collection__toolbar")]//input[@data-portability-export-select-all])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $frame . '//thead//input)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '/div[contains(@class,"ran-booster-data-table-wrap")][@role="region"][@aria-label="Package list"][@tabindex="0"]/table[contains(@class,"ran-booster-data-table")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $frame . '//table[contains(@class,"widefat") or contains(@class,"striped")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '//tbody/tr/th[@class="check-column"]/input[@id="ran-booster-portability-export-package-0"][@name="packages[plugin][]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '//tbody/tr/td[@data-label="Package"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $frame . '//tbody/tr/td[@data-label="Type"])' ) );
		self::assertMatchesRegularExpression( '/<strong>1<\/strong> package\s*<span aria-hidden="true">&middot;<\/span>\s*<span data-portability-export-selected-count>1 selected<\/span>/', $html );
		self::assertMatchesRegularExpression( '/<label class="ran-booster-portability__toolbar-select"><input [^>]*data-portability-export-select-all[^>]*> Select all packages<\/label>/', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-portability-export"]//form/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card-footer ")]/button[@data-portability-export-submit])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-portability-export"]//div[contains(@class,"ran-booster-card-footer")]/p[@data-portability-export-summary])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-portability-import"]//div[contains(@class,"ran-booster-card-footer")]/button[@data-portability-apply])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-portability-import"]//div[contains(@class,"ran-booster-card-footer")]/p[@data-portability-apply-summary][contains(@class,"screen-reader-text")])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//div[contains(@class,"ran-booster-card__content--footed")])' ) );
		self::assertStringNotContainsString( 'ran-booster-portability__table-scroll', $html );

		$empty = $this->render_view( array(), array() );
		self::assertMatchesRegularExpression( '/<strong>0<\/strong> packages/', $empty );
		self::assertStringContainsString( '<span data-portability-export-selected-count>0 selected</span>', $empty );
		self::assertStringContainsString( 'data-portability-export-select-all disabled="disabled"', $empty );
	}

	public function test_export_shows_empty_and_unavailable_states_without_an_enabled_download(): void {
		$empty = $this->render_view( array(), array() );

		self::assertStringContainsString( 'Booster is not managing any packages on this site yet.', $empty );
		self::assertMatchesRegularExpression( '/Download Blueprint<\\/button>/', $empty );
		self::assertStringContainsString( 'data-portability-export-submit disabled="disabled"', $empty );

		$unavailable = $this->render_view( array(), array(), true );

		self::assertStringContainsString( 'Booster could not load the managed package list.', $unavailable );
		self::assertStringContainsString( 'data-portability-export-submit disabled="disabled"', $unavailable );

		$credential_unavailable = $this->render_view( export_credentials_unavailable: true );
		self::assertStringContainsString( 'You can still create a package-only Blueprint.', $credential_unavailable );
		self::assertStringNotContainsString( 'data-portability-export-submit disabled="disabled"', $credential_unavailable );
	}

	public function test_credential_review_requires_one_explicit_safe_decision(): void {
		$row                       = $this->row( 'Private package', 'private/package.php', 'blocked', 'Credential required' );
		$row['credential_ordinal'] = 0;
		$html                      = $this->render_view(
			array( $row ),
			credential_rows: array(
				array(
					'ordinal'           => 0,
					'provider_label'    => 'GitHub <Cloud>',
					'label'             => 'Imported <PAT>',
					'kind'              => 'classic',
					'kind_label'        => 'Classic personal access token',
					'decision_required' => true,
					'proposed_count'    => 1,
					'packages'          => array(
						array(
							'name' => 'Private package',
							'type' => 'Plugin',
						),
						array(
							'name' => 'Protected <Theme>',
							'type' => 'Theme',
						),
					),
					'action'            => null,
					'target_id'         => null,
					'target_choices'    => array(
						array(
							'id'     => 'saved-profile',
							'label'  => 'Saved <Profile>',
							'source' => 'file',
						),
					),
					'settings_url'      => 'https://example.test/settings',
					'secret'            => 'view-secret-canary',
					'configuration'     => 'configuration-canary',
					'source_id'         => 'source-id-canary',
				),
			)
		);

		self::assertStringContainsString( '<h5 id="ran-booster-portability-credentials-heading" class="ran-booster-portability__subsection-title ran-booster-portability__credentials-title">Repository credentials</h5>', $html );
		self::assertStringContainsString( '<strong>Before you continue:</strong>', $html );
		self::assertStringContainsString( 'For each repository, Booster checks access with the credential you choose only. Broader permissions are unassessed.</p>', $html );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $html );
		self::assertStringNotContainsString( 'does not authenticate a third-party publisher', $html );
		self::assertStringContainsString( 'Already-managed packages keep their saved credential.', $html );
		self::assertStringContainsString( 'Leave these packages unchanged', $html );
		self::assertStringContainsString( '<legend class="screen-reader-text">GitHub &lt;Cloud&gt; — Imported &lt;PAT&gt;</legend>', $html );
		self::assertStringContainsString( '<h6 class="ran-booster-portability__credential-name">Imported &lt;PAT&gt;</h6>', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-provider', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-provider" data-ran-booster-badge data-ran-booster-badge-intent="none">GitHub &lt;Cloud&gt;</span>', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-kind', $html );
		self::assertStringContainsString( 'ran-booster-portability__credential-kind" data-ran-booster-badge data-ran-booster-badge-intent="none">Classic personal access token</span>', $html );
		self::assertStringContainsString( '<summary>Used by 2 packages; 1 package may change</summary>', $html );
		self::assertStringContainsString( 'Protected &lt;Theme&gt;', $html );
		self::assertStringContainsString( 'Saved &lt;Profile&gt;', $html );
		self::assertStringContainsString( 'Manage repository credentials', $html );
		self::assertSame( 3, substr_count( $html, 'name="credential_decisions[0][action]"' ) );
		self::assertSame( 1, preg_match( '/<fieldset class="ran-booster-portability__credential-row ran-booster-portability__credential-card"[\s\S]+?<\/fieldset>/', $html, $card ) );
		self::assertTrue( array_key_exists( 0, $card ) );
		self::assertSame( 1, substr_count( $card[0], 'value="import"' ) );
		self::assertSame( 1, substr_count( $card[0], 'value="target"' ) );
		self::assertSame( 1, substr_count( $card[0], 'value="leave"' ) );
		self::assertStringNotContainsString( ' checked=', $card[0] );
		self::assertSame( 3, substr_count( $card[0], 'data-portability-credential-refresh' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-trigger="change delay:150ms"' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-include="[data-portability-preview], [data-portability-credential-action]:checked, [data-portability-credential-target]:not(:disabled), [data-portability-target-credential]"' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-encoding="multipart/form-data"' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-target="#ran-booster-portability-package-review"' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-select="#ran-booster-portability-package-review"' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-swap="outerHTML show:none"' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-sync="[data-portability-preview]:replace"' ) );
		self::assertSame( 3, substr_count( $card[0], 'hx-indicator="#ran-booster-portability-review-progress"' ) );
		self::assertStringContainsString( 'value="target" data-portability-credential-action aria-describedby=', $card[0] );
		self::assertStringNotContainsString( 'value="target" data-portability-credential-action data-portability-credential-refresh', $card[0] );
		self::assertStringNotContainsString( 'view-secret-canary', $html );
		self::assertStringNotContainsString( 'configuration-canary', $html );
		self::assertStringNotContainsString( 'source-id-canary', $html );
	}

	public function test_credential_review_shows_trust_notice_only_for_non_bundled_providers_in_the_import(): void {
		$bitbucket_notice = 'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';
		$row              = $this->row( 'Private package', 'private/package.php', 'blocked', 'Credential required' );

		// 1. Mixed import: embedded GitHub credential + Bitbucket package row (no embedded Bitbucket credential, selects a saved Bitbucket credential).
		$bitbucket_package_row               = $this->row( 'Bitbucket package', 'bb/package.php', 'blocked', 'Credential required' );
		$bitbucket_package_row['provider']   = 'bb';
		$bitbucket_package_row['credential'] = array(
			'choices'      => array(
				array(
					'id'     => 'bb-saved',
					'label'  => 'Saved Bitbucket',
					'source' => 'file',
				),
			),
			'selected_id'  => null,
			'settings_url' => 'https://example.test/bb',
		);
		$mixed_html                          = $this->render_view(
			array( $row, $bitbucket_package_row ),
			credential_rows: array(
				array(
					'ordinal'           => 0,
					'provider_label'    => 'GitHub',
					'label'             => 'GitHub PAT',
					'kind'              => 'classic',
					'decision_required' => true,
					'proposed_count'    => 1,
					'packages'          => array(
						array(
							'name' => 'Private package',
							'type' => 'Plugin',
						),
					),
					'target_choices'    => array(),
					'settings_url'      => 'https://example.test/gh',
				),
			),
			provider_trust_notices: array( $bitbucket_notice, $bitbucket_notice )
		);

		self::assertSame( 1, substr_count( $mixed_html, $bitbucket_notice ), 'Duplicate non-bundled provider notices are deduplicated and rendered once.' );
		self::assertStringContainsString( '<span data-ran-booster-provider-trust-notice>' . $bitbucket_notice . '</span>', $mixed_html );
		self::assertStringContainsString( 'name="target_credentials[1]"', $mixed_html );
		self::assertStringNotContainsString( 'does not authenticate a third-party publisher', $mixed_html );

		// 2. Package-only import with a non-bundled provider (no embedded credentials): trust notice still renders cleanly.
		$package_only_html = $this->render_view(
			array( $bitbucket_package_row ),
			provider_trust_notices: array( $bitbucket_notice )
		);
		self::assertSame( 1, substr_count( $package_only_html, $bitbucket_notice ) );
		self::assertStringContainsString( '<p class="description" data-ran-booster-provider-trust-notice>' . $bitbucket_notice . '</p>', $package_only_html );
		self::assertStringNotContainsString( '<strong>Before you continue:</strong>', $package_only_html );

		// 3. Bundled-only package import (no embedded credentials): no trust notice renders.
		$bundled_package_only = $this->render_view( array( $row ) );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $bundled_package_only );
		self::assertStringNotContainsString( 'Only use Git provider plugins you trust', $bundled_package_only );

		// 4. Embedded non-bundled credential with decision_required => false still shows the non-bundled trust notice.
		$unchanged_addon = $this->render_view(
			array( $row ),
			credential_rows: array(
				array(
					'ordinal'           => 0,
					'provider_label'    => 'Bitbucket Cloud',
					'label'             => 'Unchanged Bitbucket App',
					'kind'              => 'token',
					'decision_required' => false,
					'proposed_count'    => 0,
					'packages'          => array(
						array(
							'name' => 'Protected Theme',
							'type' => 'Theme',
						),
					),
					'target_choices'    => array(),
					'settings_url'      => 'https://example.test/bb',
				),
			),
			provider_trust_notices: array( $bitbucket_notice )
		);
		self::assertSame( 1, substr_count( $unchanged_addon, $bitbucket_notice ) );
		self::assertStringContainsString( '<p class="description" data-ran-booster-provider-trust-notice>' . $bitbucket_notice . '</p>', $unchanged_addon );
	}

	public function test_credential_review_explains_when_only_protected_packages_remain_unchanged(): void {
		$protected                       = $this->row( 'Protected Theme', 'protected-theme', 'protected', 'Managed differently' );
		$protected['credential_ordinal'] = 0;
		$html                            = $this->render_view(
			array( $protected ),
			credential_rows: array(
				array(
					'ordinal'           => 0,
					'provider_label'    => 'Provider <Cloud>',
					'label'             => 'Imported <Credential>',
					'kind'              => 'token',
					'decision_required' => false,
					'proposed_count'    => 0,
					'recovery_count'    => 0,
					'packages'          => array(
						array(
							'name' => 'Protected Theme',
							'type' => 'Theme',
						),
					),
					'settings_url'      => 'https://example.test/settings',
					'secret'            => 'unchanged-secret-canary',
					'configuration'     => 'unchanged-configuration-canary',
					'source_id'         => 'unchanged-source-id-canary',
				),
			)
		);

		self::assertStringContainsString( 'This Blueprint includes repository credentials, but none are needed for package changes on this site.', $html );
		self::assertStringNotContainsString( 'Choose how this site should access repositories needed by the proposed package changes.', $html );
		self::assertStringNotContainsString( '<strong>Before you continue:</strong>', $html );
		self::assertStringContainsString( '<summary>Used by 1 package; all unchanged</summary>', $html );
		self::assertStringContainsString( '<strong>No action needed</strong>', $html );
		self::assertStringContainsString( 'Packages stay unchanged; no credential is imported.', $html );
		self::assertStringContainsString( 'Manage repository credentials', $html );
		self::assertStringNotContainsString( 'name="credential_decisions[0][action]"', $html );
		self::assertStringNotContainsString( 'data-portability-credential-refresh', $html );
		self::assertStringNotContainsString( 'unchanged-secret-canary', $html );
		self::assertStringNotContainsString( 'unchanged-configuration-canary', $html );
		self::assertStringNotContainsString( 'unchanged-source-id-canary', $html );
	}

	public function test_managed_credential_recovery_is_selectable_without_apackage_change(): void {
		$managed                        = $this->row( 'Managed <Plugin>', 'managed/plugin.php', 'managed', 'Configuration matches' );
		$managed['credential_ordinal']  = 0;
		$managed['credential_recovery'] = true;
		$html                           = $this->render_view(
			array( $managed ),
			credential_rows: array(
				array(
					'ordinal'           => 0,
					'provider_label'    => 'GitHub',
					'label'             => 'Recovered PAT',
					'kind'              => 'classic',
					'decision_required' => true,
					'proposed_count'    => 0,
					'recovery_count'    => 1,
					'packages'          => array(
						array(
							'name' => 'Managed <Plugin>',
							'type' => 'Plugin',
						),
					),
					'action'            => 'import',
					'target_choices'    => array(
						array(
							'id'     => 'saved-profile',
							'label'  => 'Saved profile',
							'source' => 'file',
						),
					),
				),
			)
		);

		self::assertStringContainsString( 'credential recovery is available for 1 managed package', $html );
		self::assertStringContainsString( 'data-portability-action="managed"', $html );
		self::assertStringContainsString( 'data-portability-credential-recovery="true"', $html );
		self::assertStringContainsString( 'data-portability-select value="0" checked', $html );
		self::assertStringContainsString( 'Import credential only', $html );
		self::assertStringNotContainsString( 'value="target" data-portability-credential-action', $html );
		self::assertStringContainsString( 'data-portability-select-all aria-label="Select all actionable changes" checked="checked"', $html );
	}

	public function test_review_renders_the_complete_bounded_blueprint(): void {
		$rows = array_map(
			fn( int $index ): array => $this->row( 'Package ' . $index, 'package-' . $index . '/package.php', 'install', 'Ready' ),
			range( 0, 127 )
		);

		$html = $this->render_view( $rows );

		self::assertSame( 128, substr_count( $html, 'data-portability-row="' ) );
		self::assertStringContainsString( 'data-portability-row="127" data-portability-action="install"', $html );
	}

	public function test_transporter_exposes_no_js_jump_links_import_form_attributes_and_required_file_input(): void {
		$html     = $this->render_view();
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[contains(@class, "hide-if-no-js") and @data-portability-mode="export" and not(@aria-pressed)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[contains(@class, "hide-if-no-js") and @data-portability-mode="import" and not(@aria-pressed)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//a[contains(@class, "hide-if-js") and @href="#ran-booster-portability-export"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//a[contains(@class, "hide-if-js") and @href="#ran-booster-portability-import"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-preview and @method="post" and @enctype="multipart/form-data" and not(@novalidate) and contains(@action, "page=ran-booster-transporter#ran-booster-portability-import")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-preview]//input[@id="ran-booster-portability-file" and @type="file" and @required])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@hidden and (@role="alert" or @role="status")])' ) );
	}

	public function test_native_no_js_preview_review_and_error_states_render_html_controls_without_raw_json(): void {
		$review_rows             = array(
			array(
				'name'         => 'Example Plugin',
				'identifier'   => 'example/example.php',
				'type'         => 'Plugin',
				'action'       => 'install',
				'reason'       => 'Ready to install.',
				'review_nonce' => 'nonce-row-0',
				'comparison'   => array(
					'state'               => 'absent',
					'requested_selection' => null,
					'requested'           => array(
						'provider'   => 'gh',
						'repository' => 'owner/example',
						'source'     => array(
							'kind'         => 'branch',
							'branch'       => 'main',
							'subdirectory' => null,
						),
					),
				),
			),
		);
		$portability_review_rows = $review_rows;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability-review.php';
		$review_html = (string) ob_get_clean();

		$html     = $this->render_view(
			native_state: array(
				'portability_native_review_html'     => $review_html,
				'portability_native_review_rows'     => $review_rows,
				'portability_native_preview_message' => 'Blueprint reviewed.',
			)
		);
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@id="ran-booster-portability-import" and not(@hidden)])' ) );
		self::assertSame( 'Blueprint reviewed.', trim( (string) $xpath->evaluate( 'string(//*[@role="status"]//p[@data-portability-preview-message])' ) ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form and @method="post" and @enctype="multipart/form-data" and contains(@action, "page=ran-booster-transporter#ran-booster-portability-import")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="preview_nonce" and string-length(@value) > 0])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="nonce" and string-length(@value) > 0])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="selected_rows_submitted" and @value="1"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//button[@type="submit" and @name="action" and @value="ran_booster_preview_blueprint" and @data-portability-native-preview-submit])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//button[@type="submit" and @name="action" and @value="ran_booster_apply_blueprint" and @data-portability-native-apply-submit and not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//label[contains(@class,"ran-booster-portability__toolbar-select") and @hidden]//input[@data-portability-select-all])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@name="selected_rows[]" and @value="0" and @checked])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@name="row_actions[0]" and @value="install"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@name="row_review_nonces[0]" and @value="nonce-row-0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@id="ran-booster-portability-import-apply-file" and @name="blueprint" and @type="file" and @required])' ) );
		self::assertGreaterThan( 0.0, $xpath->evaluate( 'count(//tr[@data-portability-details-for="0"]//h5)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[@data-portability-details-for="0"]//h6)' ) );

		$error_html     = $this->render_view(
			native_state: array(
				'portability_native_preview_error' => 'Choose a valid <Blueprint> ZIP.',
			)
		);
		$error_document = new \DOMDocument();
		$error_document->loadHTML( '<?xml encoding="utf-8" ?>' . $error_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$error_xpath = new \DOMXPath( $error_document );
		self::assertSame( 1.0, $error_xpath->evaluate( 'count(//section[@id="ran-booster-portability-import" and not(@hidden)])' ) );
		self::assertSame( 'Choose a valid <Blueprint> ZIP.', trim( (string) $error_xpath->evaluate( 'string(//*[@role="alert"]//p[@data-portability-preview-message])' ) ) );
		self::assertStringNotContainsString( '<Blueprint>', $error_html );
	}

	public function test_native_no_js_credential_and_lookup_controls_sit_inside_native_form_with_enabled_selects_and_accurate_outcome_intents(): void {
		$review_rows                 = array(
			array(
				'name'               => 'Private Plugin',
				'identifier'         => 'private/private.php',
				'type'               => 'Plugin',
				'action'             => 'blocked',
				'reason'             => 'Choose a repository credential decision first.',
				'credential_ordinal' => 0,
				'review_nonce'       => 'nonce-blocked-0',
			),
		);
		$credential_rows             = array(
			array(
				'ordinal'           => 0,
				'provider'          => 'gh',
				'provider_label'    => 'GitHub',
				'label'             => 'Imported PAT',
				'kind'              => 'classic',
				'decision_required' => true,
				'proposed_count'    => 1,
				'recovery_count'    => 0,
				'packages'          => array(
					array(
						'name' => 'Private Plugin',
						'type' => 'Plugin',
					),
				),
				'action'            => null,
				'target_id'         => null,
				'target_choices'    => array(
					array(
						'id'     => 'saved-profile',
						'label'  => 'Saved profile',
						'source' => 'file',
					),
				),
			),
			array(
				'ordinal'           => 0,
				'role'              => 'lookup',
				'provider'          => 'gh',
				'provider_label'    => 'GitHub',
				'label'             => 'Imported PAT',
				'decision_required' => true,
				'current_id'        => 'current-lookup',
				'current_label'     => 'Current lookup',
				'action'            => 'target',
				'target_id'         => 'saved-profile',
				'review_nonce'      => 'nonce-lookup-0',
				'target_choices'    => array(
					array(
						'id'     => 'saved-profile',
						'label'  => 'Saved profile',
						'source' => 'file',
					),
				),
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
				'portability_native_apply_results'   => array(
					array(
						'label'   => 'Managed Plugin (managed/managed.php)',
						'status'  => 'credential_available',
						'message' => 'Repository credential is now available on this site.',
					),
					array(
						'label'   => 'Public repository lookup “Imported PAT”',
						'status'  => 'lookup_set',
						'message' => 'Public repository lookup now uses this credential.',
					),
					array(
						'label'   => 'Public repository lookup “Imported PAT”',
						'status'  => 'changed',
						'message' => 'Public repository lookup changed on this site.',
					),
					array(
						'label'   => 'Broken Plugin (broken/broken.php)',
						'status'  => 'failed',
						'message' => 'Install failed.',
					),
				),
			)
		);
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		// Credential and lookup controls live inside the native form, and their saved-credential selects are NOT statically disabled.
		self::assertSame( 3.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@name="credential_decisions[0][action]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//select[@name="credential_decisions[0][target_id]" and not(@disabled)])' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@name="lookup_decisions[0][action]"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@name="lookup_decisions[0][action]" and @value="target" and @checked])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//select[@name="lookup_decisions[0][target_id]" and not(@disabled)]/option[@value="saved-profile" and @selected])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="lookup_decisions[0][expected]" and @value="current-lookup"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-portability-native-apply-form]//input[@type="hidden" and @name="lookup_decisions[0][review_nonce]" and @value="nonce-lookup-0"])' ) );

		// Non-error statuses (credential_available, lookup_set) render as success notices, changed as warning, failed as error alert.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-portability-apply-results]//div[@data-ran-booster-ui-notice-intent="success" and @role="status" and contains(., "Repository credential is now available on this site.")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-portability-apply-results]//div[@data-ran-booster-ui-notice-intent="success" and @role="status" and contains(., "Public repository lookup now uses this credential.")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-portability-apply-results]//div[@data-ran-booster-ui-notice-intent="warning" and @role="status" and contains(., "Public repository lookup changed on this site.")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-portability-apply-results]//div[@data-ran-booster-ui-notice-intent="error" and @role="alert" and contains(., "Install failed.")])' ) );
	}

	public function test_review_preserves_submitted_selected_rows_including_empty_selection(): void {
		$rows = array(
			$this->row( 'First', 'first/first.php', 'install', 'Ready' ),
			$this->row( 'Second', 'second/second.php', 'managed', 'Matching' ) + array( 'credential_recovery' => true ),
		);

		$render_review = static function ( ?array $selected_rows ) use ( $rows ): \DOMXPath {
			$portability_review_rows   = $rows;
			$portability_selected_rows = $selected_rows;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/portability-review.php';
			$document = new \DOMDocument();
			$document->loadHTML( '<?xml encoding="utf-8" ?>' . (string) ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING );

			return new \DOMXPath( $document );
		};

		// Default (initial preview): both actionable rows checked.
		$default = $render_review( null );
		self::assertSame( 1.0, $default->evaluate( 'count(//input[@name="selected_rows[]" and @value="0" and @checked])' ) );
		self::assertSame( 1.0, $default->evaluate( 'count(//input[@name="selected_rows[]" and @value="1" and @checked])' ) );
		self::assertSame( 1.0, $default->evaluate( 'count(//input[@data-portability-select-all and @checked])' ) );
		self::assertSame( '2 selected', trim( (string) $default->evaluate( 'string(//*[@data-portability-selected-count])' ) ) );

		// Partial selection (only row 1 checked): row 0 unchecked, row 1 checked.
		$partial = $render_review( array( 1 ) );
		self::assertSame( 1.0, $partial->evaluate( 'count(//input[@name="selected_rows[]" and @value="0" and not(@checked)])' ) );
		self::assertSame( 1.0, $partial->evaluate( 'count(//input[@name="selected_rows[]" and @value="1" and @checked])' ) );
		self::assertSame( 1.0, $partial->evaluate( 'count(//input[@data-portability-select-all and not(@checked)])' ) );
		self::assertSame( '1 selected', trim( (string) $partial->evaluate( 'string(//*[@data-portability-selected-count])' ) ) );

		// Empty selection (all actionable rows unchecked): both unchecked.
		$empty = $render_review( array() );
		self::assertSame( 1.0, $empty->evaluate( 'count(//input[@name="selected_rows[]" and @value="0" and not(@checked)])' ) );
		self::assertSame( 1.0, $empty->evaluate( 'count(//input[@name="selected_rows[]" and @value="1" and not(@checked)])' ) );
		self::assertSame( 1.0, $empty->evaluate( 'count(//input[@data-portability-select-all and not(@checked)])' ) );
		self::assertSame( '0 selected', trim( (string) $empty->evaluate( 'string(//*[@data-portability-selected-count])' ) ) );
	}

	public function test_review_surfaces_storage_recovery_guidance_for_blocked_package_rows_and_public_lookup_cards(): void {
		$storage_url                 = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
		$blocked_storage_row         = $this->row(
			'Private Plugin',
			'private/plugin.php',
			'blocked',
			'Target credential storage is unavailable. Configure secure storage, then review and apply this row again.'
		) + array( 'storage_settings_url' => $storage_url );
		$other_blocked_row           = $this->row( 'Other Blocked', 'other/plugin.php', 'blocked', 'Destination conflict.' );
		$portability_review_rows     = array( $blocked_storage_row, $other_blocked_row );
		$portability_credential_rows = array(
			array(
				'ordinal'              => 0,
				'role'                 => 'lookup',
				'provider'             => 'gh',
				'provider_label'       => 'GitHub',
				'label'                => 'Unset Lookup Token',
				'decision_required'    => true,
				'import_unavailable'   => true,
				'storage_settings_url' => $storage_url,
				'current_id'           => '',
				'current_label'        => '',
				'action'               => 'import',
				'target_id'            => null,
				'target_choices'       => array(),
			),
			array(
				'ordinal'              => 1,
				'role'                 => 'lookup',
				'provider'             => 'bb',
				'provider_label'       => 'Bitbucket',
				'label'                => 'Configured Lookup Token',
				'decision_required'    => true,
				'import_unavailable'   => true,
				'storage_settings_url' => $storage_url,
				'current_id'           => 'current-profile',
				'current_label'        => 'Current profile',
				'action'               => null,
				'target_id'            => null,
				'target_choices'       => array(
					array(
						'id'     => 'constant',
						'label'  => 'From wp-config',
						'source' => 'constant',
					),
				),
			),
			array(
				'ordinal'            => 2,
				'role'               => 'lookup',
				'provider'           => 'gh',
				'provider_label'     => 'GitHub',
				'label'              => 'Ready Lookup Token',
				'decision_required'  => true,
				'import_unavailable' => false,
				'current_id'         => '',
				'current_label'      => '',
				'action'             => null,
				'target_id'          => null,
				'target_choices'     => array(),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability-review.php';
		$html = (string) ob_get_clean();

		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		// Blocked storage package row shows guidance + direct Settings -> Secure credential storage link and no Apply checkbox.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//tr[@data-portability-row="0" and @data-portability-action="blocked"]//td[contains(@class,"ran-booster-portability__review-state")]/p[@class="description"]/a[@href="' . $storage_url . '" and .="Review Secure credential storage in Settings"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[@data-portability-row="0"]//input[@data-portability-select])' ) );
		// Unrelated blocked package row does not show the storage recovery link.
		self::assertSame( 0.0, $xpath->evaluate( 'count(//tr[@data-portability-row="1"]//a[@href="' . $storage_url . '"])' ) );

		// Lookup card 0 (no saved choices, storage unavailable): import disabled and not checked even when submitted as 'import', leave checked, Settings link rendered.
		$lookup_0 = '//fieldset[@id="ran-booster-portability-credentials-lookup-0"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_0 . '//input[@name="lookup_decisions[0][action]" and @value="import" and @disabled and not(@checked) and @aria-describedby="ran-booster-portability-credential-lookup-storage-0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_0 . '//p[@id="ran-booster-portability-credential-lookup-storage-0" and contains(@class,"ran-booster-portability__credential-unavailable") and contains(.,"Target credential storage is unavailable")]/a[@href="' . $storage_url . '" and .="Review Secure credential storage in Settings"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_0 . '//input[@name="lookup_decisions[0][action]" and @value="target" and @disabled])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_0 . '//input[@name="lookup_decisions[0][action]" and @value="leave" and @checked and not(@disabled)])' ) );

		// Lookup card 1 (saved/constant choice available, storage unavailable): import disabled with link, target remains selectable, leave checked.
		$lookup_1 = '//fieldset[@id="ran-booster-portability-credentials-lookup-1"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_1 . '//input[@name="lookup_decisions[1][action]" and @value="import" and @disabled and not(@checked) and @aria-describedby="ran-booster-portability-credential-lookup-storage-1"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_1 . '//p[@id="ran-booster-portability-credential-lookup-storage-1"]/a[@href="' . $storage_url . '" and .="Review Secure credential storage in Settings"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_1 . '//input[@name="lookup_decisions[1][action]" and @value="target" and not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_1 . '//select[@name="lookup_decisions[1][target_id]"]/option[@value="constant" and .="From wp-config"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_1 . '//input[@name="lookup_decisions[1][action]" and @value="leave" and @checked])' ) );

		// Lookup card 2 (storage ready / auto-provisionable): import stays enabled without storage-unavailable guidance.
		$lookup_2 = '//fieldset[@id="ran-booster-portability-credentials-lookup-2"]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $lookup_2 . '//input[@name="lookup_decisions[2][action]" and @value="import" and not(@disabled) and not(@aria-describedby)])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $lookup_2 . '//p[@id="ran-booster-portability-credential-lookup-storage-2"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $lookup_2 . '//a[@href="' . $storage_url . '"])' ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $rows Review rows.
	 * @param list<array<string, mixed>>|null $export_rows Export rows.
	 * @param list<array<string, mixed>> $export_credential_groups Credential groups.
	 * @param list<array<string, mixed>> $credential_rows Credential review rows.
	 * @param list<string> $provider_trust_notices Non-bundled provider trust notices for the import.
	 * @param array<string, mixed> $native_state Optional native POST review/apply view locals.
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
