<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/../../Activity/ActivityConnection.php';
require_once __DIR__ . '/../../Activity/ActivityWordPressFunctions.php';

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;

final class SwitchToBranchValidationTest extends TestCase {

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
		ReleaseManagementControls::configure_branch_lister( null, null );
	}

	#[After]
	public function clean_word_press(): void {
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		ReleaseManagementControls::configure_branch_lister( null, null );
		ReleaseManagementFixture::reset_word_press();
	}

	public function test_switch_to_branch_renders_hidden_validity_indicator_directly_above_hint_and_status_below(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		ReleaseManagementControls::configure_branch_lister(
			static fn (): bool => true,
			static fn (): array => array(
				'success' => true,
				'status'  => 200,
				'data'    => array( 'branches' => array( 'main' ) ),
			)
		);
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' );

		$html  = $this->render_release_section( $controls, $package );
		$xpath = $this->xpath( $html );

		$input = $this->first_element( $xpath, '//input[@id="ran-booster-return-target-branch"]' );
		self::assertSame( 'ran-booster-release-return-branch-hint', $input->getAttribute( 'aria-describedby' ) );
		self::assertSame( 'ran-booster-return-target-branch-error', $input->getAttribute( 'data-error-target' ) );
		self::assertFalse( $input->hasAttribute( 'aria-invalid' ) );
		self::assertFalse( $input->hasAttribute( 'autofocus' ) );

		$indicator = $this->first_element( $xpath, '//p[@id="ran-booster-return-target-branch-error"]' );
		self::assertTrue( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame( 'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid', $indicator->getAttribute( 'class' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="ran-booster-return-target-branch-error"]/svg[contains(@class,"ran-wp-ui-validity-indicator__icon")])' ) );

		// ValidityIndicator sits directly after the input row and directly above the hint, with lookup status below the hint.
		self::assertSame(
			1.0,
			$xpath->evaluate(
				'count(//div[contains(@class,"ran-booster-release-return__branch-row")]/following-sibling::*[1][self::p and @id="ran-booster-return-target-branch-error"]/following-sibling::*[1][self::span and @id="ran-booster-release-return-branch-hint"]/following-sibling::*[1][self::p and @data-ran-booster-return-lookup-status])'
			)
		);

		// Dynamic Return-to-Branch lookup and picker status hosts must not hardcode role="status"/aria-live so ranBoosterAnnounce() owns assertive errors.
		$lookup_status = $this->first_element( $xpath, '//p[@data-ran-booster-return-lookup-status]' );
		self::assertTrue( $lookup_status->hasAttribute( 'hidden' ) );
		self::assertFalse( $lookup_status->hasAttribute( 'role' ) );
		self::assertFalse( $lookup_status->hasAttribute( 'aria-live' ) );

		$picker_status = $this->first_element( $xpath, '//div[@data-ran-booster-branch-picker-status]' );
		self::assertTrue( $picker_status->hasAttribute( 'hidden' ) );
		self::assertFalse( $picker_status->hasAttribute( 'role' ) );
		self::assertFalse( $picker_status->hasAttribute( 'aria-live' ) );
	}

	public function test_no_js_field_caused_lookup_and_preflight_errors_render_validity_indicator_above_hint_with_aria_and_autofocus(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' );
		$nonce    = 'nonce-for-' . $tracking->nonce_action( 'return_to_branch', 'plugin', 'example/example.php', 3 );

		// 1. Invalid branch syntax on no-JS Look up POST.
		$invalid_url = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'bad..branch',
				'return_branch_action'     => 'lookup',
				'_wpnonce'                 => $nonce,
			)
		);
		$_GET        = $this->query_of( $invalid_url );
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $invalid_url );
		$invalid_html = $this->render_release_section( $controls, $package );
		$_GET         = array();

		$this->assert_target_branch_field_error(
			$invalid_html,
			'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.'
		);

		// 2. Missing branch on no-JS Look up POST (provider_reference_unavailable).
		$tracking->return_lookup_result = array(
			'successful' => false,
			'code'       => 'provider_reference_unavailable',
		);
		$missing_url                    = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'missing-branch',
				'return_branch_action'     => 'lookup',
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $missing_url );
		$_GET         = $this->query_of( $missing_url );
		$missing_html = $this->render_release_section( $controls, $package );
		$_GET         = array();

		$this->assert_target_branch_field_error(
			$missing_html,
			'Branch not found in the repository. Check the branch name and try again.'
		);
		self::assertStringContainsString( 'name="target_branch" value="missing-branch"', $missing_html );

		// 3. Wrong package type on no-JS Use branch preflight (return_choose -> package_type_mismatch).
		$tracking->return_lookup_result  = null;
		$tracking->return_preview_result = array(
			'successful' => false,
			'code'       => 'package_type_mismatch',
		);
		$choose_url                      = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'theme-branch',
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $choose_url );
		$_GET       = $this->query_of( $choose_url );
		$build_html = $this->render_release_section( $controls, $package );
		$_GET       = array();

		$this->assert_target_branch_field_error(
			$build_html,
			'The selected branch holds a theme, not a plugin. Check the branch and subdirectory. No files were changed.'
		);

		// 4. Direct package_type_mismatch lookup failure also omits the fragment so autofocus works.
		$tracking->return_lookup_result = array(
			'successful' => false,
			'code'       => 'package_type_mismatch',
		);
		$mismatch_url                   = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'theme-branch',
				'return_branch_action'     => 'lookup',
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $mismatch_url );
	}

	public function test_htmx_fragment_render_omits_autofocus_while_full_page_render_keeps_it(): void {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$controls = ReleaseManagementFixture::controls( $tracking );
		$package  = new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' );
		$nonce    = 'nonce-for-' . $tracking->nonce_action( 'return_to_branch', 'plugin', 'example/example.php', 3 );

		$invalid_url = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'bad..branch',
				'return_branch_action'     => 'lookup',
				'_wpnonce'                 => $nonce,
			)
		);
		$query       = $this->query_of( $invalid_url );

		// Full-page render includes autofocus.
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$_GET           = $query;
		$full_page_html = $this->render_release_section( $controls, $package );
		$_GET           = array();
		$this->assert_target_branch_field_error(
			$full_page_html,
			'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.',
			true
		);

		// HTMX fragment render keeps ValidityIndicator and ARIA wiring but omits autofocus.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			$_GET      = $query;
			$htmx_html = $this->render_release_section( $controls, $package );
			$_GET      = array();
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}
		$this->assert_target_branch_field_error(
			$htmx_html,
			'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.',
			false
		);
	}

	public function test_no_js_non_field_panel_notice_and_informational_lookup_status_keep_target_branch_valid(): void {
		$tracking                       = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );
		$controls                       = ReleaseManagementFixture::controls( $tracking );
		$package                        = new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' );
		$nonce                          = 'nonce-for-' . $tracking->nonce_action( 'return_to_branch', 'plugin', 'example/example.php', 3 );
		$tracking->return_lookup_result = array(
			'successful' => false,
			'code'       => 'provider_failed',
		);

		$failed_url = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'develop',
				'return_branch_action'     => 'lookup',
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertStringEndsWith( '#ran-booster-advanced-source-settings', $failed_url );
		$_GET        = $this->query_of( $failed_url );
		$failed_html = $this->render_release_section( $controls, $package );
		$_GET        = array();
		$xpath       = $this->xpath( $failed_html );

		$input = $this->first_element( $xpath, '//input[@id="ran-booster-return-target-branch"]' );
		self::assertFalse( $input->hasAttribute( 'aria-invalid' ) );
		self::assertFalse( $input->hasAttribute( 'autofocus' ) );
		self::assertSame( 'ran-booster-release-return-branch-hint', $input->getAttribute( 'aria-describedby' ) );

		$indicator = $this->first_element( $xpath, '//p[@id="ran-booster-return-target-branch-error"]' );
		self::assertTrue( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-return-step="choose"]//div[@data-ran-booster-release-notices]//div[contains(@class,"notice-error")])' )
		);
		self::assertStringContainsString( 'The Git provider could not supply the branch archive. Try again.', $failed_html );

		// Successful lookup keeps informational status below hint and ValidityIndicator hidden.
		$tracking->return_lookup_result = null;
		$ok_url                         = $controls->process_admin_post_request(
			'return_to_branch',
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'target_branch'            => 'develop',
				'return_branch_action'     => 'lookup',
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertStringEndsWith( '#ran-booster-advanced-source-settings', $ok_url );
		$_GET     = $this->query_of( $ok_url );
		$ok_html  = $this->render_release_section( $controls, $package );
		$_GET     = array();
		$ok_xpath = $this->xpath( $ok_html );

		self::assertFalse( $this->first_element( $ok_xpath, '//input[@id="ran-booster-return-target-branch"]' )->hasAttribute( 'aria-invalid' ) );
		self::assertTrue( $this->first_element( $ok_xpath, '//p[@id="ran-booster-return-target-branch-error"]' )->hasAttribute( 'hidden' ) );
		$status = $this->first_element( $ok_xpath, '//p[@data-ran-booster-return-lookup-status]' );
		self::assertFalse( $status->hasAttribute( 'hidden' ) );
		self::assertStringContainsString( 'is-ok', $status->getAttribute( 'class' ) );
		self::assertSame( 'Branch develop found @ abcdef1.', trim( (string) $ok_xpath->evaluate( 'string(//p[@data-ran-booster-return-lookup-status])' ) ) );
	}

	private function assert_target_branch_field_error( string $html, string $expected_message, bool $expect_autofocus = true ): void {
		$xpath = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//details[@id="ran-booster-switch-to-branch" and @open])' ) );

		$input = $this->first_element( $xpath, '//input[@id="ran-booster-return-target-branch"]' );
		self::assertSame( 'true', $input->getAttribute( 'aria-invalid' ) );
		self::assertSame( $expect_autofocus, $input->hasAttribute( 'autofocus' ) );
		self::assertSame(
			'ran-booster-return-target-branch-error ran-booster-release-return-branch-hint',
			$input->getAttribute( 'aria-describedby' )
		);

		$indicator = $this->first_element( $xpath, '//p[@id="ran-booster-return-target-branch-error"]' );
		self::assertFalse( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame( 'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid', $indicator->getAttribute( 'class' ) );
		self::assertSame( $expected_message, trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-return-target-branch-error"])' ) ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="ran-booster-return-target-branch-error"]/svg[contains(@class,"ran-wp-ui-validity-indicator__icon")])' ) );

		// No duplicate banner notice inside the Switch to branch panel.
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-return-step="choose"]//div[@data-ran-booster-release-notices])' )
		);
	}

	private function render_release_section( ReleaseManagementControls $controls, PackageProjection $package ): string {
		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() );
		return (string) ob_get_clean();
	}

	/** @return array<string, string> */
	private function query_of( string $url ): array {
		$query = parse_url( $url, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused unit test parses redirect URL without loading WordPress core.
		if ( ! is_string( $query ) ) {
			return array();
		}
		parse_str( $query, $params );
		$out = array();
		foreach ( $params as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	private function xpath( string $html ): DOMXPath {
		$doc      = new DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8" ?><html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new DOMXPath( $doc );
	}

	private function first_element( DOMXPath $xpath, string $query ): DOMElement {
		$nodes = $xpath->query( $query );
		self::assertInstanceOf( DOMNodeList::class, $nodes );
		$node = $nodes->item( 0 );
		self::assertInstanceOf( DOMElement::class, $node, 'Expected element for XPath: ' . $query );

		return $node;
	}
}
