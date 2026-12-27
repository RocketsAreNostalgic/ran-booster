<?php
/**
 * Unit tests for Switch-to-branch field validation, ARIA wiring, and autofocus behavior.
 *
 * @package RAN\Booster\Tests
 */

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;

final class SwitchToBranchValidationTest extends TestCase {

	private const INVALID_BRANCH_MESSAGE = 'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.';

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
		ReleaseManagementControls::configure_branch_lister(
			static fn (): bool => true,
			static fn (): array => array(
				'success' => true,
				'status'  => 200,
				'data'    => array( 'branches' => array( 'main' ) ),
			)
		);
		[, $controls, $package] = $this->fixture();

		$xpath = $this->xpath( $this->render_release_section( $controls, $package ) );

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
		foreach ( array(
			'lookup status' => '//p[@data-ran-booster-return-lookup-status]',
			'picker status' => '//div[@data-ran-booster-branch-picker-status]',
		) as $label => $query ) {
			$host = $this->first_element( $xpath, $query );
			self::assertTrue( $host->hasAttribute( 'hidden' ), $label );
			self::assertFalse( $host->hasAttribute( 'role' ), $label );
			self::assertFalse( $host->hasAttribute( 'aria-live' ), $label );
		}
	}

	/**
	 * @return iterable<string, array{string, ?string, ?string, ?string, string, ?string}>
	 */
	public static function field_error_cases(): iterable {
		yield 'invalid branch syntax on lookup' => array(
			'bad..branch',
			'lookup',
			null,
			null,
			self::INVALID_BRANCH_MESSAGE,
			null,
		);
		yield 'missing branch on lookup' => array(
			'missing-branch',
			'lookup',
			'provider_reference_unavailable',
			null,
			'Branch not found in the repository. Check the branch name and try again.',
			'name="target_branch" value="missing-branch"',
		);
		yield 'package type mismatch on choose preflight' => array(
			'theme-branch',
			null,
			null,
			'package_type_mismatch',
			'The selected branch holds a theme, not a plugin. Check the branch and subdirectory. No files were changed.',
			null,
		);
		yield 'package type mismatch on direct lookup' => array(
			'theme-branch',
			'lookup',
			'package_type_mismatch',
			null,
			'The selected branch holds a theme, not a plugin. Check the branch and subdirectory. No files were changed.',
			null,
		);
	}

	#[DataProvider( 'field_error_cases' )]
	public function test_no_js_field_caused_lookup_and_preflight_errors_render_validity_indicator_above_hint_with_aria_and_autofocus(
		string $target_branch,
		?string $branch_action,
		?string $lookup_error_code,
		?string $preview_error_code,
		string $expected_message,
		?string $expected_preserved_markup
	): void {
		[$tracking, $controls, $package] = $this->fixture();
		if ( null !== $lookup_error_code ) {
			$tracking->return_lookup_result = array(
				'successful' => false,
				'code'       => $lookup_error_code,
			);
		}
		if ( null !== $preview_error_code ) {
			$tracking->return_preview_result = array(
				'successful' => false,
				'code'       => $preview_error_code,
			);
		}

		$redirect_url = $this->post_return_to_branch( $controls, $tracking, $target_branch, $branch_action );
		self::assertStringNotContainsString( '#ran-booster-advanced-source-settings', $redirect_url );

		$html = $this->render_from_redirect( $controls, $package, $redirect_url );
		$this->assert_target_branch_field_error( $html, $expected_message );
		if ( null !== $expected_preserved_markup ) {
			self::assertStringContainsString( $expected_preserved_markup, $html );
		}
	}

	public function test_htmx_fragment_render_omits_autofocus_while_full_page_render_keeps_it(): void {
		[$tracking, $controls, $package] = $this->fixture();
		$invalid_url                     = $this->post_return_to_branch( $controls, $tracking, 'bad..branch' );

		// Full-page render includes autofocus.
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$this->assert_target_branch_field_error(
			$this->render_from_redirect( $controls, $package, $invalid_url ),
			self::INVALID_BRANCH_MESSAGE,
			true
		);

		// HTMX fragment render keeps ValidityIndicator and ARIA wiring but omits autofocus.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			$htmx_html = $this->render_from_redirect( $controls, $package, $invalid_url );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}
		$this->assert_target_branch_field_error( $htmx_html, self::INVALID_BRANCH_MESSAGE, false );
	}

	public function test_no_js_non_field_panel_notice_and_informational_lookup_status_keep_target_branch_valid(): void {
		[$tracking, $controls, $package] = $this->fixture();
		$tracking->return_lookup_result  = array(
			'successful' => false,
			'code'       => 'provider_failed',
		);

		$failed_url = $this->post_return_to_branch( $controls, $tracking, 'develop' );
		self::assertStringEndsWith( '#ran-booster-advanced-source-settings', $failed_url );
		$failed_html = $this->render_from_redirect( $controls, $package, $failed_url );
		$xpath       = $this->xpath( $failed_html );

		$input = $this->first_element( $xpath, '//input[@id="ran-booster-return-target-branch"]' );
		self::assertFalse( $input->hasAttribute( 'aria-invalid' ) );
		self::assertFalse( $input->hasAttribute( 'autofocus' ) );
		self::assertSame( 'ran-booster-release-return-branch-hint', $input->getAttribute( 'aria-describedby' ) );
		self::assertTrue( $this->first_element( $xpath, '//p[@id="ran-booster-return-target-branch-error"]' )->hasAttribute( 'hidden' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@data-ran-booster-return-step="choose"]//div[@data-ran-booster-release-notices]//div[contains(@class,"notice-error")])' )
		);
		self::assertStringContainsString( 'The Git provider could not supply the branch archive. Try again.', $failed_html );

		// Successful lookup keeps informational status below hint and ValidityIndicator hidden.
		$tracking->return_lookup_result = null;
		$ok_url                         = $this->post_return_to_branch( $controls, $tracking, 'develop' );
		self::assertStringEndsWith( '#ran-booster-advanced-source-settings', $ok_url );
		$ok_xpath = $this->xpath( $this->render_from_redirect( $controls, $package, $ok_url ) );

		self::assertFalse( $this->first_element( $ok_xpath, '//input[@id="ran-booster-return-target-branch"]' )->hasAttribute( 'aria-invalid' ) );
		self::assertTrue( $this->first_element( $ok_xpath, '//p[@id="ran-booster-return-target-branch-error"]' )->hasAttribute( 'hidden' ) );
		$status = $this->first_element( $ok_xpath, '//p[@data-ran-booster-return-lookup-status]' );
		self::assertFalse( $status->hasAttribute( 'hidden' ) );
		self::assertStringContainsString( 'is-ok', $status->getAttribute( 'class' ) );
		self::assertSame( 'Branch develop found @ abcdef1.', trim( (string) $ok_xpath->evaluate( 'string(//p[@data-ran-booster-return-lookup-status])' ) ) );
	}

	/** @return array{ReleaseTrackingFacadeDouble, ReleaseManagementControls, PackageProjection} */
	private function fixture(): array {
		$tracking = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset', 'plugin' ) );

		return array(
			$tracking,
			ReleaseManagementFixture::controls( $tracking ),
			new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' ),
		);
	}

	private function post_return_to_branch(
		ReleaseManagementControls $controls,
		ReleaseTrackingFacadeDouble $tracking,
		string $target_branch,
		?string $branch_action = 'lookup'
	): string {
		$post = array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'target_branch'            => $target_branch,
			'_wpnonce'                 => 'nonce-for-' . $tracking->nonce_action( 'return_to_branch', 'plugin', 'example/example.php', 3 ),
		);
		if ( null !== $branch_action ) {
			$post['return_branch_action'] = $branch_action;
		}

		return $controls->process_admin_post_request( 'return_to_branch', $post );
	}

	private function render_from_redirect( ReleaseManagementControls $controls, PackageProjection $package, string $url ): string {
		$_GET = $this->query_of( $url );
		try {
			return $this->render_release_section( $controls, $package );
		} finally {
			$_GET = array();
		}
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
