<?php
/**
 * Contract tests for admin package lists, installation forms, operations, source tabs, bulk controls, HTMX, and deployment activity.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

final class AdminAssetPackageAndActivityContractTest extends AdminAssetContractTestCase {

	public function test_package_list_filters_size_to_their_longest_option(): void {
		$packages = $this->asset( 'ran-booster/60-packages.css' );

		if ( 1 !== preg_match( '/\n\.ran-booster-admin \.ran-booster-package-list-filters select \{([^}]*)\}/', $packages, $filter_rule ) ) {
			self::fail( 'The package list filter select rule is missing.' );
		}
		self::assertStringContainsString( 'inline-size: auto;', $filter_rule[1] );
		self::assertStringNotContainsString( '130px', $filter_rule[1] );
	}

	public function test_activity_filters_share_one_row_with_a_truncating_subject_select(): void {
		$activity = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		$scope    = '.ran-booster-admin .ran-booster-activity .ran-booster-package-list-filters';

		if ( 1 !== preg_match( '/\n' . preg_quote( $scope, '/' ) . ' \{([^}]*)\}/', $activity, $row_rule ) ) {
			self::fail( 'The scoped Activity filter row rule is missing.' );
		}
		self::assertStringContainsString( 'flex-wrap: nowrap;', $row_rule[1] );
		self::assertStringContainsString( 'gap: var(--ran-booster-space-8);', $row_rule[1] );
		// Inside the collection toolbar the form must be allowed to shrink, or a long subject pushes the row past the frame.
		self::assertStringContainsString( 'flex: 1 1 auto;', $row_rule[1] );
		self::assertStringContainsString( 'min-inline-size: 0;', $row_rule[1] );
		self::assertStringContainsString( 'max-inline-size: 100%;', $row_rule[1] );

		$subject = '/\n\.ran-booster-admin\s+\.ran-booster-activity\s+\.ran-booster-package-list-filters\s+#ran-booster-activity-package \{([^}]*)\}/';
		if ( 1 !== preg_match( $subject, $activity, $subject_rule ) ) {
			self::fail( 'The Activity subject select rule is missing.' );
		}
		foreach ( array( 'flex: 1 1 0;', 'min-width: 0;', 'max-width: 100%;', 'overflow: hidden;', 'text-overflow: ellipsis;', 'white-space: nowrap;' ) as $declaration ) {
			self::assertStringContainsString( $declaration, $subject_rule[1] );
		}

		$narrow = '/@media screen and \(max-width: 782px\) \{\s*\.ran-booster-admin \.ran-booster-activity \.ran-booster-package-list-filters \{([^}]*)\}\s*\.ran-booster-admin\s+\.ran-booster-activity\s+\.ran-booster-package-list-filters\s+#ran-booster-activity-package \{([^}]*)\}/';
		if ( 1 !== preg_match( $narrow, $activity, $narrow_rules ) ) {
			self::fail( 'The 782px Activity filter wrap rule is missing.' );
		}
		self::assertStringContainsString( 'flex-wrap: wrap;', $narrow_rules[1] );
		self::assertStringContainsString( 'flex: 1 1 100%;', $narrow_rules[2] );
	}

	public function test_activity_header_keeps_the_shared_card_gap_above_the_collection_frame(): void {
		$activity = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );

		if ( 1 !== preg_match( '/\n\.ran-booster-admin \.ran-booster-activity__header \{([^}]*)\}/', $activity, $header_rule ) ) {
			self::fail( 'The Activity header rule is missing.' );
		}
		self::assertStringContainsString( 'margin-block-end: var(--ran-booster-card-gap);', $header_rule[1] );
		self::assertStringNotContainsString( 'px', $header_rule[1] );

		// The heading-to-description gap stays the shared heading gap.
		if ( 1 !== preg_match( '/\n\.ran-booster-admin \.ran-booster-activity__header p \{([^}]*)\}/', $activity, $paragraph_rule ) ) {
			self::fail( 'The Activity header description rule is missing.' );
		}
		self::assertStringContainsString( 'margin-block-start: var(--ran-booster-card-heading-gap);', $paragraph_rule[1] );
	}

	public function test_package_operation_updates_select_fits_the_container_on_a_phone(): void {
		$css = $this->asset( 'ran-booster/65-package-settings.css' );

		if ( 1 !== preg_match( '/\.ran-booster-deployment-policy-row > select \{([^}]*)\}/', $css, $rule ) ) {
			self::fail( 'The Updates select needs its own rule.' );
		}
		self::assertStringContainsString( 'inline-size: 100%;', $rule[1] );
		self::assertStringContainsString( 'min-inline-size: 0;', $rule[1] );
		self::assertStringContainsString( 'padding-inline-start: var(--ran-booster-space-8);', $rule[1] );
		self::assertStringContainsString( 'text-overflow: ellipsis;', $rule[1], 'Ellipsis is the last resort for labels no phone can fit.' );
		self::assertStringNotContainsString( 'overflow: hidden', $rule[1] );
		// The phone inset is the shared header token's one narrow value, not a rule of this Card.
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 480px\) \{\s*:root \{\s*--ran-booster-header-inset-inline: var\(--ran-booster-space-16\);/', $this->asset( 'ran-booster/00-foundations.css' ) );
		self::assertDoesNotMatchRegularExpression( '/package-operation-settings\s*:is\(\s*\.ran-booster-settings-section__header/', $css );
		// The option labels are product copy and are not shortened for the control.
		self::assertStringContainsString( "'Manual — update only when requested'", $this->view( 'packages/fields/deployment-policy.php' ) );
	}

	/**
	 * A page subtitle sits one Card gap above the first Card on every page, and
	 * a Card heading sits one heading gap above its first content (#746).
	 */
	public function test_installation_entries_are_single_cards_with_a_clear_section_gap(): void {
		$css = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		// The entries are the Cards: the nested inner panel frame and its divider rules are gone.
		self::assertStringNotContainsString( 'ran-booster-troubleshooting__installation-card', $css );
		self::assertStringNotContainsString( 'ran-booster-troubleshooting__card-heading', $css );
		// The static header mirrors the Disclosure frame, so an entry with nothing to expand is not a bare row.
		self::assertMatchesRegularExpression( '/__installation-entry--static\s+\.ran-booster-troubleshooting__entry-header \{[^}]*border: var\(--wpds-border-width-xs\) solid\s+var\(--wpds-color-stroke-surface-neutral\);[^}]*border-radius: var\(--wpds-border-radius-lg\);/', $css );
		// The badge never wraps and the open-state divider stays the shared Disclosure header rule.
		self::assertMatchesRegularExpression( '/__entry-meta\s*\) \{[^}]*flex: none;[^}]*white-space: nowrap;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-ui-disclosure\[data-open\]\s*> \.ran-booster-ui-disclosure__header,[^{]*> summary \{\s*box-shadow: 0 1px 0 var\(--ran-booster-divider\);/', $this->asset( 'ran-booster/25-admin-primitives.css' ) );
	}

	public function test_installation_headings_use_the_shared_divider(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$activity   = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		// The ruled heading reuses the Settings group divider colour, thickness and 8px gap.
		self::assertMatchesRegularExpression( '/\.ran-booster-section__title--ruled \{\s*display: flex;\s*align-items: center;\s*gap: var\(--ran-booster-space-8\);\s*\}/', $primitives );
		self::assertMatchesRegularExpression( '/\.ran-booster-section__title--ruled::after \{[^}]*flex: 1 1 auto;[^}]*border-block-start: 1px solid var\(--ran-booster-divider\);/', $primitives );
		// The static h3 or h4 title resets the WordPress heading margin and size.
		self::assertMatchesRegularExpression( '/:is\(h3, h4\)\.ran-booster-troubleshooting__entry-title \{[^}]*margin: 0;[^}]*font: inherit;/', $activity );
		// The spacing above and below the Providers heading is unchanged.
		self::assertStringContainsString( 'var(--ran-booster-card-gap) + var(--ran-booster-space-8)', $activity );
		self::assertStringContainsString( 'margin-block-start: var(--ran-booster-card-heading-gap);', $activity );
	}

	public function test_installation_header_padding_is_constant(): void {
		$activity = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );
		// The toggle row and the native summary keep 16px vertical padding closed and open, scoped to Installation sections.
		self::assertMatchesRegularExpression( '/\[data-ran-booster-ui-disclosure="installation-section"\],\s*\[data-ran-booster-ui-disclosure="settings-card"\]\s*\)\s*> \*\s*> \.ran-booster-ui-disclosure\s*> \.ran-booster-ui-disclosure__header\s*> \[role="button"\],[^{]*> summary \{\s*padding-block: 16px;\s*\}/', $activity );
		// The open header or summary carries the shared divider.
		self::assertMatchesRegularExpression( '/\.ran-booster-ui-disclosure\[data-open\]\s*> \.ran-booster-ui-disclosure__header,[^{]*> summary \{\s*box-shadow: 0 1px 0 var\(--ran-booster-divider\);/', $this->asset( 'ran-booster/25-admin-primitives.css' ) );
	}

	public function test_a_link_in_a_package_row_status_line_keeps_its_underline(): void {
		// WordPress core removes underlines from links in .widefat tables, which the package list is.
		self::assertMatchesRegularExpression( '/\n\.ran-booster-admin \.ran-booster-package-row__status-line a \{\s*text-decoration: underline;\s*\}/', $this->asset( 'ran-booster/60-packages.css' ) );
	}

	public function test_package_summary_contains_long_copy_and_truncates_only_the_repository_link(): void {
		$settings = $this->asset( 'ran-booster/65-package-settings.css' );

		self::assertStringContainsString( ".ran-booster-package-summary {\n\tposition: sticky;\n\tinset-block-start: var(--ran-booster-sticky-top);", $settings );
		self::assertStringContainsString( ".ran-booster-package-summary > div {\n\tmin-inline-size: 0;", $settings );
		self::assertStringContainsString( ".ran-booster-package-summary__meta {\n\tmargin:", $settings );
		self::assertStringContainsString( 'overflow-wrap: anywhere;', $settings );
		self::assertStringContainsString( '> .ran-booster-repository-link {', $settings );
		self::assertStringContainsString( 'text-overflow: ellipsis;', $settings );
		self::assertStringContainsString( 'white-space: nowrap;', $settings );
	}

	public function test_edit_source_tabs_reuse_the_repository_tab_strip_and_in_use_dot(): void {
		$settings = $this->asset( 'ran-booster/65-package-settings.css' );
		$provider = $this->asset( 'ran-booster/30-provider-cards.css' );
		$view     = $this->source( 'views/packages/source-choices.php' );
		$tabs     = $this->source( 'RAN/Admin/Component/SectionTabs.php' );

		// One definition of the strip classes and the dot, reused by Edit source tabs.
		self::assertStringContainsString( "'ran-booster-provider-task-tabs'", $tabs );
		self::assertStringContainsString( "'filter-links ran-section-navigation ran-section-navigation--thin'", $tabs );
		self::assertStringContainsString( 'ran-booster-provider-task-tab ran-section-navigation__link', $tabs );
		self::assertStringContainsString( 'SectionTabs::TAB_CLASS', $view );
		self::assertStringContainsString( 'SectionTabs::print_in_use_marker()', $view );
		self::assertStringNotContainsString( 'SectionTabs::TAB_CLASS', $this->source( 'RAN/Admin/Component/RepositoryDetailRenderer.php' ) );

		// The tab strip and dot are styled once, in the repository stylesheet; Edit adds only button resets.
		self::assertSame( 1, substr_count( $provider, '.ran-booster-provider-task-tab__source-indicator {' ) );
		self::assertSame( 1, substr_count( $provider, '.ran-booster-provider-task-tabs {' ) );
		self::assertStringNotContainsString( 'source-indicator', $settings );
		self::assertStringNotContainsString( 'nav-tab', $settings );
		self::assertStringNotContainsString( 'current-source', $settings );
		// Edit tabs use SectionTabs::print_in_use_marker(); StatusBadge appears only in the create-mode source cards branch.
		$content_pos = strpos( $view, 'ran-booster-source-choice__content' );
		self::assertIsInt( $content_pos );
		$edit_branch_pos = strpos( $view, '} else {', $content_pos );
		self::assertIsInt( $edit_branch_pos );
		self::assertStringNotContainsString( 'StatusBadge', substr( $view, $edit_branch_pos ) );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-source-choices--navigation {', $settings );
		self::assertStringContainsString( '.ran-booster-admin button.ran-booster-source-choice--navigation {', $settings );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-source-choice--navigation.is-disabled {', $settings );
		self::assertStringNotContainsString( 'var(--ran-booster-status-ok-background)', $settings );
	}

	public function test_package_operation_card_stacks_select_description_notice_guidance_then_actions(): void {
		$css  = $this->asset( 'ran-booster/65-package-settings.css' );
		$rule = static function ( string $css, string $selector ): string {
			if ( 1 !== preg_match( '/' . str_replace( ' ', '\s+', $selector ) . '\s*\{([^}]*)\}/', $css, $m ) ) {
				self::fail( 'Missing CSS rule ' . stripslashes( $selector ) );
			}
			return $m[1];
		};

		// The card body is the query container for the narrow wrap.
		self::assertStringContainsString( 'container-type: inline-size;', $rule( $css, '\.ran-booster-admin \.ran-booster-package-operation-settings \.ran-booster-settings-section__body' ) );

		// The Updates label shares the field label layout; its weight comes from the one shared label rule.
		if ( 1 !== preg_match( '/\.ran-booster-settings-field > label,\s*\.ran-booster-admin \.ran-booster-deployment-policy-group > label \{([^}]*)\}/', $css, $label ) ) {
			self::fail( 'The Updates label must share the field label rule.' );
		}
		self::assertStringNotContainsString( 'font-weight', $label[1] );

		// Group, notice, guidance and actions are 12px apart; the notice adds no margin of its own.
		$field = $rule( $css, '\.ran-booster-admin \.ran-booster-deployment-policy-field--operation' );
		self::assertStringContainsString( 'display: grid;', $field );
		self::assertStringContainsString( 'gap: var(--ran-booster-space-12);', $field );
		self::assertStringContainsString( 'margin: 0;', $rule( $css, '\.ran-booster-admin \.ran-booster-deployment-policy-field--operation > \.notice' ) );
		self::assertStringContainsString( 'margin: 0;', $rule( $css, '\.ran-booster-admin\n\t\.ran-booster-deployment-policy-field--operation\n\t> \.description' ) );

		// The description is tucked 4px under the select and spans the full group width.
		$description = $rule( $css, '\.ran-booster-admin \.ran-booster-deployment-policy-group > \.description' );
		self::assertStringContainsString( 'margin-block: var(--ran-booster-space-4) 0;', $description );
		self::assertStringContainsString( 'max-inline-size: none;', $description );

		// The select owns its row at 40px; the old select-plus-action row and Package operation actions are gone.
		self::assertStringContainsString( 'min-block-size: 40px;', $rule( $css, '\.ran-booster-admin \.ran-booster-deployment-policy-row > select' ) );
		self::assertStringNotContainsString( 'deployment-policy-row--with-action', $css );
		self::assertStringNotContainsString( 'package-operation-settings__body--split', $css );
		self::assertStringNotContainsString( 'package-operation-settings__actions', $css );

		// Update source card footer band uses the shared Card inset and right-aligns Open WordPress updates.
		$update_source_body = $rule( $css, '\.ran-booster-admin\n\t\.ran-booster-update-source-card\n\t\.ran-booster-settings-section__body' );
		self::assertStringContainsString( '--ran-booster-card-inset-inline: var(--ran-booster-header-inset-inline);', $update_source_body );
		$footer_end = $rule( $css, '\.ran-booster-admin\n\t\.ran-booster-card-footer\n\t> \.ran-booster-update-source__footer-end' );
		self::assertStringContainsString( 'margin-inline-start: auto;', $footer_end );

		// The Release track card no longer carries a footer wrapper for Update now.
		self::assertStringNotContainsString( 'managed-release-browser__footer', $this->asset( 'ran-booster-release-management.css' ) );
	}

	public function test_webhook_management_band_is_the_flush_footer_of_the_push_to_deploy_card(): void {
		$css = $this->asset( 'ran-booster-repository-webhook-management.css' );

		// The footed Card body supplies the inline inset the band bleeds through and drops its bottom padding so the band meets the border.
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-webhook-section\s+\.ran-booster-settings-section__body--footed \{\s*--ran-booster-card-inset-inline: var\(--ran-booster-header-inset-inline\);\s*padding-block-end: 0;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-card-footer\.ran-booster-repository-webhook-management__actions \{\s*justify-content: space-between;\s*align-items: center;\s*margin-block-start: var\(--ran-booster-space-20\);\s*\}/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-webhook-management__actions-end \{\s*margin-inline-start: auto;\s*\}/', $css );
		self::assertDoesNotMatchRegularExpression( '/__actions \{[^}]*radius/', $css );
		self::assertStringNotContainsString( ':has(', $css );
		self::assertMatchesRegularExpression( '/max-width: 782px\) \{\s*\.ran-booster-admin \.ran-booster-repository-webhook-management__actions,\s*\.ran-booster-admin\s*\.ran-booster-repository-webhook-management__actions-start \{\s*align-items: stretch;\s*flex-direction: column;/', $css );
	}

	public function test_install_package_operation_card_uses_the_footer_band_and_one_updates_field_rhythm(): void {
		$css = $this->asset( 'ran-booster/65-package-settings.css' );

		// The body takes the inset the band bleeds through and is footed only while the band is not hidden.
		self::assertMatchesRegularExpression( '/\.ran-booster-package-operation-settings\s*\.ran-booster-settings-section__body \{\s*--ran-booster-card-inset-inline: var\(--ran-booster-header-inset-inline\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-settings-section__body\.ran-booster-settings-section__body--footed:not\(\s*:has\(> \[data-ran-booster-branch-install-actions\]\[hidden\]\)\s*\) \{\s*padding-block-end: 0;/', $css );
		self::assertMatchesRegularExpression( '/\[data-ran-booster-branch-install-actions\]\s*\.ran-booster-card-footer\.ran-booster-package-install-actions \{\s*margin-block-start: var\(--ran-booster-card-gap\);/', $css );
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 480px\) \{\s*:root \{\s*--ran-booster-header-inset-inline: var\(--ran-booster-space-16\);/', $this->asset( 'ran-booster/00-foundations.css' ) );
		self::assertMatchesRegularExpression( '/max-width: 782px\) \{.*?\.ran-booster-card-footer\.ran-booster-package-install-actions,[^{]*\{\s*align-items: stretch;\s*flex-direction: column;/s', $css );
		// The old zeroed divider inside the wrapper is gone.
		self::assertDoesNotMatchRegularExpression( '/\[data-ran-booster-branch-install-actions\]\s*\.ran-booster-settings-actions/', $css );

		// One shared rhythm for the Updates field on Install and Edit: label, 4px hint, 12px notice; 16px to and from the divider.
		self::assertMatchesRegularExpression( '/\.ran-booster-deployment-policy-field--operation \{\s*display: grid;\s*gap: var\(--ran-booster-space-12\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-deployment-policy-group > \.description \{\s*margin-block: var\(--ran-booster-space-4\) 0;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-deployment-policy-field--operation > \.notice \{\s*margin: 0;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-settings-section\s*\.ran-booster-package-link-choice \{\s*margin-block-start: var\(--ran-booster-space-16\);\s*padding-block-start: var\(--ran-booster-space-16\);\s*border-block-start: 1px solid var\(--ran-booster-border\);/', $css );
	}

	public function test_source_tab_strip_keeps_the_same_gap_above_every_pane(): void {
		$css = $this->asset( 'ran-booster/65-package-settings.css' );
		// Hidden inactive panes sit between the strip and the visible pane, so the rule must use the general sibling combinator.
		self::assertStringNotContainsString( '--navigation\n\t+ .ran-booster-package-source-pane', $css );
		self::assertMatchesRegularExpression( '/--navigation\s*~ \.ran-booster-package-source-pane \{\s*margin-block-start: 0;/', $css );
		self::assertMatchesRegularExpression( '/--navigation\s*~ \.ran-booster-release-pane \{\s*padding-block-start: 0;/', $css );
		self::assertMatchesRegularExpression( '/--navigation\s*~ \.ran-booster-release-pane\s*> \.ran-booster-package-source-pane__description \{\s*margin-block-start: var\(--ran-booster-space-16\);/', $css );
		// The Branch description owns the standard gap above the fields; no Webhook setup disclosure margin remains.
		self::assertMatchesRegularExpression( '/\[data-ran-booster-source-pane="branch"\]\s*> \.ran-booster-package-source-pane__description \{\s*margin-block-end: var\(--ran-booster-space-16\);/', $css );
		self::assertStringNotContainsString( 'package-webhook-setup', $css );
	}

	public function test_package_source_repository_guidance_is_muted_waiting_copy(): void {
		$view     = $this->source( 'views/packages/source-choices.php' );
		$settings = $this->asset( 'ran-booster/65-package-settings.css' );

		self::assertStringContainsString( '<p class="ran-booster-package-source__guidance" data-ran-booster-source-repository-guidance', $view );
		self::assertStringContainsString( "esc_html_e( 'Choose a source once the repository is found.', 'ran-booster' )", $view );
		self::assertStringNotContainsString( 'ran-wp-ui-notice', $view );
		$hook_start = (int) strpos( $view, 'data-ran-booster-source-repository-guidance' );
		$guidance   = substr( $view, $hook_start, (int) strpos( $view, "\n", $hook_start ) - $hook_start );
		self::assertStringNotContainsString( 'role=', $guidance );
		self::assertStringNotContainsString( 'aria-live', $guidance );
		$rule_start = (int) strpos( $settings, '.ran-booster-admin .ran-booster-package-source__guidance {' );
		$rule       = substr( $settings, $rule_start, (int) strpos( $settings, '}', $rule_start ) - $rule_start );
		self::assertStringNotContainsString( 'border-inline-start', $rule );
		self::assertStringNotContainsString( 'background', $rule );
	}

	public function test_release_readiness_guidance_uses_the_shared_compact_rhythm(): void {
		$settings = $this->asset( 'ran-booster/65-package-settings.css' );

		if ( 1 !== preg_match( '/\.ran-booster-readiness-panel\s+\.ran-booster-release-remediation \{([^}]*)\}/', $settings, $guidance ) ) {
			self::fail( 'The Release readiness guidance block needs its own spacing rule.' );
		}
		self::assertStringContainsString( 'padding-block: var(--ran-booster-space-16);', $guidance[1] );
		self::assertStringContainsString( 'padding-inline: var(--ran-booster-space-18);', $guidance[1] );
		self::assertDoesNotMatchRegularExpression( '/\d+px/', $guidance[1] );

		if ( 1 !== preg_match( '/\.ran-booster-release-remediation\s+> p \{([^}]*)\}/', $settings, $paragraph ) ) {
			self::fail( 'The guidance paragraph needs its own margin rule.' );
		}
		self::assertStringContainsString( 'margin: 0;', $paragraph[1] );

		if ( 1 !== preg_match( '/\.ran-booster-release-remediation\s+> \.ran-booster-release-code \{([^}]*)\}/', $settings, $code ) ) {
			self::fail( 'The guidance code box needs its own margin rule.' );
		}
		self::assertStringContainsString( 'margin-block: var(--ran-booster-card-heading-gap) 0;', $code[1] );
		self::assertDoesNotMatchRegularExpression( '/\d+px/', $code[1] );

		if ( 1 !== preg_match( '/\.ran-booster-admin \.ran-booster-readiness-actions \{([^}]*)\}/', $settings, $actions ) ) {
			self::fail( 'The readiness actions row needs its own rule.' );
		}
		self::assertStringContainsString( 'border-block-start: 1px solid var(--ran-booster-border);', $actions[1] );
	}

	public function test_package_page_identity_uses_shared_roles_without_framing_installation_forms(): void {
		foreach ( array( 'packages/index.php', 'packages/create.php', 'packages/edit.php', 'packages/recovery.php' ) as $path ) {
			$view = $this->view( $path );
			self::assertStringContainsString( 'ran-booster-page-heading__title', $view, $path );
			self::assertStringNotContainsString( 'ran-booster-page-shell', $view, $path );
			if ( ! in_array( $path, array( 'packages/create.php', 'packages/edit.php' ), true ) ) {
				self::assertStringContainsString( 'ran-booster-page-heading__description', $view, $path );
			}
		}
	}

	public function test_package_heading_action_reuses_the_provider_heading_row(): void {
		$view = $this->view( 'packages/index.php' );
		$css  = $this->asset( 'ran-booster.css' );
		$pkg  = $this->asset( 'ran-booster/60-packages.css' );

		// Markup: one header row holding the h2 first and the action link second.
		self::assertSame( 1, preg_match( '/<header class="ran-booster-action-row ran-booster-provider-management__header ran-booster-package-heading-row">\s*<h2 class="wp-heading-inline ran-booster-package-heading[^"]*">.*?<\/h2>\s*<\?php if \( \$package_list_total > 0 \) \{ \?>\s*<a class="page-title-action" href="<\?php echo esc_url\( \$install_another_url \); \?>">.*?<\/a>\s*<\?php \} \?>\s*<\/header>/s', $view ) );

		// The shared provider row owns the end alignment and the narrow stacking.
		self::assertMatchesRegularExpression( '/\.ran-booster-provider-management__header \{[^}]*justify-content: space-between;/', $css );
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 782px\)[\s\S]+\.ran-booster-provider-management__header,[\s\S]+?flex-direction: column;/', $css );

		// The package heading stays at the row start with or without an action; core offsets are neutralised.
		self::assertMatchesRegularExpression( '/\.ran-booster-package-heading-row \{\s+align-items: flex-start;\s+margin-block-end: 0;\s+\}/', $pkg );
		self::assertMatchesRegularExpression( '/\.ran-booster-package-heading-row \.page-title-action \{\s+position: static;\s+margin: 0;\s+\}/', $pkg );

		// The old inline placement rules are gone.
		self::assertStringNotContainsString( '.ran-booster-package-heading + .page-title-action', $css );
		self::assertDoesNotMatchRegularExpression( '/h2\.ran-booster-package-heading \{/', $css );
	}

	public function test_managed_package_table_controls_desktop_widths_and_allows_package_identity_to_wrap(): void {
		$css         = $this->asset( 'ran-booster.css' );
		$package_css = $this->asset( 'ran-booster/60-packages.css' );
		$script      = $this->asset( 'ran-booster-packages.js' );
		$base        = $this->view( 'base.php' );
		$view        = $this->view( 'packages/index.php' );

		self::assertStringContainsString( "'extensions'      => ' ran-booster-admin--extensions ran-booster-admin--wide-collection'", $base );
		self::assertStringContainsString( "'packages/index'  => ' ran-booster-admin--packages ran-booster-admin--wide-collection'", $base );
		self::assertStringContainsString( "'packages/create',", $base );
		self::assertStringContainsString( "'packages/edit'   => ' ran-booster-admin--packages'", $base );
		self::assertStringNotContainsString( "! str_starts_with( \$view, 'packages/' )", $base );
		self::assertStringContainsString( "'current' => ! empty( \$admin_tab['active'] )", $base );
		self::assertStringContainsString( 'ran-booster-package-table', $view );
		self::assertStringContainsString( 'ran-booster-package-row__name', $view );
		self::assertStringContainsString( 'ran-booster-package-row__repo', $view );
		self::assertStringContainsString( 'ran-booster-package-row__management', $view );
		self::assertStringContainsString( 'ran-booster-package-row__status-line', $view );
		self::assertStringContainsString( '<dl class="ran-booster-repository-detail__facts">', $view );
		self::assertStringNotContainsString( 'ran-booster-package-row__details-grid', $view );
		self::assertStringNotContainsString( 'ran-booster-package-row__details-grid', $package_css );
		self::assertStringContainsString( 'wp-heading-inline ran-booster-package-heading', $view );
		self::assertStringContainsString( 'class="page-title-action"', $view );
		self::assertStringContainsString( 'class="ran-booster-package-list-filters"', $view );
		self::assertStringContainsString( 'class="ran-booster-package-list-search search-form"', $view );
		self::assertStringContainsString( 'class="tablenav top ran-booster-package-toolbar"', $view );
		self::assertStringContainsString( 'class="alignleft actions bulkactions ran-booster-bulk-actions hide-if-no-js"', $view );
		self::assertStringContainsString( '.no-js .ran-booster-admin .ran-booster-bulk-actions,', $package_css );
		self::assertMatchesRegularExpression( '/\.no-js\s+\.ran-booster-admin\s+\.ran-booster-package-toolbar\.tablenav\.top\s+\.actions \{\s+display: none;/', $package_css );
		self::assertStringContainsString( 'class="tablenav-pages one-page"', $view );
		self::assertStringContainsString( 'class="displaying-num"', $view );
		self::assertStringNotContainsString( 'ran-booster-package-row__facts', $view );
		self::assertStringNotContainsString( 'style="width: 100%;"', $view );
		self::assertStringContainsString( '--ran-booster-width-standard: 1050px;', $css );
		self::assertStringContainsString( '--ran-booster-width-wide: 1400px;', $css );
		self::assertStringContainsString( 'max-inline-size: var(--ran-booster-width-standard);', $css );
		self::assertStringContainsString( '.ran-booster-admin--wide-collection {', $css );
		self::assertStringContainsString( 'max-inline-size: var(--ran-booster-width-wide);', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-package-table {', $css );
		self::assertStringContainsString( 'table-layout: fixed;', $css );
		self::assertStringContainsString(
			'.ran-booster-package-row__summary,',
			$css
		);
		self::assertStringContainsString( 'overflow-wrap: anywhere;', $css );
		self::assertStringContainsString( "ran-booster-package-row__repo {\n\tdisplay: block;", $css );
		self::assertStringNotContainsString( 'ran-booster-package-row__details-grid--branch', $view );
		self::assertStringContainsString( '.ran-booster-repository-detail__facts', $this->asset( 'ran-booster/30-provider-cards.css' ) );
		self::assertStringContainsString( 'ran-booster-package-row__activity-summary', $view );
		self::assertStringContainsString( 'flex-wrap: nowrap;', $package_css );
		self::assertStringNotContainsString( 'Last successful revision', $view );
		self::assertStringContainsString( 'rowspan="2"', $view );
		self::assertStringContainsString(
			'class="ran-booster-package-row ran-booster-package-row--primary<?php echo $word_press_package_active ? \' ran-booster-package-row--wordpress-active\' : \'\'; ?>"',
			$view
		);
		self::assertStringContainsString(
			'class="ran-booster-package-row ran-booster-package-row--details<?php echo $word_press_package_active ? \' ran-booster-package-row--wordpress-active\' : \'\'; ?>"',
			$view
		);
		self::assertStringContainsString( '<td colspan="3" class="ran-booster-package-row__details">', $view );
		self::assertStringContainsString( 'class="manage-column column-primary ran-booster-package-table__package-header"', $view );
		self::assertStringContainsString( 'class="manage-column ran-booster-package-table__actions-header"', $view );
		self::assertStringContainsString( 'ran-booster-package-row__identity', $view );
		self::assertStringContainsString( 'class="ran-booster-package-row__summary"', $view );
		self::assertStringContainsString( 'class="ran-booster-package-row__actions"', $view );
		self::assertStringContainsString( 'class="ran-booster-package-row__action-group"', $view );
		self::assertStringContainsString( 'ButtonClasses::secondary( false, true ) ); ?>"><?php esc_html_e( \'Edit settings\'', $view );
		self::assertStringNotContainsString( "\$policy_disabled ? ' button-primary' : ''", $view );
		self::assertStringNotContainsString( 'class="ran-booster-meta__tiles"', $view );
		self::assertStringNotContainsString( 'class="ran-booster-meta__badges"', $view );
		self::assertMatchesRegularExpression(
			'/ButtonClasses::primary\(\) \. \' button-update-package\'[\s\S]+data-ran-booster-update-button/',
			$view
		);
		self::assertStringContainsString( 'Reinstall', $view );
		$projection = $this->source( 'RAN/Admin/PackageStatusProjection.php' );
		self::assertStringContainsString( 'Deployment activity', $projection );
		self::assertStringContainsString( '.ran-booster-package-table__actions-header', $css );
		self::assertStringContainsString( '@media screen and (max-width: 1100px)', $css );
		self::assertStringContainsString( '@media screen and (max-width: 782px)', $css );
		self::assertStringContainsString( '@media screen and (max-width: 480px)', $css );
		self::assertMatchesRegularExpression(
			'/\.ran-booster-package-list-search input\[type="search"\] \{[^}]*min-block-size: 40px;\s+\}/',
			$package_css
		);
		self::assertStringNotContainsString( 'line-height: 38px;', $package_css );
		self::assertMatchesRegularExpression(
			'/@media screen and \(max-width: 1100px\) \{\s+\.ran-booster-admin \.ran-booster-package-list-controls \{\s+align-items: stretch;\s+flex-direction: column;/',
			$package_css
		);
		self::assertMatchesRegularExpression(
			'/@media screen and \(min-width: 783px\) and \(max-width: 1200px\) \{[\s\S]+\.ran-booster-package-table__actions-header \{\s+inline-size: 180px;[\s\S]+\.ran-booster-package-row__action-group \{\s+align-items: stretch;\s+flex-direction: column;[\s\S]+\.ran-booster-package-row__action-group > \*,[\s\S]+inline-size: 100%;/',
			$package_css
		);
		self::assertStringNotContainsString( '@media screen and (max-width: 1250px)', $package_css );
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-package-toolbar\\.tablenav\\.top \\.actions \\{\\s+display: flex;/',
			$package_css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-package-toolbar\\.tablenav\\.top\\s+\\.displaying-num \\{\\s+display: inline-block;/',
			$package_css
		);
		self::assertStringContainsString( '.ran-booster-package-row__action-group {', $css );
		self::assertStringContainsString( 'ran-booster-package-row__state ran-booster-package-row__wordpress-state', $view );
		self::assertStringContainsString( 'ran-booster-package-row__state ran-booster-package-row__update-state', $view );
		self::assertStringContainsString( 'StatusBadge::print_intent( $automation_state_label, $automation_state_intent );', $view );
		self::assertStringNotContainsString( 'ran-booster-package-row__state-value', $view . $package_css );
		self::assertStringNotContainsString( 'rgba(var(--wp-admin-theme-color--rgb)', $package_css );
		self::assertStringContainsString( 'border-inline-start: 3px solid var(--wpds-color-stroke-interactive-brand);', $package_css );
		self::assertStringContainsString( 'justify-content: flex-end;', $css );
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-package-row__action-group \\{[\\s\\S]+?flex-wrap: nowrap;/',
			$package_css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-package-row__action-group\\s+\\.button-update-package \\{\\s+box-sizing: border-box;\\s+inline-size: 136px;/',
			$package_css
		);
		self::assertStringContainsString( 'box-sizing: border-box;', $css );
		self::assertStringContainsString(
			'gap: var(--ran-booster-space-8);',
			$css
		);
		self::assertStringContainsString( "'needs_attention' => 'error'", $projection );
		self::assertStringContainsString( "'running'         => 'pending'", $projection );
		self::assertStringContainsString( "'succeeded'       => 'ok'", $projection );
		self::assertStringContainsString( 'data-ran-booster-package-progress', $view );
		self::assertStringContainsString( 'data-package-source="<?php echo esc_attr( $package->get_source()->value ); ?>"', $view );
		self::assertStringContainsString(
			'[data-ran-booster-package-progress][data-package-source="branch"]',
			$script
		);
		self::assertStringContainsString( 'data-ran-booster-update-button', $view );
		self::assertStringContainsString( 'data-ran-booster-package-mutation', $view );
		self::assertStringContainsString( "'hx-target': '#wpbody-content'", $script );
		self::assertStringContainsString( "'hx-select': '#wpbody-content'", $script );
		self::assertStringContainsString( 'data-reinstall-confirm-title=', $view );
		self::assertStringContainsString( 'data-reinstall-confirm-context=', $view );
		self::assertStringContainsString( 'data-reinstall-confirm-action=', $view );
		self::assertStringContainsString( 'data-reinstall-confirm-message=', $view );
		self::assertStringContainsString( 'data-reinstall-confirm-singular=', $view );
		self::assertStringContainsString( 'data-reinstall-confirm-plural=', $view );
		self::assertStringContainsString( 'confirmPackageReinstall(button', $script );
		self::assertStringContainsString( 'handlePackageReinstallClick', $script );
		self::assertStringNotContainsString( "label.textContent = 'Working…';", $script );
		self::assertStringContainsString( 'ran-booster-update-is-active', $view );
		self::assertStringNotContainsString( 'data-ran-booster-update-icon', $view );
		self::assertStringNotContainsString( 'data-ran-booster-update-spinner', $view );
		self::assertStringContainsString( 'data-ran-booster-activity-badge', $view );
		self::assertStringContainsString( 'data-ran-booster-activity-state', $view );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-package-intro {', $css );
		self::assertStringContainsString( 'gap: var(--ran-booster-space-16);', $css );
		self::assertStringContainsString( 'margin-block-end: var(--ran-booster-space-18);', $css );
		self::assertStringContainsString( "esc_html_e( 'Reinstall selected branches', 'ran-booster' )", $view );
		self::assertStringContainsString( "esc_html_e( 'Set updates: Automatic', 'ran-booster' )", $view );
		self::assertStringNotContainsString( 'Set policy:', $view );
		self::assertStringNotContainsString( "\$policy_disabled ? 'inactive' : 'active'", $view );
	}

	public function test_managed_package_bulk_controls_use_an_external_form_and_accessible_selection_contract(): void {
		$css    = $this->asset( 'ran-booster.css' );
		$script = $this->asset( 'ran-booster-packages.js' );
		$view   = $this->view( 'packages/index.php' );

		self::assertStringContainsString( 'data-ran-booster-bulk-form', $view );
		self::assertStringContainsString( 'name="ran_booster[identifiers][]"', $view );
		self::assertStringContainsString( 'form="<?php echo esc_attr( $bulk_form_id ); ?>"', $view );
		self::assertStringContainsString( 'data-ran-booster-select-all', $view );
		self::assertStringContainsString( 'data-ran-booster-selection-status', $view );
		self::assertStringContainsString( 'aria-live="polite"', $view );
		self::assertStringContainsString( 'class="screen-reader-text"', $view );
		self::assertStringNotContainsString( 'disabled( ! $bulkEligible )', $view );
		self::assertStringNotContainsString( '$bulkEligible =', $view );
		self::assertStringContainsString( '> .check-column,', $css );
		self::assertStringContainsString( 'inline-size: 40px;', $css );
		self::assertStringNotContainsString( '$policy_disabled ? \'inactive\' : \'active\'', $view );
		self::assertStringNotContainsString( '.ran-booster-package-row:nth-child(odd)', $css );
		self::assertStringContainsString( 'initBulkPackageControls();', $script );
		self::assertStringContainsString( 'initPackageUpdateProgress();', $script );
		self::assertStringContainsString( 'data-ran-booster-update-summary', $script );
		self::assertStringContainsString( '@keyframes ran-booster-update-stripes', $css );
		self::assertStringNotContainsString( 'min-inline-size: 136px;', $css );
		self::assertStringContainsString( 'ran-booster-update-is-active::before', $css );
		self::assertStringContainsString( ':is(.ran-booster-admin, .ran-booster-ui-dialog-portal)', $css );
		self::assertStringContainsString(
			'var(--ran-booster-progress-stripe) 8px',
			$css
		);
		self::assertStringContainsString(
			'transparent 16px',
			$css
		);
		self::assertStringContainsString(
			'color-mix(',
			$css
		);
		self::assertStringContainsString(
			'.ran-wp-ui-button.ran-booster-update-is-active:is(',
			$css
		);
		self::assertStringContainsString( '.ran-booster-portability__progress-button.ran-booster-update-is-active::before', $css );
		self::assertStringContainsString( '[data-portability-preview-label]', $css );
		self::assertStringContainsString( '[data-portability-apply-label]', $css );
		self::assertStringContainsString( 'grid-template-areas: "label";', $css );
		self::assertStringContainsString( 'grid-area: label;', $css );
		self::assertStringContainsString( 'content: attr(data-busy-label);', $css );
		self::assertStringContainsString( 'visibility: hidden;', $css );
		self::assertStringContainsString( '.ran-booster-portability__progress-button.ran-booster-update-is-active::after', $css );
		self::assertStringContainsString( 'content: attr(data-idle-label);', $css );
		self::assertStringNotContainsString( ".ran-booster-portability__progress-button {\n\tmin-inline-size:", $css );
		self::assertStringNotContainsString( ".prop('disabled', true)", $script );
		self::assertStringContainsString( 'selectAll.indeterminate', $script );
		self::assertStringNotContainsString( "form.setAttribute('aria-busy', 'true');", $script );
	}

	public function test_package_mutations_share_the_core_htmx_feedback_contract(): void {
		$index       = $this->view( 'packages/index.php' );
		$reinstall   = $this->view( 'packages/reinstall.php' );
		$danger_zone = $this->view( 'packages/danger-zone.php' );
		$notices     = $this->view( 'notices.php' );
		$renderer    = $this->source( 'RAN/Admin/Component/AdminActionRenderer.php' );
		$feedback    = $this->asset( 'ran-booster-enhanced-mutations.js' );
		$packages    = $this->asset( 'ran-booster-packages.js' );

		foreach ( array( $index, $reinstall, $danger_zone, $renderer ) as $markup ) {
			self::assertStringContainsString( 'data-ran-booster-package-mutation', $markup );
		}
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $renderer );
		self::assertStringContainsString( 'hx-target="#wpbody-content"', $renderer );
		self::assertStringContainsString( 'hx-select="#wpbody-content"', $renderer );
		self::assertStringContainsString( 'hx-swap="outerHTML show:none"', $renderer );
		self::assertStringContainsString( 'hx-sync="this:drop"', $renderer );
		self::assertStringContainsString( 'action="<?php echo esc_url( $action[\'url\'] ); ?>"', $renderer );
		self::assertStringContainsString( 'hx-post="<?php echo esc_url( wp_make_link_relative( $action[\'url\'] ) ); ?>"', $renderer );
		self::assertStringContainsString( "'data-ran-booster-enhanced-mutation': ''", $packages );
		self::assertStringContainsString( "'hx-target': '#wpbody-content'", $packages );
		self::assertStringContainsString( "'hx-select': '#wpbody-content'", $packages );
		self::assertStringContainsString( "'hx-swap': 'outerHTML show:none'", $packages );
		self::assertStringContainsString( "'hx-sync': 'this:drop'", $packages );

		self::assertStringContainsString( 'data-ran-booster-package-success', $notices );
		self::assertStringContainsString( 'cleanPackageResultUrl()', $feedback );
		self::assertStringContainsString( 'cleanResultUrl()', $feedback );
		self::assertStringContainsString( 'history.replaceState', $this->asset( 'ran-booster-feedback.js' ) );
		self::assertStringNotContainsString( "header( 'HX-Replace-Url:", $this->source( 'RAN/Dashboard.php' ) );
		self::assertStringContainsString( 'captureInteractionState(form, event.detail.xhr)', $feedback );
		self::assertStringContainsString( 'restoreInteractionState()', $feedback );
		self::assertStringContainsString( 'window.scrollTo(0, state.scrollY)', $feedback );
		self::assertStringNotContainsString( 'packageSourceScrollY', $packages );
		self::assertStringContainsString( 'status === 400', $feedback );
		self::assertStringContainsString( "event.detail?.target?.id === 'wpbody-content'", $packages );
	}

	public function test_deployment_activity_uses_co_located_attempt_row_disclosures(): void {
		$css    = $this->asset( 'ran-booster.css' );
		$view   = $this->view( 'attempts/index.php' );
		$detail = $this->view( 'attempts/detail.php' );

		self::assertStringContainsString( 'ran-booster-attempt-table', $view );
		self::assertStringContainsString( 'ran-booster-attempt-list', $view );
		self::assertStringContainsString( 'ran-booster-attempt-row__details', $view );
		self::assertStringContainsString( 'ran-booster-data-table-wrap ran-booster-attempt-table', $view );
		self::assertStringContainsString( 'StatusBadge::for_intent(', $view );
		self::assertStringContainsString( "'class' => 'ran-booster-deployment-state ran-booster-deployment-state--'", $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Time\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Subject\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Source\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Activity\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Outcome\'', $view );
		self::assertStringContainsString( 'ran-booster-activity__details', $view );
		self::assertStringContainsString( 'DeploymentOutcomeMessage::for_code', $view );
		self::assertStringContainsString( 'DeploymentOutcomeMessage::for_code', $detail );
		self::assertStringContainsString( "<summary aria-label=\"<?php echo esc_attr( \$details_label ); ?>\"><?php esc_html_e( 'View details', 'ran-booster' ); ?></summary>", $view );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-attempt-row__details', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-attempt-list > tbody:nth-of-type(odd) > tr > *', $css );
		self::assertStringContainsString( '--ran-booster-table-cell-padding:', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-data-table-wrap', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__summary', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__identity', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__overview', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__actions', $css );
	}

	/**
	 * The managed package table keeps its native list-table structure and only
	 * gains the shared collection frame: one wrapper around the whole table,
	 * stripes per package rather than per row, and an accent bar instead of a
	 * full-row tint for packages that are active in WordPress.
	 */
	public function test_collection_frame_encloses_toolbar_table_and_footer_with_one_border(): void {
		$css = (string) preg_replace( '/\s+/', ' ', $this->asset( 'ran-booster/40-tables-and-pills.css' ) );

		self::assertMatchesRegularExpression( '/\.ran-booster-admin \.ran-booster-collection \{[^}]*border: 1px solid var\(--ran-booster-border\);[^}]*border-radius: var\(--ran-booster-radius-inset\);[^}]*overflow: clip;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-collection > \.ran-booster-collection__toolbar \{[^}]*padding: var\(--ran-booster-space-12\) var\(--ran-booster-space-16\);[^}]*border-block-end: 1px solid var\(--ran-booster-border\);[^}]*background: var\(--ran-booster-surface-subtle\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-admin\.ran-booster-admin \.ran-booster-collection > :is\(\.ran-booster-data-table-wrap, \.ran-booster-repository-list\) \{ border: 0; border-radius: 0; \}/', $css );
		self::assertStringNotContainsString( 'overflow: hidden', (string) preg_replace( '/.*\.ran-booster-collection \{([^}]*)\}.*/', '$1', $css ) );
		// The clipping frame keeps a focusable table region's ring inside its edge.
		self::assertMatchesRegularExpression( '/\.ran-booster-collection > \.ran-booster-data-table-wrap:focus \{ outline-offset: -2px; \}/', $css );
	}

	public function test_package_table_sits_in_the_shared_collection_frame_and_keeps_its_structure(): void {
		$view       = $this->view( 'packages/index.php' );
		$packages   = $this->asset( 'ran-booster/60-packages.css' );
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );

		if ( 1 !== preg_match( '#<div class="ran-booster-data-table-wrap ran-booster-package-table-wrap">\n(<table class="wp-list-table widefat plugins ran-booster-package-table"[\s\S]*?</table>)\n</div>\n<\?php \} \?>\n</div></div></div>#', $view, $m ) ) {
			self::fail( 'The package table must sit directly inside one shared data-table wrapper that closes with the table.' );
		}
		$table = $m[1];

		self::assertSame( 1, substr_count( $view, 'ran-booster-data-table-wrap' ) );
		self::assertStringContainsString( '<caption class="screen-reader-text">', $table );
		self::assertStringContainsString( '<tbody id="the-list">', $table );
		self::assertStringContainsString( '<th scope="col" class="manage-column column-cb check-column hide-if-no-js">', $table );
		self::assertStringContainsString( '<th scope="row" rowspan="2" class="check-column hide-if-no-js">', $table );
		self::assertStringContainsString( '<td colspan="3" class="ran-booster-package-row__details">', $table );
		self::assertStringContainsString( 'data-ran-booster-select-all', $table );
		self::assertStringContainsString( 'data-ran-booster-package-checkbox', $table );
		self::assertStringNotContainsString( 'ran-booster-data-table ', $table );
		self::assertStringNotContainsString( 'ran-booster-data-table--rows', $table );

		if ( 1 !== preg_match( '#/\* surface-radius:start \*/([\s\S]*?)/\* surface-radius:end \*/#', $primitives, $radius ) ) {
			self::fail( 'The shared surface-radius block is missing.' );
		}
		self::assertStringContainsString( '.ran-booster-data-table-wrap,', $radius[1] );

		self::assertStringContainsString( '.ran-booster-admin .ran-booster-package-table > thead > tr > th {', $packages );
		self::assertMatchesRegularExpression( '/\.ran-booster-package-row--primary:nth-child\(\s+odd of \.ran-booster-package-row--primary\s+\)\s+\+ \.ran-booster-package-row--details\s+> \* \{\s+background: var\(--ran-booster-surface-subtle\);/', $packages );
		self::assertStringNotContainsString( '.ran-booster-package-row--primary:hover', $packages );

		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/ran-booster/*.css' );
		if ( false === $stylesheets ) {
			self::fail( 'The Booster stylesheets could not be listed.' );
		}
		$tinted = array();
		foreach ( $stylesheets as $file ) {
			$css = $this->read_path( $file );
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				if ( str_contains( $rule[1], 'ran-booster-package-row--wordpress-active' ) && 1 === preg_match( '/(?:^|[;\s])background(?:-color)?\s*:/', $rule[2] ) ) {
					$tinted[] = basename( $file ) . ': ' . trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
				}
			}
		}
		self::assertSame( array(), $tinted, 'Active packages keep the package stripe; mark them with the accent bar, not a row tint.' );
	}

	public function test_package_table_has_a_caption_and_page_size_selects_submit_without_inline_handlers(): void {
		$view   = $this->view( 'packages/index.php' );
		$script = $this->asset( 'ran-booster.js' );

		self::assertMatchesRegularExpression( '/<table class="wp-list-table.*\n\s*<caption class="screen-reader-text">/', $view );
		self::assertStringContainsString( 'select[data-ran-booster-auto-submit]', $script );
		self::assertStringContainsString( 'select.form.requestSubmit()', $script );
	}

	/**
	 * Package identity must stay the scan anchor of its row (#759): the details
	 * disclosure header may never be larger than the package name, and must be
	 * lighter. This reads the relationship through the foundation tokens, so a
	 * token change cannot silently invert the hierarchy.
	 */
	public function test_package_row_disclosure_header_never_outranks_the_package_name(): void {
		$foundations = $this->asset( 'ran-booster/00-foundations.css' );
		$packages    = $this->asset( 'ran-booster/60-packages.css' );
		$primitives  = $this->asset( 'ran-booster/25-admin-primitives.css' );

		$scale = array(
			'xl' => 20,
			'lg' => 15,
			'md' => 13,
			'sm' => 12,
		);

		$size = static function ( string $token ) use ( $foundations, $scale ): int {
			if ( 1 !== preg_match( '/' . preg_quote( $token, '/' ) . ':\s*var\(\s*--wpds-typography-font-size-(xl|lg|md|sm)\s*\)/', $foundations, $m ) ) {
				self::fail( $token );
			}

			return $scale[ $m[1] ];
		};

		$weight = static function ( string $token ) use ( $foundations ): int {
			if ( 1 !== preg_match( '/' . preg_quote( $token, '/' ) . ':\s*(?:(\d+)|var\(\s*--wpds-typography-font-weight-emphasis\s*\))/', $foundations, $m ) ) {
				self::fail( $token );
			}

			return isset( $m[1] ) ? (int) $m[1] : 600;
		};

		$declared = static function ( string $css, string $selector_fragment, string $property, string $value_pattern ): string {
			$pattern = '/' . $selector_fragment . '[^{]*\{[^}]*' . $property . ':\s*(' . $value_pattern . ')/s';
			if ( 1 !== preg_match( $pattern, $css, $m ) ) {
				self::fail( $selector_fragment . ' ' . $property );
			}

			return $m[1];
		};

		$name_size_token = $declared( $packages, '\.ran-booster-package-row__title\s', 'font-size', 'var\(--ran-booster-font-size-[a-z]+\)' );
		$name_weight     = $declared( $packages, '\.ran-booster-package-row__name', 'font-weight', 'var\(--ran-booster-font-weight-[a-z]+\)' );
		$head_size_token = $declared( $primitives, '\.ran-booster-admin \.ran-booster-ui-disclosure__header > \[role="button"\]', 'font-size', 'var\(--ran-booster-font-size-[a-z]+\)' );
		$head_weight     = $declared( $primitives, '\.ran-booster-admin \.ran-booster-ui-disclosure__header > \[role="button"\]', 'font-weight', 'var\(--ran-booster-font-weight-[a-z]+\)' );

		$extract = static fn ( string $value ): string => (string) preg_replace( '/^var\((--[a-z-]+)\)$/', '$1', $value );

		self::assertGreaterThanOrEqual( $size( $extract( $head_size_token ) ), $size( $extract( $name_size_token ) ) );
		self::assertGreaterThan( $weight( $extract( $head_weight ) ), $weight( $extract( $name_weight ) ) );

		// Package-row disclosures use the generic compact header unchanged: no per-page size, weight or padding override.
		self::assertStringNotContainsString( 'package-details"]', $packages );
	}
}
