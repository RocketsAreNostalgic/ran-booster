<?php
/**
 * Rendered DOM contract ensuring Transporter, manual setup, and switch-to-branch
 * expose the scoped container classes targeted by the invalid-field border CSS rules.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Verifies rendered views expose the container hierarchy matched by 25-admin-primitives.css. */
final class InvalidFieldBorderContractTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_rendered_views_expose_invalid_field_border_containers_for_transporter_manual_setup_and_switch_to_branch(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$portability = $this->xpath( $this->render_portability() );
		$flow        = '//*[' . self::has_class( 'ran-booster-portability__flow' ) . ']';
		$export_form = $flow . '//form[' . self::has_class( 'ran-booster-portability__export-form' ) . ']';
		$upload_form = $flow . '//form[' . self::has_class( 'ran-booster-portability__upload' ) . ']';
		$import      = $upload_form . '//*[' . self::has_class( 'ran-booster-portability__import-field' ) . ']';

		self::assertGreaterThanOrEqual( 1.0, $portability->evaluate( 'count(' . $flow . ')' ) );
		self::assertSame( 1.0, $portability->evaluate( 'count(' . $export_form . ')' ) );
		self::assertSame( 1.0, $portability->evaluate( 'count(' . $upload_form . ')' ) );
		self::assertGreaterThanOrEqual( 1.0, $portability->evaluate( 'count(' . $import . ')' ) );
		self::assertGreaterThanOrEqual(
			1.0,
			$portability->evaluate( 'count(' . $import . '//p[' . self::has_class( 'ran-wp-ui-validity-indicator' ) . '])' )
		);

		$manual      = $this->xpath( $this->render_manual_setup() );
		$secret_form = '//form[' . self::has_class( 'ran-booster-manual-setup__secret-form' ) . ']';
		self::assertSame( 1.0, $manual->evaluate( 'count(' . $secret_form . ')' ) );
		self::assertGreaterThanOrEqual(
			1.0,
			$manual->evaluate( 'count(' . $secret_form . '//p[' . self::has_class( 'ran-wp-ui-validity-indicator' ) . '])' )
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads fenced ReleaseManagement display source in a contract test.
		$display = file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php' );
		self::assertIsString( $display );
		self::assertStringContainsString( 'class="ran-booster-release-return__branch-field"', $display );
	}

	private function render_portability(): string {
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability.php';

		return (string) ob_get_clean();
	}

	private function render_manual_setup(): string {
		$manual_setup = array(
			'provider_code'         => 'gh',
			'provider_label'        => 'GitHub',
			'repository'            => 'owner/repo',
			'webhooks_url'          => null,
			'payload_url'           => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			'event'                 => 'Push events',
			'profiles'              => array(),
			'selected_profile_id'   => '',
			'repository_profile'    => null,
			'can_save_secret'       => true,
			'save_disabled_reason'  => '',
			'storage_setup_on_save' => false,
			'interaction_values'    => '{}',
			'field_prefix'          => 'ran-booster-manual-webhook',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';

		return (string) ob_get_clean();
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new DOMXPath( $document );
	}

	private static function has_class( string $class_name ): string {
		return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class_name . ' ")';
	}
}
