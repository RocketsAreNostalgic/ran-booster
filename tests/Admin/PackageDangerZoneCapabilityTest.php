<?php
/**
 * Capability, file-modification, and working-copy gating tests for views/packages/danger-zone.php.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\Tests\Support\DomXPathTrait;
use RAN\Theme;

/** Verifies Danger Zone unlink remains available while delete form gating matches PackageAdminController. */
final class PackageDangerZoneCapabilityTest extends TestCase {
	use DomXPathTrait;

	/**
	 * @return iterable<string, array{'plugin'|'theme', array<string, bool>, bool, bool, 'form'|'capability'|'file_mods'|'working_copy'}>
	 */
	public static function danger_zone_delete_gate_cases(): iterable {
		$plugin_caps = array_fill_keys( array( 'manage_options', 'update_plugins', 'delete_plugins', 'activate_plugins' ), true );
		$theme_caps  = array_fill_keys( array( 'manage_options', 'update_themes', 'delete_themes' ), true );

		yield 'plugin with delete and activate caps' => array( 'plugin', $plugin_caps, true, false, 'form' );
		yield 'plugin missing delete_plugins' => array( 'plugin', array( 'delete_plugins' => false ) + $plugin_caps, true, false, 'capability' );
		yield 'plugin missing activate_plugins' => array( 'plugin', array( 'activate_plugins' => false ) + $plugin_caps, true, false, 'capability' );
		yield 'theme with delete_themes' => array( 'theme', $theme_caps, true, false, 'form' );
		yield 'theme missing delete_themes' => array( 'theme', array( 'delete_themes' => false ) + $theme_caps, true, false, 'capability' );
		yield 'plugin blocked by file_mods_disabled' => array(
			'plugin',
			array(
				'update_plugins' => false,
				'delete_plugins' => false,
			) + $plugin_caps,
			false,
			false,
			'file_mods',
		);
		yield 'theme blocked by file_mods_disabled' => array(
			'theme',
			array(
				'update_themes' => false,
				'delete_themes' => false,
			) + $theme_caps,
			false,
			false,
			'file_mods',
		);
		yield 'working copy takes precedence over others' => array(
			'plugin',
			array(
				'delete_plugins'   => false,
				'activate_plugins' => false,
			) + $plugin_caps,
			false,
			true,
			'working_copy',
		);
	}

	/**
	 * @param 'plugin'|'theme'                               $type
	 * @param array<string, bool>                            $capabilities
	 * @param 'form'|'capability'|'file_mods'|'working_copy' $expected_state
	 */
	#[DataProvider( 'danger_zone_delete_gate_cases' )]
	public function test_danger_zone_gates_delete_form_by_state_and_capabilities(
		string $type,
		array $capabilities,
		bool $file_mods_allowed,
		bool $working_copy,
		string $expected_state
	): void {
		$GLOBALS['ran_booster_test_capabilities']                = $capabilities;
		$GLOBALS['ran_booster_diagnostic_policy_allowed']        = $file_mods_allowed;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;

		try {
			$is_theme             = 'theme' === $type;
			$package              = $this->make_package( $is_theme );
			$package_view         = $is_theme ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
			$identifier_value     = $is_theme ? 'example-theme' : 'example/example.php';
			$package_danger_open  = true;
			$package_working_copy = $working_copy;

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
			$html  = (string) ob_get_clean();
			$xpath = self::dom_xpath( $html );

			self::assertStringContainsString(
				'<span id="ran-booster-package-danger-zone-heading" data-ran-booster-ui-disclosure-heading="h3" role="heading" aria-level="3"><span class="ran-booster-inline-label">'
					. \RAN\Admin\Component\AdminIcon::markup( 'alert', 'ran-booster-icon--danger', 16 )
					. '<span>Danger zone</span></span></span>',
				$html
			);

			// Unlink form remains available regardless of delete gate state.
			self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-unlink-form]//button[@type="submit" and not(@disabled)])' ) );

			$gates = array(
				'form'         => '//input[@name="ran_booster[action]" and @value="unlink-delete-' . $type . '"]',
				'working_copy' => '//*[@id="ran-booster-delete-working-copy-notice-' . $type . '" and @data-ran-booster-working-copy-delete-notice]',
				'file_mods'    => '//*[@id="ran-booster-delete-file-mods-notice-' . $type . '" and @data-ran-booster-file-mods-delete-notice]',
				'capability'   => '//*[@id="ran-booster-delete-capability-notice-' . $type . '" and @data-ran-booster-delete-capability-notice]',
			);
			foreach ( $gates as $state => $query ) {
				self::assertSame( $state === $expected_state ? 1.0 : 0.0, $xpath->evaluate( 'count(' . $query . ')' ), $state );
			}
		} finally {
			unset(
				$GLOBALS['ran_booster_test_capabilities'],
				$GLOBALS['ran_booster_test_capability_checks'],
				$GLOBALS['ran_booster_diagnostic_policy_allowed'],
				$GLOBALS['ran_booster_diagnostic_policy_contexts'],
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
				$GLOBALS['ran_booster_package_mutation_guard_contexts']
			);
		}
	}

	private function make_package( bool $is_theme ): Plugin|Theme {
		$package = $is_theme
			? new Theme()
			: Plugin::from_wp_array(
				'example/example.php',
				array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
					+ array(
						'Name'    => 'Example Plugin',
						'Network' => false,
					)
			);
		$package->set_repository( new ManagedRepository( 'gh', $is_theme ? 'owner/example-theme' : 'owner/example', $is_theme ? 'repository-2' : 'repository-1', 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		return $package;
	}
}
