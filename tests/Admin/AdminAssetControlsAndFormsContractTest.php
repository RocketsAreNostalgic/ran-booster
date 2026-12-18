<?php
/**
 * Contract tests for admin form controls, pointer target sizes, disclosures, dialogs, secret fields, and settings cards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

final class AdminAssetControlsAndFormsContractTest extends AdminAssetContractTestCase {

	public function test_link_target_size_rule_leaves_button_styled_anchors_to_the_button_minimum(): void {
		$css = $this->asset( 'ran-booster.css' );

		if ( 1 !== preg_match( '/\.ran-booster-readiness-actions,[\s\S]*?\)\s*> a(:not\(\.ran-wp-ui-button\))?,[\s\S]*?\{([^}]*)\}/', $css, $rule ) ) {
			self::fail( 'The container link target size rule is missing.' );
		}
		self::assertSame( ':not(.ran-wp-ui-button)', $rule[1], 'Button-styled anchors keep the Button minimum height.' );
		self::assertStringContainsString( 'min-block-size: var(--ran-booster-space-24);', $rule[2] );
		self::assertDoesNotMatchRegularExpression( '/\.ran-booster-readiness-actions,[\s\S]*?\)\s*> a,/', $css );
	}

	public function test_link_choice_label_keeps_the_field_label_weight(): void {
		$css = $this->asset( 'ran-booster.css' );

		self::assertMatchesRegularExpression( '/\.ran-booster-settings-field\s*> label,[^{]*\{[^}]*color: var\(--ran-booster-text\);/', $css );
		$this->assert_general_field_label_rule( $css );
		self::assertDoesNotMatchRegularExpression( '/ran-booster-package-link-choice\s+\.ran-booster-settings-field\s*> label/', $css, 'The link choice label inherits the bold field label weight.' );
	}

	public function test_standalone_text_links_keep_a_24px_target(): void {
		$css = $this->asset( 'ran-booster.css' );

		if ( 1 !== preg_match( '/\.ran-booster-standalone-link-row,[\s\S]*?\)\s*> a,[\s\S]*?\{([^}]*)\}/', $css, $inline_rule ) ) {
			self::fail( 'Standalone link rows need a target size rule.' );
		}
		self::assertStringContainsString( 'display: inline-flex;', $inline_rule[1] );
		self::assertStringContainsString( 'min-block-size: var(--ran-booster-space-24);', $inline_rule[1] );
		if ( 1 !== preg_match( '/\.ran-booster-overview-package-links,[\s\S]*?\.ran-booster-overview-provider-link,[\s\S]*?\{([^}]*)\}/', $css, $block_rule ) ) {
			self::fail( 'Block link containers need a target size rule.' );
		}
		self::assertStringContainsString( 'min-block-size: var(--ran-booster-space-24);', $block_rule[1] );
		self::assertStringNotContainsString( 'display:', $block_rule[1] );

		// Rows that hold only a link carry the row class; links inside sentences and notice action rows do not.
		foreach (
			array(
				'views/onboarding.php',
				'views/provider/overview.php',
				'views/troubleshooting-installation.php',
			) as $file
		) {
			self::assertStringContainsString( '<p class="ran-booster-standalone-link-row"><a href=', $this->read_path( dirname( __DIR__, 2 ) . '/' . $file ), $file );
		}
	}

	public function test_table_sort_links_repository_names_and_switches_keep_a_24px_target(): void {
		$css = $this->asset( 'ran-booster.css' );

		if ( 1 !== preg_match( '/\.ran-booster-data-table > thead > tr > th > a \{[\s\S]*?\}|\.ran-booster-data-table > thead > tr > th > a,[\s\S]*?\{([^}]*)\}/', $css, $sort_rule ) ) {
			self::fail( 'Column sort links need a target size rule.' );
		}
		self::assertStringContainsString( 'display: inline-flex;', $sort_rule[0] );
		self::assertStringContainsString( 'min-block-size: var(--ran-booster-space-24);', $sort_rule[0] );
		self::assertMatchesRegularExpression( '/a\.ran-booster-repository-record__name \{\s*min-block-size: var\(--ran-booster-space-24\);/', $css );

		// The General switch keeps its visual size; its hit area is a 32px-tall pseudo-element.
		if ( 1 !== preg_match( '/button\[role="switch"\]::before \{([^}]*)\}/', $css, $switch_rule ) ) {
			self::fail( 'The General switch needs a hit area rule.' );
		}
		self::assertStringContainsString( 'inset-block: calc(-8px - var(--ran-booster-switch-border-width));', $switch_rule[1] );
	}

	private function assert_general_field_label_rule( string $css ): void {
		if ( 1 !== preg_match( '/:is\(\s*\.ran-booster-admin,\s*\.ran-booster-ui-dialog-portal\s*\)\s+:is\(\s*label:not\(([^{]*?)\),\s*\.ran-booster-settings-field > label,\s*\.ran-booster-credential-modal__form label\s*\)\s*\{([^}]*)\}/', $css, $m ) ) {
			self::fail( 'The shared form field label rule is missing.' );
		}
		self::assertStringContainsString( 'font-weight: var(--ran-booster-font-weight-semibold);', $m[2] );
		self::assertStringContainsString( 'font-size: var(--ran-booster-font-size-md);', $m[2] );
		// The documented exception list: option labels, table row names and screen reader labels only.
		$exceptions = preg_split( '/,(?![^()]*\))/', $m[1] );
		if ( false === $exceptions ) {
			self::fail( 'The label exception list could not be split.' );
		}
		self::assertSame(
			array( '.screen-reader-text', '.ran-booster-portability__credential-selection', 'td > label', ':has(input[type="checkbox"], input[type="radio"])' ),
			array_map( 'trim', $exceptions )
		);
	}

	public function test_every_form_field_label_shares_one_weight_and_size_rule(): void {
		$css = $this->asset( 'ran-booster.css' );
		$this->assert_general_field_label_rule( $css );

		// Per-label rules add layout only; none re-declares the label weight.
		foreach ( array(
			'ran-booster/65-package-settings.css' => '/\.ran-booster-settings-field > label,[^{]*\{([^}]*)\}/',
			'ran-booster/30-provider-cards.css'   => '/\.ran-booster-provider-receiver__field > label \{([^}]*)\}/',
			'ran-booster/50-troubleshooting-and-activity.css' => '/\.ran-booster-troubleshooting__fields label \{([^}]*)\}/',
			'ran-booster/30-provider-cards.css#credential-form' => '/\.ran-booster-credential-modal__form\s+label \{([^}]*)\}/',
		) as $file => $pattern ) {
			$asset_file = explode( '#', $file, 2 )[0];
			if ( 1 !== preg_match( $pattern, $this->asset( $asset_file ), $rule ) ) {
				self::fail( 'Missing label layout rule in ' . $file );
			}
			self::assertStringNotContainsString( 'font-weight', $rule[1], $file );
		}
	}

	public function test_no_component_restyles_a_form_label_outside_the_shared_rule(): void {
		// Selectors that style a label element or a label-named field class may add layout only.
		$allowed = array(
			// Option and toggle labels keep their own deliberate weight.
			'.ran-booster-admin .ran-booster-package-danger-zone__actions label',
			'.ran-booster-admin .ran-booster-settings__switch-label',
			// Paragraph (not a label element) that names a button group.
			'.ran-booster-admin .ran-booster-repository-webhook-management p.ran-booster-public-lookup-profile__label',
		);
		$files   = array_merge(
			(array) glob( dirname( __DIR__, 2 ) . '/assets/*.css' ),
			(array) glob( dirname( __DIR__, 2 ) . '/assets/ran-booster/*.css' )
		);
		$checked = 0;
		foreach ( $files as $file ) {
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $this->raw_asset( str_replace( dirname( __DIR__, 2 ) . '/assets/', '', (string) $file ) ) );
			if ( 1 > preg_match_all( '/([^{}@;]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				$selector = (string) preg_replace( '/\s+/', ' ', trim( $rule[1] ) );
				if ( 1 !== preg_match( '/(?<![\w.#-])label(?![\w-])|(?:public-lookup-profile|field|form)__label/', $selector ) ) {
					continue;
				}
				if ( 1 !== preg_match( '/(?:^|;|\s)(font-weight|font-size)\s*:/', $rule[2] ) ) {
					continue;
				}
				if ( str_contains( $selector, ':is( label:not(' ) || in_array( $selector, $allowed, true ) ) {
					continue;
				}
				++$checked;
				self::fail( basename( (string) $file ) . ' restyles a label font outside the shared label rule: ' . $selector );
			}
		}
		self::assertSame( 0, $checked );
	}

	public function test_form_controls_share_one_border_token_and_components_do_not_override_it(): void {
		$foundations = $this->raw_asset( 'ran-booster/00-foundations.css' );
		self::assertSame( 1, preg_match( '/--ran-booster-control-border:\s*var\(--ran-booster-color-neutral-450\);/', $foundations ), 'The control border token must resolve to #767676 (4.5:1 on white, 4:1 on the grey page).' );
		self::assertStringContainsString( '--ran-booster-color-neutral-450: #767676;', $foundations );

		$primitives = $this->raw_asset( 'ran-booster/25-admin-primitives.css' );
		self::assertSame( 1, preg_match( '/\.ran-booster-admin\s*:is\(\s*select,\s*textarea,\s*input:is\([^)]*\[type="text"\][^)]*\[type="search"\][^)]*\)\s*\):not\(:disabled, :focus\)\s*\{\s*border-color: var\(--ran-booster-control-border\);\s*\}/', $primitives ), 'The shared control border rule is missing.' );

		$offenders   = array();
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		foreach ( false === $stylesheets ? array() : $stylesheets as $file ) {
			if ( str_ends_with( $file, '25-admin-primitives.css' ) || str_ends_with( $file, '00-foundations.css' ) ) {
				continue;
			}
			$css = $this->read_path( $file );
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				$selector = (string) preg_replace( '/\s+/', ' ', trim( $rule[1] ) );
				// Native text controls only: checkbox, radio and switch rules, ::file-selector-button, and :has() wrappers are not text-control borders.
				if ( 1 !== preg_match( '/(?:^|[\s,>])(?:select|textarea|input\[type="(?:text|search|password|url|email|number)"\])(?=[\s,:{]|$)/', $selector ) || str_contains( $selector, ':has(' ) || str_contains( $selector, 'switch' ) ) {
					continue;
				}
				if ( 1 === preg_match( '/(?:^|;|\s)border(?:-color)?:\s*(?!0\b|none)[^;]*;?/', $rule[2], $border ) && ! str_contains( $border[0], 'var(--ran-booster-control-border)' ) && 1 !== preg_match( '/var\(--wpds-color-stroke-(?:interactive-neutral-(?:active|disabled)|focus)\)/', $border[0] ) ) {
					$offenders[] = basename( $file ) . ': ' . $selector . ' => ' . trim( $border[0] );
				}
			}
		}

		self::assertSame( array(), $offenders, 'Text controls take their border colour from the shared --ran-booster-control-border rule, not from per-component overrides.' );
	}

	public function test_disclosure_hosts_own_their_margins_and_prominent_rules_stay_scoped(): void {
		$css              = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$package_settings = $this->asset( 'ran-booster/65-package-settings.css' );
		$release_css      = $this->asset( 'ran-booster-release-management.css' );
		self::assertStringContainsString( '> details[data-ran-booster-ui-disclosure-fallback] {' . "\n\t" . 'margin: 0;', $css );
		foreach ( array( 'troubleshooting-logging', 'troubleshooting-evidence', 'provider-webhook-setup', 'package-advanced-settings', 'package-release-track', 'package-danger-zone' ) as $kind ) {
			self::assertStringContainsString( 'data-ran-booster-ui-disclosure="' . $kind . '"', $css, $kind );
		}
		foreach ( array( 'repository-webhook-setup', 'repository-release-readiness', 'repository-release-workflow', 'package-branch-settings', 'package-release-workflow-yaml' ) as $removed ) {
			self::assertStringNotContainsString( 'data-ran-booster-ui-disclosure="' . $removed . '"', $css, $removed );
		}
		// Stacked Update source disclosures take one 12px gap with no additive child top margins.
		self::assertMatchesRegularExpression( '/\.ran-booster-package-source-pane\.ran-booster-branch-pane--direct\s*\{[^}]*gap:\s*var\(--ran-booster-space-12\);/s', $package_settings );
		self::assertMatchesRegularExpression( '/\.ran-booster-package-source-pane\.ran-booster-branch-pane--direct\s*>\s*\.ran-booster-package-source-readiness\s*\{\s*margin-block-start:\s*0;\s*\}/s', $package_settings );
		self::assertMatchesRegularExpression( '/\.ran-booster-release-stack\s*\{[^}]*gap:\s*var\(--ran-booster-space-12\);/s', $release_css );
		self::assertMatchesRegularExpression( '/\[data-ran-booster-ui-disclosure="package-release-track"\]\s*\{\s*margin-block-start:\s*var\(--ran-booster-space-12\);\s*\}/s', $css );
		// A prominent header rule must name the host's own disclosure, never every nested one.
		self::assertSame( 0, preg_match( '/density="prominent"\]\s+\.ran-booster-ui-disclosure__header/', $css ) );
	}

	/**
	 * The Card's trailing-block reset zeroes the last child's bottom margin at
	 * any depth, so space below or above a nested disclosure must come from
	 * container padding or the following host's top margin (#765, #746).
	 */
	public function test_nested_disclosure_gaps_survive_the_card_trailing_block_reset(): void {
		$activity   = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		$responsive = $this->asset( 'ran-booster/80-responsive.css' );
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );

		// The Activity details cell, not its details host, owns the inset below the disclosure.
		self::assertMatchesRegularExpression( '/\.ran-booster-attempt-row__details-cell \{[^}]*\n\tpadding-block: 0 var\(--ran-booster-space-12\);/', $activity );
		self::assertDoesNotMatchRegularExpression( '/\.ran-booster-attempt-row__details \{[^}]*margin-block/', $activity );
		self::assertDoesNotMatchRegularExpression( '/\.ran-booster-attempt-row__details-cell \{\s*padding: 0;/', $responsive );

		// The diagnostic report disclosure keeps the logging disclosure's gap after its action.
		self::assertMatchesRegularExpression( '/\[data-ran-booster-ui-disclosure="troubleshooting-evidence"\]\s*\)\s*\{\s*margin-block-start: var\(--ran-booster-space-16\);/', $primitives );
	}

	public function test_every_public_disclosure_shares_one_open_header_divider(): void {
		$css           = $this->asset( 'ran-booster.css' );
		$documentation = $this->asset( 'ran-booster-documentation.css' );

		// One shadow, outside the box model, for every public kind and its native fallback.
		self::assertMatchesRegularExpression(
			'/@media screen \{\s+\.ran-booster-admin\s+\[data-ran-booster-ui-disclosure\]\s+\.ran-booster-ui-disclosure\[data-open\]\s+> \.ran-booster-ui-disclosure__header,\s+\.ran-booster-admin\s+\[data-ran-booster-ui-disclosure\]\s+> details\[data-ran-booster-ui-disclosure-fallback\]\[open\]\s+> summary \{\s+box-shadow: 0 1px 0 var\(--ran-booster-divider\);/',
			$css
		);
		// Documentation no longer carries a private mounted copy, so no kind can drift from the shared divider.
		self::assertDoesNotMatchRegularExpression(
			'/\[data-ran-booster-ui-disclosure="documentation"\]\s+\.ran-booster-ui-disclosure\[data-open\]/',
			$documentation
		);
		self::assertMatchesRegularExpression(
			'/\.ran-booster-documentation__section\.ran-booster-disclosure\[open\]\s+> summary \{\s+border-block-end: 0;\s+box-shadow: 0 1px 0 var\(--ran-booster-divider\);/',
			$documentation
		);
	}

	public function test_notice_disclosures_take_a_full_width_row_below_the_icon_and_message(): void {
		$css = $this->asset( 'ran-booster/25-admin-primitives.css' );

		if ( 1 !== preg_match( '/\.ran-wp-ui-notice > \[data-ran-booster-ui-disclosure\] \{([^}]*)\}/', $css, $rule ) ) {
			self::fail( 'The notice disclosure row rule is missing.' );
		}
		// Spans every column of the Notice grid and auto-places onto its own row below title, description and actions.
		self::assertStringContainsString( 'grid-column: 1 / -1;', $rule[1] );
		self::assertStringNotContainsString( 'grid-row: 2;', $rule[1] );
		self::assertStringContainsString( 'min-inline-size: 0;', $rule[1] );
		// The gap above comes from the shared spacing token, never a literal, and the rule adds no padding, border or colour.
		self::assertStringContainsString( 'margin-block-start: var(--wpds-dimension-gap-md);', $rule[1] );
		self::assertStringNotContainsString( 'padding', $rule[1] );
		self::assertStringNotContainsString( 'color', $rule[1] );
		self::assertStringNotContainsString( 'border', $rule[1] );
		self::assertDoesNotMatchRegularExpression( '/\.ran-wp-ui-notice__description\s*>\s*\[data-ran-booster-ui-disclosure\]/', $css );
	}

	public function test_notice_views_print_their_disclosure_after_the_icon(): void {
		$display = $this->source( 'RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php' );

		// Each failure notice closes its message column, prints the icon, then the disclosure, then closes the notice.
		self::assertSame( 1, preg_match_all( '/<\/div><\?php [^;]*print_intent\( \'warning\' \); \?>\s*<\?php \$this->render_failure_help\( \$failure_code, \'\', \$status_reason \); \?><\/div>/', $display ) );
		self::assertSame( 1, preg_match_all( '/print_intent\( \$intent \); \?>\s*<\?php if \( ! \$successful && \$this->is_diagnostic_code\( \$code \) \) \{ \?>\s*<\?php \$this->render_failure_help\( \$code, \$message, \$reason, \$detail \); \?>\s*<\?php \} \?>\s*<\/div>/', $display ) );
	}

	public function test_picker_and_credential_dialogs_retain_keyboard_focus_and_body_lock_contracts(): void {
		$credential_script = $this->asset( 'ran-booster-secure-inputs.js' );
		$picker_script     = $this->asset( 'ran-booster-repository-picker.js' );

		// Repository lookup renders inline without a dialog portal or body scroll lock.
		self::assertStringNotContainsString( 'dialog.Portal', $picker_script );
		self::assertStringNotContainsString( 'ran-booster-repository-picker-open', $picker_script );
		self::assertStringNotContainsString( 'trapFocus(', $picker_script );
		self::assertStringContainsString( 'data-ran-booster-repository-lookup', $picker_script );
		self::assertStringNotContainsString( 'trapFocus(', $credential_script );
		self::assertStringNotContainsString( "'ran-booster-repository-picker-open'", $credential_script );
		self::assertSame( 3, substr_count( $credential_script, 'window.ranBoosterOpenDialog(button, form, {' ) );
		self::assertStringContainsString( 'window.ranBoosterOpenDialog(trigger, form, {', $credential_script );
		self::assertStringContainsString( '.ran-booster-open-delete-credential-modal', $credential_script );
		self::assertStringContainsString( 'populateDeleteCredentialModal(modal, button);', $credential_script );
		self::assertStringContainsString( ': () => cancel,', $credential_script );
		self::assertStringContainsString( 'confirmButton.disabled = (!usageKnown || inUse) && !showReplacement;', $credential_script );
		self::assertStringContainsString( "'replace_credential'", $credential_script );
		self::assertStringContainsString( "? 'ran_booster[secret]'", $credential_script );
		self::assertStringContainsString( ": 'ran_booster[label]'", $credential_script );
		self::assertStringContainsString( 'disablePointerDismissal: true', $credential_script );
		self::assertStringContainsString( 'data-credential-cancel', $credential_script );

		self::assertStringContainsString( "querySelector('.ran-booster-secret-input')", $credential_script );
		self::assertStringContainsString( "'ran-booster:provider-tasks-ready'", $credential_script );
		self::assertStringContainsString( "event.target.closest?.('[data-copy-value-button]')", $credential_script );
		self::assertStringContainsString( 'initCredentialSettings();', $credential_script );
	}

	public function test_credential_secret_field_keeps_saved_state_separate_from_the_empty_native_input(): void {
		$modals = $this->view( 'provider/modals.php' );
		$script = $this->asset( 'ran-booster-secure-inputs.js' );
		$styles = $this->asset( 'ran-booster-onboarding.css' );
		$dialog = $this->asset( 'ran-booster/30-provider-cards.css' );

		self::assertStringContainsString( 'class="ran-booster-credential-modal__form" autocomplete="off"', $modals );
		self::assertStringContainsString( 'id="ran-booster-access-secret" type="password"', $modals );
		self::assertStringContainsString( 'autocomplete="one-time-code" autocapitalize="none" spellcheck="false"', $this->view( 'provider/secret-field.php' ) );
		self::assertStringContainsString( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', $modals );
		self::assertStringContainsString( "data-show-label=\"<?php esc_attr_e( 'Show credential secret'", $modals );
		self::assertStringContainsString( "data-hide-label=\"<?php esc_attr_e( 'Hide credential secret'", $modals );
		self::assertStringContainsString( 'data-access-secret-visibility', $modals );
		self::assertStringContainsString( 'aria-describedby="<?php echo esc_attr( $access_secret_describedby ); ?>"', $modals );
		self::assertStringContainsString( 'class="description ran-booster-secret-help"', $modals );
		self::assertStringContainsString( 'hidden disabled><span class="ran-booster-secret-visibility-icon" data-access-secret-visibility-icon data-icon-state="eye"', $modals );
		self::assertStringNotContainsString( 'value="••••', $modals );
		self::assertStringNotContainsString( 'autocomplete="new-password"', substr( $modals, 0, (int) strpos( $modals, 'data-credential-modal="webhook"' ) ) );
		self::assertStringContainsString( "secretInput.dataset.saved === 'true'", $script );
		self::assertStringContainsString( "? '••••••••••'", $script );
		self::assertStringContainsString( "visibility.hidden = input.value === '';", $script );
		self::assertStringContainsString( "input.type = showing ? 'text' : 'password';", $script );
		self::assertStringNotContainsString( 'Example token format:', $script );
		self::assertStringContainsString( '.ran-booster-portability__password-visibility[hidden]', $styles );
		self::assertStringContainsString( 'ran-booster-credential-modal__field-row', $modals );
		self::assertStringContainsString( 'Expiry / removal date', $modals );
		self::assertStringContainsString( 'Enter the Git provider expiry date, or choose an earlier one.', $modals );
		self::assertStringContainsString( 'A known Git provider expiry is the latest date allowed.', $modals );
		self::assertStringContainsString( 'Automatically remove this saved credential after this date', $modals );
		self::assertStringNotContainsString( 'ran_booster[destroy_on]', $modals );
		self::assertStringNotContainsString( 'ran-booster-credential-destroy-date', $modals );
		self::assertStringContainsString( "const input = form.elements['ran_booster[expires_on]'];", $script );
		self::assertStringContainsString( "button.getAttribute('data-destroy-on') ||", $script );
		self::assertStringContainsString( "button.getAttribute('data-provider-expires-on') || ''", $script );
		self::assertStringContainsString( 'expiryInput.dataset.originalValue = expiryInput.value;', $script );
		self::assertStringContainsString( "expiryInput.dataset.replacementStarted = 'true';", $script );
		self::assertStringContainsString( 'data-provider-expires-on=', $this->view( 'provider/credentials.php' ) );
		self::assertMatchesRegularExpression( '/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\s+\.ran-booster-credential-modal__field-row \{/', $dialog );
		self::assertStringContainsString( 'grid-template-columns: minmax(0, 1fr) minmax(180px, 0.7fr);', $dialog );
		self::assertStringContainsString( "\$kind['short_label'] ?? \$kind['label']", $modals );
	}

	public function test_webhook_secret_field_keeps_managed_suggestions_and_saved_state_separate_from_browser_autofill(): void {
		$modals       = $this->view( 'provider/modals.php' );
		$secret_field = $this->view( 'provider/secret-field.php' );
		$manual_setup = $this->view( 'provider/manual-setup.php' );
		$script       = $this->asset( 'ran-booster-secure-inputs.js' );

		self::assertStringContainsString( 'data-credential-modal="webhook"', $modals );
		self::assertStringContainsString( 'class="ran-booster-credential-modal__form" autocomplete="off"', substr( $modals, (int) strpos( $modals, 'data-credential-modal="webhook"' ) ) );
		self::assertStringContainsString( 'name="ran_booster[target]" class="regular-text" data-webhook-target', $modals );
		self::assertStringContainsString( 'data-webhook-target-options="owner"', $modals );
		self::assertStringContainsString( 'data-webhook-target-options="repository"', $modals );
		self::assertStringContainsString( 'No managed owners available', $modals );
		self::assertStringContainsString( 'No managed repositories available', $modals );
		self::assertStringNotContainsString( '<datalist', $modals );
		self::assertStringContainsString( "\$secret_field_id              = 'ran-booster-webhook-secret';", $modals );
		self::assertStringContainsString( "require __DIR__ . '/secret-field.php';", $modals );
		self::assertStringContainsString( "require __DIR__ . '/secret-field.php';", $manual_setup );
		self::assertStringContainsString( 'type="password"', $secret_field );
		self::assertStringContainsString( 'autocomplete="one-time-code" autocapitalize="none" spellcheck="false"', $secret_field );
		self::assertStringContainsString( 'autocomplete="off" autocapitalize="none" spellcheck="false"', $modals );
		self::assertStringContainsString( 'data-add-placeholder="<?php echo esc_attr( $secret_add_placeholder ); ?>"', $secret_field );
		self::assertStringContainsString( 'data-webhook-secret-visibility', $secret_field );
		self::assertStringContainsString( 'hidden disabled><span class="ran-booster-secret-visibility-icon" data-webhook-secret-visibility-icon data-icon-state="eye"', $secret_field );
		self::assertStringNotContainsString( 'value="••••', $modals );
		self::assertStringNotContainsString( 'value="••••', $secret_field );
		self::assertStringContainsString( 'Booster will not reveal a saved secret again', $modals );
		self::assertStringContainsString( "secretInput.dataset.saved = isEdit ? 'true' : 'false';", $script );
		self::assertStringContainsString( "? '••••••••••'", $script );
		self::assertStringContainsString( "visibility.hidden = secret.value === '';", $script );
	}

	public function test_first_settings_group_keeps_its_ruled_heading_and_padding_inside_the_settings_card_body(): void {
		$css = $this->asset( 'ran-booster/65-package-settings.css' );
		if ( 1 !== preg_match( '/\n\t\.ran-booster-settings__group:first-of-type \{([^}]*)\}/', $css, $m ) ) {
			self::fail( 'The first settings group rule is missing.' );
		}
		// Every Settings group keeps the same ruled legend and 16px heading padding; the first group drops only its top margin.
		self::assertStringContainsString( 'margin-block-start: 0;', $m[1] );
		self::assertStringNotContainsString( 'padding-block-start', $m[1] );
		self::assertStringNotContainsString( 'border-block-start', $m[1] );
		self::assertStringNotContainsString( 'display', $m[1] );
		self::assertStringNotContainsString( 'font', $m[1] );
		// It is scoped to the Settings Card body, never to every Card (the old content-wide first-of-type rule removed other pages' dividers).
		self::assertMatchesRegularExpression( '/\.ran-booster-admin\s*\.ran-booster-settings__card-body\s*> \[data-ran-booster-general-scope\]:nth-child\(\s*1 of \[data-ran-booster-general-scope\]\s*\)\s*\.ran-booster-settings__group:first-of-type \{/', $css );
		self::assertStringNotContainsString( '.ran-booster-card__content > [data-ran-booster-general-scope]', str_replace( array( "\n", "\t" ), ' ', $css ) );
		// Every group uses the shared ruled-legend divider and heading padding.
		if ( 1 !== preg_match( '/\n\.ran-booster-admin \.ran-booster-settings__group \{([^}]*)\}/', $css, $group ) ) {
			self::fail( 'The shared settings group rule is missing.' );
		}
		self::assertStringContainsString( 'border-block-start: 1px solid var(--ran-booster-divider);', $group[1] );
		self::assertStringContainsString( 'padding-block-start: var(--ran-booster-space-16);', $group[1] );
	}

	public function test_settings_cards_share_one_inline_inset_for_header_body_and_footer(): void {
		$css = $this->asset( 'ran-booster/65-package-settings.css' );
		// One declaration owns the value; nothing else in the Settings Card rules spells 24px.
		self::assertSame( 1, preg_match_all( '/--ran-booster-settings-card-inset: var\(--ran-booster-header-inset-inline\);/', $css ) );
		self::assertMatchesRegularExpression( '/\.ran-booster-settings__card \{\s*--ran-booster-settings-card-inset:/', $css );
		// The header (mounted button, native summary and body-less header row) takes the same inset from the shared header rules, so no Settings rule sets it.
		self::assertDoesNotMatchRegularExpression( '/settings__card\[data-ran-booster-ui-disclosure="settings-card"\]/', $css );
		self::assertDoesNotMatchRegularExpression( '/settings__card\s*\.ran-booster-troubleshooting__entry-row/', $css );
		self::assertMatchesRegularExpression( '/__entry-row \{[^}]*padding: 16px var\(--ran-booster-header-inset-inline\);/', $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' ) );
		// Settings and Installation headers (mounted button and native summary) override block padding only; their inline inset is the shared header token.
		$activity = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		self::assertMatchesRegularExpression( '/\[data-ran-booster-ui-disclosure="settings-card"\]\s*\)\s*> \*[^{]*\[role="button"\],[^{]*> summary \{\s*padding-block: 16px;\s*\}/', $activity );
		self::assertDoesNotMatchRegularExpression( '/\[data-ran-booster-ui-disclosure="settings-card"\][^{]*\{[^}]*padding-inline/', $activity );
		// Body and footer use the same token.
		self::assertStringContainsString( 'padding: var(--ran-booster-space-16) var(--ran-booster-settings-card-inset);', $css );
		self::assertStringContainsString( 'margin-inline: calc(-1 * var(--ran-booster-settings-card-inset));', $css );
		if ( 1 !== preg_match( '/\.ran-booster-settings__card-body--footed \{\s*padding-block-end: 0;/', $css ) ) {
			self::fail( 'The footed body rule is missing.' );
		}
		// The vertical header padding is still the shared 16px.
		self::assertStringContainsString( 'padding-block: 16px;', $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' ) );
	}

	public function test_storage_facts_inline_short_rows_and_align_the_note_with_the_field_text(): void {
		$css = $this->asset( 'ran-booster-onboarding.css' );
		if ( 1 !== preg_match( '/__storage-fact--inline \{([^}]*)\}/', $css, $inline ) ) {
			self::fail( 'The inline storage fact rule is missing.' );
		}
		self::assertStringContainsString( 'display: flex;', $inline[1] );
		self::assertStringContainsString( 'align-items: baseline;', $inline[1] );
		self::assertStringContainsString( 'gap: var(--ran-booster-space-12);', $inline[1] );
		self::assertMatchesRegularExpression( '/__storage-fact--inline\s*> :is\(dt, dd\) \{\s*margin: 0;/', $css );
		// The note's inset is the field's own padding plus border, from the same custom properties the field uses.
		self::assertMatchesRegularExpression( '/--ran-booster-storage-field-inset: calc\(\s*var\(--ran-booster-storage-field-padding-inline\) \+\s*var\(--ran-booster-storage-field-border\)\s*\);/', $css );
		self::assertMatchesRegularExpression( '/padding-inline: var\(\s*--ran-booster-storage-field-padding-inline,/', $css );
		self::assertStringContainsString( 'border: var(--ran-booster-storage-field-border, 1px) solid', $css );
		// WordPress core gives code a 1px inline margin; the field resets it so the note's inset is exactly padding plus border.
		self::assertMatchesRegularExpression( '/__storage-facts code \{\s*display: block;\s*margin-inline: 0;/', $css );
		if ( 1 !== preg_match( '/__storage-facts-note \{([^}]*)\}/', $css, $note ) ) {
			self::fail( 'The storage facts note rule is missing.' );
		}
		self::assertStringContainsString( 'margin-block: var(--ran-booster-space-6) 0;', $note[1] );
		self::assertStringContainsString( 'margin-inline: var(--ran-booster-storage-field-inset) 0;', $note[1] );
		// Only the path rows stay stacked, so the view marks the short rows rather than the long ones.
		self::assertSame( 2, substr_count( $this->view( 'settings-storage.php' ), 'ran-booster-onboarding__storage-fact--inline' ) );
	}

	public function test_narrow_card_headers_give_the_strapline_the_full_header_width(): void {
		$css = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		self::assertMatchesRegularExpression( '/\.ran-booster-troubleshooting__installation-entry \{\s*container-type: inline-size;/', $css );
		if ( 1 !== preg_match( '/@container \(max-width: 40rem\) \{(.*?)\n\}\n/s', $css, $narrow ) ) {
			self::fail( 'The narrow Card header container query is missing.' );
		}
		$narrow = $narrow[1];
		// The mounted button, the native summary and the body-less row become one grid.
		self::assertMatchesRegularExpression( '/\[role="button"\],[^{]*> summary,[^{]*__entry-row \{[^}]*display: grid;[^}]*grid-template-columns: minmax\(0, 1fr\) auto auto;/', $narrow );
		// The wrappers stop generating boxes so title, badge, chevron and strapline are the grid items.
		self::assertMatchesRegularExpression( '/:first-child,[^{]*> \[aria-hidden="true"\],[^{]*__entry-heading \{\s*display: contents;/', $narrow );
		self::assertMatchesRegularExpression( '/__entry-title \{\s*grid-row: 1;\s*grid-column: 1;/', $narrow );
		self::assertMatchesRegularExpression( '/__entry-meta\s*\) \{\s*grid-row: 1;\s*grid-column: 2;/', $narrow );
		// The native chevron takes the mounted chevron's column, so nothing moves on mount.
		self::assertMatchesRegularExpression( '/> :last-child,[^{]*> summary::after \{\s*grid-row: 1;\s*grid-column: 3;/', $narrow );
		// The native summary outranks the shared fallback summary flex rule.
		self::assertStringContainsString( "__installation-entry[data-ran-booster-ui-disclosure]\n\t\t> details[data-ran-booster-ui-disclosure-fallback]\n\t\t> summary,", $narrow );
		// The strapline spans every column on its own row under the title, badge and chevron.
		self::assertMatchesRegularExpression( '/__entry-description \{\s*grid-row: 2;\s*grid-column: 1 \/ -1;/', $narrow );
		// The padding belongs to the header rules (16px Installation, 24px Settings), never to the narrow rule.
		self::assertStringNotContainsString( 'padding', $narrow );
		// The wide layout and the markup stay as they were: no viewport media query carries these rules.
		self::assertDoesNotMatchRegularExpression( '/@media[^{]*\{[^@]*display: contents/', $css );
	}

	public function test_settings_cards_leave_no_orphaned_panel_card_or_storage_details_rules(): void {
		$settings   = $this->asset( 'ran-booster/65-package-settings.css' );
		$onboarding = $this->asset( 'ran-booster-onboarding.css' );
		self::assertStringNotContainsString( '.ran-booster-settings > .ran-booster-panel', $settings );
		self::assertStringNotContainsString( '.ran-booster-settings__general > .ran-booster-panel', $settings );
		self::assertStringNotContainsString( 'data-ran-booster-card="settings"', $settings );
		self::assertStringNotContainsString( 'data-ran-booster-card="settings"', $onboarding );
		self::assertStringNotContainsString( 'ran-booster-onboarding__storage-details', $onboarding );
		self::assertStringNotContainsString( 'aria-labelledby="ran-booster-storage"', $onboarding );
	}

	public function test_settings_cards_reuse_the_disclosure_header_divider_and_own_a_footer_band(): void {
		$settings   = $this->asset( 'ran-booster/65-package-settings.css' );
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		// Header: the prominent shared Disclosure header takes the shared trigger block padding and section inline inset; Installation and Settings headers override only the block padding to 16px, closed and open (see the Installation contract above).
		self::assertMatchesRegularExpression( '/\[data-ran-booster-ui-disclosure-density="prominent"\]\s*> \*\s*> \.ran-booster-ui-disclosure\s*> \.ran-booster-ui-disclosure__header\s*> \[role="button"\] \{\s*padding: var\(--ran-booster-header-trigger-inset-block\)\s*var\(--ran-booster-header-inset-inline\);/', $primitives );
		// Divider under the header only while open, from the shared rule for every Disclosure (no Settings copy).
		self::assertMatchesRegularExpression( '/\.ran-booster-ui-disclosure\[data-open\]\s*> \.ran-booster-ui-disclosure__header,[^{]*> summary \{\s*box-shadow: 0 1px 0 var\(--ran-booster-divider\);/', $primitives );
		self::assertStringNotContainsString( 'settings-card', $primitives );
		// Body inset and the Card gap.
		self::assertMatchesRegularExpression( '/\.ran-booster-settings__card \{[^}]*margin-block: 0 var\(--ran-booster-card-gap\);/', $settings );
		// An open body keeps 16px above its content, the shared 32px Card block-end inset below it and 24px at the sides.
		self::assertMatchesRegularExpression( '/\.ran-booster-settings__card-body\.ran-booster-disclosure__body \{\s*padding-block: var\(--ran-booster-space-16\)\s*var\(--ran-booster-card-inset-block-end\);\s*padding-inline: var\(--ran-booster-settings-card-inset\);/', $settings );
		self::assertMatchesRegularExpression( '/\.ran-booster-settings__card-body:not\(\s*\.ran-booster-settings__card-body--footed\s*\)\s*> :last-child\s*\.ran-booster-settings__group:last-of-type \{\s*margin-block-end: 0;/', $settings );
		// Footer: full-width band, 1px divider above, 16px 24px padding, action at the start; it bleeds through the body inset
		// and the footed body drops its bottom padding so the band meets the Card edge.
		if ( 1 !== preg_match( '/\.ran-booster-settings__save-actions\.ran-booster-settings__card-footer \{([^}]*)\}/', $settings, $footer ) ) {
			self::fail( 'The Settings Card footer rule is missing.' );
		}
		self::assertStringContainsString( 'display: flex;', $footer[1] );
		self::assertStringContainsString( 'justify-content: flex-start;', $footer[1] );
		self::assertStringContainsString( 'margin-inline: calc(-1 * var(--ran-booster-settings-card-inset));', $footer[1] );
		self::assertStringContainsString( 'padding: var(--ran-booster-space-16) var(--ran-booster-settings-card-inset);', $footer[1] );
		self::assertStringContainsString( 'border-block-start: 1px solid var(--ran-booster-divider);', $footer[1] );
		self::assertMatchesRegularExpression( '/\.ran-booster-settings__card-body--footed \{\s*padding-block-end: 0;/', $settings );
		// The footer lives in the body, so a collapsed Card hides it: no rule may force it visible or take it out of the panel.
		self::assertStringNotContainsString( 'card-footer[hidden]', $settings );
		self::assertDoesNotMatchRegularExpression( '/card-footer[^{]*\{[^}]*(position: (fixed|sticky)|display: contents)/', $settings );
		// Native fallback: the same body and footer sit inside the details element, which hides them when closed.
		$view = $this->view( 'settings-general.php' );
		self::assertMatchesRegularExpression( '/<\/fieldset><div class="ran-booster-settings__save-actions ran-booster-settings__card-footer" data-ran-booster-card-footer><button id="ran-booster-save-numeric-bottom"/', $view );
	}

	public function test_logging_capture_actions_use_the_shared_footer_band_without_local_chrome(): void {
		$onboarding      = $this->asset( 'ran-booster-onboarding.css' );
		$troubleshooting = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		$view            = $this->view( 'debug-capture.php' );

		// The old local footer padding, border and inline-inset rules are gone; Debug Capture lives in Troubleshooting, not Onboarding.
		self::assertStringNotContainsString( '.ran-booster-debug-capture', $onboarding );
		self::assertDoesNotMatchRegularExpression( '/\.ran-booster-debug-capture__footer \{[^}]*(padding|border-(block|inline|top|bottom))/', $troubleshooting );
		self::assertStringNotContainsString( '.ran-booster-debug-capture__footer) {', $troubleshooting );
		self::assertMatchesRegularExpression( '/\.ran-booster-card-footer\.ran-booster-debug-capture__footer \{\s*margin-block-start: var\(--ran-booster-card-gap\);/', $troubleshooting );
		self::assertMatchesRegularExpression( '/\.ran-booster-debug-capture__body \{\s*padding: 0;/', $troubleshooting );
		self::assertMatchesRegularExpression( '/\.ran-booster-debug-capture__events textarea \{\s*display: block;/', $troubleshooting );
		self::assertMatchesRegularExpression( '/\.ran-booster-debug-capture__primary-actions \{[^}]*gap: var\(--ran-booster-space-12\);/', $troubleshooting );
		// The footed Card content overrides the Card padding for the Logging panel as it does for Diagnostics.
		self::assertMatchesRegularExpression( '/\[data-ran-booster-card="troubleshooting"\]\.ran-booster-card\s*\.ran-booster-card__content\.ran-booster-card__content--footed \{\s*padding-block-end: 0;/', $troubleshooting );
		self::assertStringContainsString( 'class="ran-booster-card-footer ran-booster-debug-capture__footer"', $view );
		self::assertStringNotContainsString( 'class="ran-booster-debug-capture__footer"', $view );
	}

	public function test_troubleshooting_card_footed_content_overrides_the_card_padding(): void {
		$css = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );

		// The Card padding (four classes) must not beat the shared footed modifier on the Diagnostics Card.
		self::assertMatchesRegularExpression( '/\[data-ran-booster-card="troubleshooting"\]\.ran-booster-card\s*\.ran-booster-card__content\.ran-booster-card__content--footed \{\s*padding-block-end: 0;/', $css );
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 782px\) \{[^@]*\.ran-booster-card__content\.ran-booster-card__content--footed \{\s*padding-block-end: 0;/', $css );
		// The Diagnostic report Card takes the same footed override: its view marks the Card content footed and the disclosure keeps 16px above and 24px below.
		$view = $this->view( 'troubleshooting.php' );
		self::assertStringContainsString( "array( 'diagnostics', 'support-report' )", $view );
		self::assertMatchesRegularExpression( '/\.ran-booster-troubleshooting__support-disclosure \{\s*margin-block: var\(--ran-booster-space-16\) var\(--ran-booster-space-24\);/', $css );
		// The band bleeds by the same inline inset the Card pads with, narrow or wide.
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 782px\) \{[^@]*--ran-booster-card-inset-inline: var\(--ran-booster-space-18\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-troubleshooting__results-card \{\s*margin-block-start: var\(--ran-booster-card-gap\);/', $css );
		// The diagnostics results frame takes the shared collection frame and the Activity gap, with no table-wrap overrides of its own.
		self::assertMatchesRegularExpression( '/\.ran-booster-troubleshooting__results\s*> \.ran-booster-collection \{\s*margin-block-start: var\(--ran-booster-card-gap\);/', $css );
		self::assertStringNotContainsString( 'ran-booster-troubleshooting__table-wrap', $css );
	}

	/**
	 * The Advanced settings summary stacks on narrow screens through the shared
	 * prominent Disclosure header: it wraps, then the status line takes its own
	 * start-aligned row while the chevron stays on the title row.
	 */
	public function test_advanced_settings_summary_stacks_on_narrow_screens(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );

		if ( 1 !== preg_match( '/disclosure-density(?:="prominent")?\]\s*> \*\s*> \.ran-booster-ui-disclosure\s*> \.ran-booster-ui-disclosure__header\s*> \[role="button"\]\s*> :first-child \{([^}]*)\}/', $primitives, $header ) ) {
			self::fail( 'The shared Disclosure header content rule is missing.' );
		}
		self::assertStringContainsString( 'flex-wrap: wrap;', $header[1] );

		if ( 1 !== preg_match( '/@media screen and \(max-width: 480px\) \{\s*\.ran-booster-admin\s*\[data-ran-booster-ui-disclosure="package-advanced-settings"\]\s*> \*\s*> \.ran-booster-ui-disclosure\s*> \.ran-booster-ui-disclosure__header\s*\.ran-booster-ui-disclosure__meta \{([^}]*)\}(.*?)\n\}/s', $primitives, $narrow ) ) {
			self::fail( 'The narrow Advanced settings summary rule is missing.' );
		}
		self::assertStringContainsString( 'flex: 1 1 100%;', $narrow[1] );
		self::assertStringContainsString( 'margin-inline: 0;', $narrow[1] );
		// The native fallback keeps its chevron on the title row; the note wraps in the first column like the mounted header.
		self::assertStringContainsString( 'grid-template-columns: minmax(0, 1fr) auto;', $narrow[2] );
		self::assertStringContainsString( 'grid-column: 1;', $narrow[2] );
		self::assertStringContainsString( 'grid-row: 1;', $narrow[2] );
		self::assertDoesNotMatchRegularExpression( '/margin-(?:left|right)\s*:/', $narrow[0] );
	}

	/**
	 * The inactive Branch settings card is de-emphasised with the muted text
	 * colour, not whole-card opacity, so its text and links keep 4.5:1.
	 */
	public function test_inactive_branch_settings_keep_text_contrast(): void {
		$settings = $this->asset( 'ran-booster/65-package-settings.css' );

		if ( 1 !== preg_match( '/\.ran-booster-branch-settings\.is-inactive\s*:is\(label, h4, strong\) \{([^}]*)\}/', $settings, $text ) ) {
			self::fail( 'The inactive Branch settings text rule is missing.' );
		}
		self::assertStringContainsString( 'color: var(--ran-booster-text-muted);', $text[1] );
		self::assertDoesNotMatchRegularExpression( '/\.ran-booster-branch-settings\.is-inactive\s*\{[^}]*opacity/', $settings );
		self::assertMatchesRegularExpression( '/\.ran-booster-branch-settings\.is-inactive\s*\.ran-booster-status-icon \{\s*opacity: 0\.58;/', $settings );
	}

	/**
	 * The snackbar host pins full mount opacity over Framer Motion fade-ins,
	 * supplies neutral WPDS defaults, and keeps action/link contrast across states.
	 */
	public function test_snackbar_host_pins_mount_opacity_neutral_defaults_and_action_contrast(): void {
		$css = $this->asset( 'ran-booster/15-enhanced-mutations.css' );

		self::assertMatchesRegularExpression(
			'/\.ran-booster-snackbar-host\s+\.components-snackbar-list\s+:has\(\.components-snackbar-list__notice-container\)\s*\{[^}]*opacity:\s*1\s*!important;/s',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\.ran-booster-snackbar-host \.components-snackbar \{[^}]*--ran-booster-snackbar-surface:\s*var\(\s*--wpds-color-background-surface-neutral-strong\s*\);[^}]*--ran-booster-snackbar-text:\s*var\(--wpds-color-foreground-content-neutral\);/s',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\.ran-booster-snackbar-host \.components-snackbar \.components-snackbar__content \{[^}]*color:\s*var\(--ran-booster-snackbar-text\);/s',
			$css
		);
		self::assertStringContainsString( '.components-snackbar__action.components-external-link,', $css );
		self::assertMatchesRegularExpression(
			'/:is\(:hover,\s*:active,\s*:focus-visible\)\s*\{\s*color:\s*var\(--ran-booster-snackbar-text\);/s',
			$css
		);
	}
}
