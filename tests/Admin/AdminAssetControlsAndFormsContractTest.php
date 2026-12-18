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
		$styles = $this->asset( 'ran-booster/25-admin-primitives.css' );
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
