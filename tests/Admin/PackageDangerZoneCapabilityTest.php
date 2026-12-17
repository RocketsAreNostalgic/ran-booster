<?php
/**
 * Capability, file-modification, and working-copy gating tests for views/packages/danger-zone.php.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\Theme;

/** Verifies Danger Zone unlink remains available while delete form gating matches PackageAdminController. */
final class PackageDangerZoneCapabilityTest extends TestCase {

	/**
	 * @return array<string, array{
	 *     'plugin'|'theme',
	 *     array<string, bool>,
	 *     bool,
	 *     bool,
	 *     'form'|'capability'|'file_mods'|'working_copy'
	 * }>
	 */
	public static function danger_zone_delete_gate_cases(): array {
		return array(
			'plugin with delete and activate caps'      => array(
				'plugin',
				array(
					'manage_options'   => true,
					'update_plugins'   => true,
					'delete_plugins'   => true,
					'activate_plugins' => true,
				),
				true,
				false,
				'form',
			),
			'plugin missing delete_plugins'             => array(
				'plugin',
				array(
					'manage_options'   => true,
					'update_plugins'   => true,
					'delete_plugins'   => false,
					'activate_plugins' => true,
				),
				true,
				false,
				'capability',
			),
			'plugin missing activate_plugins'           => array(
				'plugin',
				array(
					'manage_options'   => true,
					'update_plugins'   => true,
					'delete_plugins'   => true,
					'activate_plugins' => false,
				),
				true,
				false,
				'capability',
			),
			'theme with delete_themes'                  => array(
				'theme',
				array(
					'manage_options' => true,
					'update_themes'  => true,
					'delete_themes'  => true,
				),
				true,
				false,
				'form',
			),
			'theme missing delete_themes'               => array(
				'theme',
				array(
					'manage_options' => true,
					'update_themes'  => true,
					'delete_themes'  => false,
				),
				true,
				false,
				'capability',
			),
			'plugin blocked by file_mods_disabled'      => array(
				'plugin',
				array(
					'manage_options'   => true,
					'update_plugins'   => false,
					'delete_plugins'   => false,
					'activate_plugins' => true,
				),
				false,
				false,
				'file_mods',
			),
			'theme blocked by file_mods_disabled'       => array(
				'theme',
				array(
					'manage_options' => true,
					'update_themes'  => false,
					'delete_themes'  => false,
				),
				false,
				false,
				'file_mods',
			),
			'working copy takes precedence over others' => array(
				'plugin',
				array(
					'manage_options'   => true,
					'update_plugins'   => true,
					'delete_plugins'   => false,
					'activate_plugins' => false,
				),
				false,
				true,
				'working_copy',
			),
		);
	}

	/**
	 * @param 'plugin'|'theme'                             $type
	 * @param array<string, bool>                          $capabilities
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
			$package              = $is_theme ? $this->theme() : $this->plugin();
			$package_view         = $is_theme ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
			$identifier_value     = $is_theme ? 'example-theme' : 'example/example.php';
			$package_danger_open  = true;
			$package_working_copy = $working_copy;

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
			$document = new \DOMDocument();
			$document->loadHTML( '<?xml encoding="utf-8" ?>' . (string) ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );

			// Unlink form remains available regardless of delete gate state.
			self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-unlink-form]//button[@type="submit" and not(@disabled)])' ) );

			$has_delete_form = 'form' === $expected_state;
			self::assertSame(
				$has_delete_form ? 1.0 : 0.0,
				$xpath->evaluate( 'count(//input[@name="ran_booster[action]" and @value="unlink-delete-' . $type . '"])' )
			);
			self::assertSame(
				$has_delete_form ? 1.0 : 0.0,
				$xpath->evaluate( 'count(//button[contains(normalize-space(), "Stop managing and delete")])' )
			);
			self::assertSame(
				'working_copy' === $expected_state ? 1.0 : 0.0,
				$xpath->evaluate( 'count(//*[@id="ran-booster-delete-working-copy-notice-' . $type . '" and @data-ran-booster-working-copy-delete-notice])' )
			);
			self::assertSame(
				'file_mods' === $expected_state ? 1.0 : 0.0,
				$xpath->evaluate( 'count(//*[@id="ran-booster-delete-file-mods-notice-' . $type . '" and @data-ran-booster-file-mods-delete-notice])' )
			);
			self::assertSame(
				'capability' === $expected_state ? 1.0 : 0.0,
				$xpath->evaluate( 'count(//*[@id="ran-booster-delete-capability-notice-' . $type . '" and @data-ran-booster-delete-capability-notice])' )
			);

			if ( 'capability' === $expected_state ) {
				$notice_text = (string) $xpath->evaluate( 'string(//*[@id="ran-booster-delete-capability-notice-' . $type . '"])' );
				self::assertStringContainsString( 'Deletion unavailable', $notice_text );
				self::assertStringContainsString(
					$is_theme
						? 'Deleting a theme from Booster requires permission to delete themes on this site.'
						: 'Deleting a plugin from Booster requires permission to deactivate and delete plugins on this site.',
					$notice_text
				);
			} elseif ( 'file_mods' === $expected_state ) {
				$notice_text = (string) $xpath->evaluate( 'string(//*[@id="ran-booster-delete-file-mods-notice-' . $type . '"])' );
				self::assertStringContainsString( 'This site does not allow file changes', $notice_text );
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

	private function plugin(): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
				+ array(
					'Name'    => 'Example Plugin',
					'Network' => false,
				)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-1', 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );
		return $plugin;
	}

	private function theme(): Theme {
		$theme = new Theme();
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example-theme', 'repository-2', 'main' ) );
		$theme->set_deployment_policy( DeploymentPolicy::MANUAL );
		return $theme;
	}
}
