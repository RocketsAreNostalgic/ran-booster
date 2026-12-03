<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPHook.php';
require_once dirname( __DIR__ ) . '/Support/WPHTMLTagProcessor.php';

final class PortabilityViewTest extends TestCase {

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
		$export_copy       = $xpath->query( '//*[@id="ran-booster-portability-export"]//header/p' );
		$export_disclosure = $xpath->query( '//*[@id="ran-booster-portability-export"]//header/details' );
		$deletion_notice   = $xpath->query( '//*[@id="ran-booster-portability-export"]//header//*[contains(concat(" ", normalize-space(@class), " "), " notice ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $export_copy );
		self::assertInstanceOf( \DOMNodeList::class, $export_disclosure );
		self::assertInstanceOf( \DOMNodeList::class, $deletion_notice );
		self::assertCount( 1, $export_copy );
		self::assertCount( 0, $export_disclosure );
		self::assertCount( 0, $deletion_notice );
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
		self::assertStringContainsString( 'data-portability-export-form', $html );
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
		self::assertStringContainsString( 'Use 20 to 256 characters with at least 10 distinct characters, or generate a password.', $html );
		self::assertStringContainsString( 'data-copy-value-status', $html );
		self::assertStringContainsString( 'role="status" aria-live="polite" aria-atomic="true"', $html );
		self::assertStringContainsString( 'data-generated-message=', $html );
		self::assertStringContainsString( 'data-copied-message=', $html );
		self::assertStringContainsString( 'data-generation-failed-message=', $html );
		self::assertStringContainsString( 'data-copy-failed-message=', $html );
		self::assertStringContainsString( 'id="ran-booster-portability-password-validation"', $html );
		self::assertStringContainsString( 'class="notice notice-warning inline ran-booster-portability__password-validation ran-wp-ui-notice ran-wp-ui-box-sizing is-warning"', $html );
		self::assertStringContainsString( 'data-required-message="Choose a Blueprint password before exporting credentials."', $html );
		self::assertStringContainsString( 'data-mismatch-message="The passwords do not match. Nothing was exported."', $html );
		self::assertStringContainsString( 'role="alert" hidden', $html );
		self::assertStringContainsString( 'data-portability-password-validation-message', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-portability-password-guidance ran-booster-portability-password-validation"', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-portability-password-validation"', $html );
		self::assertStringContainsString( 'Only transfer this Blueprint between sites you control.', $html );
		self::assertStringContainsString( 'Booster doesn’t store this password; without it the Blueprint cannot be opened.', $html );
		self::assertStringContainsString( 'for="ran-booster-portability-file"', $html );
		self::assertStringContainsString( 'for="ran-booster-portability-import-password"', $html );
		self::assertStringContainsString( 'accept="application/zip,application/x-zip-compressed,.zip"', $html );
		self::assertStringContainsString( 'name="action" value="ran_booster_export_blueprint"', $html );
		self::assertStringContainsString( 'name="action" value="ran_booster_preview_blueprint"', $html );
		self::assertStringContainsString( 'data-portability-preview', $html );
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
		self::assertStringContainsString( 'data-portability-review-error role="alert" hidden', $html );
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
		self::assertStringContainsString( 'data-portability-select value="1" checked', $html );
		self::assertStringNotContainsString( 'data-portability-adopt', $html );
		self::assertStringContainsString( 'Install package', $html );
		self::assertStringContainsString( 'Adopt with Booster', $html );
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
		self::assertMatchesRegularExpression( '/<label class="ran-booster-portability__toolbar-select"><input [^>]*data-portability-select-all[^>]*> Select all actionable changes<\/label>/', $html );
		self::assertMatchesRegularExpression( '/<p class="ran-booster-portability__toolbar-count">\s*<strong>3<\/strong> packages\s*<span aria-hidden="true">&middot;<\/span>\s*<span data-portability-selected-count>2 selected<\/span>/', $html );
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
		self::assertStringContainsString( 'For each repository, Booster checks access with the credential you choose only.', $html );
		self::assertStringContainsString( 'Broader permissions are unassessed. The Git provider handles repository access; Booster does not authenticate a third-party publisher.', $html );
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

	public function test_without_a_migrator_the_chooser_links_to_extensions_in_one_row_of_three(): void {
		foreach ( array( array(), array( 'ran_booster_portability_render_migration_modes' => array( static function (): void {} ) ) ) as $listeners ) {
			[ $html ] = $this->render_with_migration_listeners( $listeners );
			$xpath    = $this->xpath( $html );

			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(concat(" ", @class, " "), " ran-booster-portability__mode-options--native ")])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")])' ) );
			self::assertSame( 2.0, $xpath->evaluate( 'count(//*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode])' ) );
			$link = $xpath->query( '//*[contains(@class, "ran-booster-portability__mode-options--native")]/a[contains(concat(" ", @class, " "), " ran-booster-portability__mode--extensions ")]' );
			self::assertInstanceOf( \DOMNodeList::class, $link );
			self::assertCount( 1, $link );
			$link = $link->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $link );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-extensions', $link->getAttribute( 'href' ) );
			foreach ( array( 'aria-pressed', 'aria-controls', 'aria-expanded', 'data-portability-mode' ) as $attribute ) {
				self::assertFalse( $link->hasAttribute( $attribute ) );
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
			self::assertSame( 'Browse extensions Extensions add migration from other tools.', trim( (string) preg_replace( '/\s+/', ' ', $link->textContent ) ) );
			self::assertSame( 2, substr_count( $html, 'data-portability-mode=' ) );
		}
	}

	public function test_extensions_link_uses_the_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		try {
			[ $html ] = $this->render_with_migration_listeners( array() );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'] );
		}

		self::assertStringContainsString( 'href="https://example.test/wp-admin/network/admin.php?page=ran-booster-extensions"', $html );
	}

	public function test_a_paired_migrator_replaces_the_extensions_link_in_the_two_column_state(): void {
		$argument_count = null;
		[ $html, $log ] = $this->render_with_migration_listeners(
			array(
				'ran_booster_portability_render_migration_modes' => array(
					function () use ( &$argument_count ): void {
						$argument_count = func_num_args();
						$this->printer( $this->tile( 'fixture' ) )();
					},
				),
				'ran_booster_portability_render_migration_flows' => array( $this->printer( $this->flow( 'fixture' ) ) ),
			)
		);
		$xpath          = $this->xpath( $html );

		self::assertSame( 0, $argument_count );
		self::assertSame( array(), $log );
		self::assertStringNotContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertStringNotContainsString( 'ran-booster-portability__mode-options--native', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")]/*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode="export" or @data-portability-mode="import"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")]/*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="fixture" and @aria-controls="ran-booster-portability-fixture"])' ) );
		$create  = strpos( $html, 'data-portability-mode="export"' );
		$open    = strpos( $html, 'data-portability-mode="import"' );
		$fixture = strpos( $html, 'data-portability-mode="fixture"' );
		$flow    = strpos( $html, 'id="ran-booster-portability-fixture"' );
		self::assertIsInt( $create );
		self::assertIsInt( $open );
		self::assertIsInt( $fixture );
		self::assertIsInt( $flow );
		self::assertLessThan( $open, $create );
		self::assertLessThan( $fixture, $open );
		self::assertLessThan( $flow, $fixture );
		$cards = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability ")]/*[@data-ran-booster-card="transporter"]' );
		self::assertInstanceOf( \DOMNodeList::class, $cards );
		self::assertCount( 3, $cards );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability ")]/*[@id="ran-booster-portability-fixture" and @hidden and contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability__flow ")])' ) );
	}

	public function test_each_well_formed_migrator_renders_its_pair_in_priority_order(): void {
		[ $html, $log ] = $this->render_with_migration_listeners(
			array(
				'ran_booster_portability_render_migration_modes' => array( $this->printer( $this->tile( 'alpha' ) ), $this->printer( $this->tile( 'beta' ) ) ),
				'ran_booster_portability_render_migration_flows' => array( $this->printer( $this->flow( 'beta' ) ), $this->printer( $this->flow( 'alpha' ) ) ),
			)
		);
		$xpath          = $this->xpath( $html );

		self::assertSame( array(), $log );
		self::assertStringNotContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode])' ) );
		self::assertLessThan( (int) strpos( $html, 'data-portability-mode="beta"' ), (int) strpos( $html, 'data-portability-mode="alpha"' ) );
		self::assertLessThan( (int) strpos( $html, 'id="ran-booster-portability-alpha"' ), (int) strpos( $html, 'id="ran-booster-portability-beta"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-alpha"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-beta"' ) );
	}

	public function test_a_failing_migrator_loses_only_its_own_output_and_is_logged_once(): void {
		$failing        = static function (): void {
			echo 'failure-canary-outer';
			ob_start();
			echo 'failure-canary-nested';
			throw new \RuntimeException( 'fixture failure' );
		};
		$level          = ob_get_level();
		[ $html, $log ] = $this->render_with_migration_listeners(
			array(
				'ran_booster_portability_render_migration_modes' => array( $this->printer( $this->tile( 'alpha' ) ), $failing, $this->printer( $this->tile( 'gamma' ) ) ),
				'ran_booster_portability_render_migration_flows' => array( $this->printer( $this->flow( 'alpha' ) ), $this->printer( $this->flow( 'gamma' ) ) ),
			)
		);

		self::assertSame( $level, ob_get_level() );
		self::assertStringNotContainsString( 'failure-canary', $html );
		self::assertStringNotContainsString( 'fixture failure', $html );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="alpha"' ) );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="gamma"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-alpha"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-gamma"' ) );
		self::assertStringNotContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertSame( array( '[ran-booster] portability extension rendering failed {"step":"portability_migration_modes_render","exception_class":"RuntimeException","exception_code":"0"}' ), $log );
	}

	public function test_a_failing_lone_migrator_leaves_the_extensions_link(): void {
		[ $html, $log ] = $this->render_with_migration_listeners(
			array(
				'ran_booster_portability_render_migration_modes' => array(
					static function (): void {
						echo 'failure-canary';
						throw new \RuntimeException( 'fixture failure' );
					},
				),
			)
		);

		self::assertStringNotContainsString( 'failure-canary', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode-options--native', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertCount( 1, $log );
	}

	public function test_open_buffers_left_by_a_migrator_are_collected_with_its_output(): void {
		$level          = ob_get_level();
		[ $html, $log ] = $this->render_with_migration_listeners(
			array(
				'ran_booster_portability_render_migration_modes' => array(
					function (): void {
						ob_start();
						$this->printer( $this->tile( 'alpha' ) )();
					},
				),
				'ran_booster_portability_render_migration_flows' => array( $this->printer( $this->flow( 'alpha' ) ) ),
			)
		);

		self::assertSame( $level, ob_get_level() );
		self::assertSame( array(), $log );
		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="alpha"])' ) );
	}

	public function test_unpaired_tiles_and_flows_are_dropped_and_logged(): void {
		[ $html, $log ] = $this->render_with_migration_listeners(
			array(
				'ran_booster_portability_render_migration_modes' => array( $this->printer( $this->tile( 'tile-only' ) ) ),
				'ran_booster_portability_render_migration_flows' => array( $this->printer( $this->flow( 'flow-only' ) ), $this->printer( '<p>Guidance without a flow root</p>' ) ),
			)
		);

		self::assertStringNotContainsString( 'tile-only', $html );
		self::assertStringNotContainsString( 'flow-only', $html );
		self::assertStringNotContainsString( 'Guidance without a flow root', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode-options--native', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertSame(
			array(
				'[ran-booster] portability extension markup dropped {"step":"portability_migration_flows_render","outcome_code":"invalid"}',
				'[ran-booster] portability extension markup dropped {"step":"portability_migration_modes_render","outcome_code":"unpaired"}',
				'[ran-booster] portability extension markup dropped {"step":"portability_migration_flows_render","outcome_code":"unpaired"}',
			),
			$log
		);
	}

	public function test_reserved_duplicate_and_malformed_mode_names_are_dropped_and_logged(): void {
		[ $html, $log ] = $this->render_with_migration_listeners(
			array(
				'ran_booster_portability_render_migration_modes' => array(
					$this->printer( $this->tile( 'export' ) ),
					$this->printer( $this->tile( '&#105;mport' ) ),
					$this->printer( $this->tile( 'wp-pusher', 'First owner' ) ),
					$this->printer( $this->tile( 'wp-pusher', 'Duplicate owner' ) ),
					$this->printer( $this->tile( 'Export' ) ),
					$this->printer( $this->tile( 'alpha' ) . $this->tile( 'beta' ) ),
					$this->printer( '<button>No mode</button>' ),
					$this->printer( " \n\t" ),
				),
				'ran_booster_portability_render_migration_flows' => array(
					$this->printer( $this->flow( 'export' ) ),
					$this->printer( $this->flow( 'wp-pusher', 'First flow' ) ),
					$this->printer( $this->flow( 'wp-pusher', 'Duplicate flow' ) ),
				),
			)
		);
		$xpath          = $this->xpath( $html );

		self::assertSame( 1, substr_count( $html, 'data-portability-mode="export"' ) );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="import"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-export"' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button)' ) );
		self::assertStringContainsString( 'First owner', $html );
		self::assertStringContainsString( 'First flow', $html );
		self::assertStringNotContainsString( 'Duplicate', $html );
		self::assertStringNotContainsString( 'No mode', $html );
		self::assertStringNotContainsString( 'mode="Export"', $html );
		self::assertStringNotContainsString( 'mode="alpha"', $html );
		$reason = static fn ( string $kind, string $code ): string => '[ran-booster] portability extension markup dropped {"step":"portability_migration_' . $kind . '_render","outcome_code":"' . $code . '"}';
		self::assertSame(
			array(
				$reason( 'modes', 'reserved' ),
				$reason( 'modes', 'reserved' ),
				$reason( 'modes', 'duplicate' ),
				$reason( 'modes', 'invalid' ),
				$reason( 'modes', 'invalid' ),
				$reason( 'modes', 'invalid' ),
				$reason( 'flows', 'reserved' ),
				$reason( 'flows', 'duplicate' ),
			),
			$log
		);
	}

	private function printer( string $markup ): \Closure {
		return static function () use ( $markup ): void {
			echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prints fixed add-on fixture markup to exercise Core's capture.
		};
	}

	private function tile( string $mode, string $label = 'Fixture migration' ): string {
		return '<button type="button" class="ran-booster-portability__mode" data-portability-mode="' . $mode . '" aria-controls="ran-booster-portability-' . $mode . '" aria-expanded="false" aria-pressed="false">' . $label . '</button>';
	}

	private function flow( string $mode, string $label = 'Fixture flow' ): string {
		return '<section class="ran-booster-portability__flow fixture-migration" id="ran-booster-portability-' . $mode . '" hidden><h3 id="ran-booster-portability-' . $mode . '-heading">' . $label . '</h3></section>';
	}

	private function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new \DOMXPath( $document );
	}

	/**
	 * Renders with WordPress's registered callbacks for the two migration hooks and captures Booster's log lines.
	 *
	 * @param array<string, list<callable>> $listeners Callbacks per migration hook, in priority order.
	 * @return array{0: string, 1: list<string>}
	 */
	private function render_with_migration_listeners( array $listeners ): array {
		$directory = sys_get_temp_dir() . '/ran-booster-portability-log-' . bin2hex( random_bytes( 4 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		foreach ( $listeners as $hook => $callbacks ) {
			$GLOBALS['wp_filter'][ $hook ] = new \WP_Hook(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the fixture supplies the registry the view reads.
			foreach ( $callbacks as $index => $callback ) {
				$GLOBALS['wp_filter'][ $hook ]->callbacks[ 10 + $index ][ 'fixture-' . $index ] = array(
					'function'      => $callback,
					'accepted_args' => 1,
				);
			}
		}

		try {
			$html = $this->render_view();
			$log  = array_values( array_map( 'strval', array_column( $capture->snapshot()['entries'], 'line' ) ) );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			unset( $GLOBALS['wp_filter'] );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}

		return array( $html, $log );
	}

	/**
	 * @param array<int, array<string, mixed>> $rows Review rows.
	 * @param list<array<string, mixed>>|null $export_rows Export rows.
	 * @param list<array<string, mixed>> $export_credential_groups Credential groups.
	 * @param list<array<string, mixed>> $credential_rows Credential review rows.
	 */
	private function render_view(
		array $rows = array(),
		?array $export_rows = null,
		bool $export_unavailable = false,
		array $export_credential_groups = array(),
		bool $export_credentials_unavailable = false,
		array $credential_rows = array()
	): string {
		$portability_review_rows                    = $rows;
		$portability_credential_rows                = $credential_rows;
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
