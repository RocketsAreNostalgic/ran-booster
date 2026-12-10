<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;

final class InvalidFieldBorderContractTest extends TestCase {

	public function test_invalid_field_error_border_css_covers_transporter_manual_setup_and_switch_to_branch(): void {
		$root        = dirname( __DIR__, 2 );
		$primitives  = $this->read_source( $root . '/assets/ran-booster/25-admin-primitives.css' );
		$portability = $this->read_source( $root . '/views/portability.php' );
		$manual      = $this->read_source( $root . '/views/provider/manual-setup.php' );
		$display     = $this->read_source( $root . '/RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php' );

		// Verify the views actually carry the scoped form/field classes targeted by the CSS contract.
		self::assertStringContainsString( 'ran-booster-portability__flow', $portability );
		self::assertStringContainsString( 'class="ran-booster-portability__export-form"', $portability );
		self::assertStringContainsString( 'class="ran-booster-portability__upload"', $portability );
		self::assertStringContainsString( 'class="ran-booster-portability__import-field"', $portability );
		self::assertStringContainsString( 'class="ran-booster-manual-setup__secret-form"', $manual );
		self::assertStringContainsString( 'class="ran-booster-release-return__branch-field"', $display );

		$required_containers = array(
			'.ran-booster-settings-field',
			'.ran-booster-release-return__branch-field',
			'.ran-booster-portability__flow .ran-booster-portability__export-form',
			'.ran-booster-portability__flow .ran-booster-portability__upload .ran-booster-portability__import-field',
			'.ran-booster-credential-modal__form',
			'.ran-booster-manual-setup__secret-form',
		);

		$rules = array(
			'rest'  => '/([^\{]+)\{\s*border-color:\s*var\(--wpds-color-stroke-interactive-error\);\s*\}/',
			'hover' => '/([^\{]+)\{\s*border-color:\s*var\(--wpds-color-stroke-interactive-error-active\);\s*\}/',
			'focus' => '/([^\{]+)\{\s*border-color:\s*var\(--wpds-color-stroke-interactive-error\);\s*box-shadow:\s*0 0 0 1px var\(--wpds-color-stroke-interactive-error\);\s*\}/',
		);

		foreach ( $rules as $state => $pattern ) {
			if ( 1 !== preg_match( $pattern, $primitives, $match ) ) {
				self::fail( 'Expected invalid-field error border rule for state: ' . $state );
			}
			$selector = (string) preg_replace( '/\s+/', ' ', trim( $match[1] ) );
			self::assertStringContainsString( ':is(input, select, textarea)[aria-invalid="true"]', $selector, $state );
			self::assertStringContainsString( ':is(.ran-booster-admin, .ran-booster-ui-dialog-portal)', $selector, $state );
			foreach ( $required_containers as $container ) {
				self::assertStringContainsString(
					$container,
					$selector,
					'Invalid-field ' . $state . ' border rule must include ' . $container
				);
			}
		}

		// Static ValidityIndicator spacing covers manual setup and Transporter import field as well.
		if ( 1 !== preg_match( '/([^\{]+)\{\s*margin-block:\s*var\(--wpds-dimension-gap-sm\) 0;\s*\}/', $primitives, $spacing_match ) ) {
			self::fail( 'Expected static ValidityIndicator spacing rule.' );
		}
		$spacing_selector = (string) preg_replace( '/\s+/', ' ', trim( $spacing_match[1] ) );
		self::assertStringContainsString( 'p.ran-wp-ui-validity-indicator', $spacing_selector );
		self::assertStringContainsString( '.ran-booster-manual-setup__secret-form', $spacing_selector );
		self::assertStringContainsString( '.ran-booster-portability__import-field', $spacing_selector );
	}

	private function read_source( string $path ): string {
		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
		self::assertIsString( $contents, 'Unable to read ' . $path );

		return $contents;
	}
}
