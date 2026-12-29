<?php
/**
 * Rendered DOM and translation contracts for opt-in busy labels and live status regions on package forms.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMElement;
use DOMNodeList;
use DOMXPath;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\Tests\Support\DomXPathTrait;

/** Verifies busy-label translation wiring and one-status-region-per-form accessibility contracts. */
final class PackageBusyLabelContractTest extends TestCase {
	use DomXPathTrait;

	private const string STATUS_XPATH = '//*[@role="status" and @aria-live="polite" and @data-ran-booster-submit-busy-status]';

	#[Before]
	protected function reset_view_globals(): void {
		$_POST = array();

		$GLOBALS['ran_booster_admin_test_translations']          = array();
		$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_test_capabilities']                = array_fill_keys( array( 'manage_options', 'update_plugins', 'delete_plugins', 'activate_plugins' ), true );
	}

	#[After]
	protected function clear_view_globals(): void {
		$_POST = array();
		unset(
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_diagnostic_policy_allowed'],
			$GLOBALS['ran_booster_diagnostic_policy_contexts'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks']
		);
	}

	/** @return iterable<string, array{string, string, string, int, bool, string}> */
	public static function busy_view_cases(): iterable {
		yield 'edit htmx form' => array( 'edit', '//button[@data-ran-booster-package-settings-save]', 'Saving…', 1, false, '[not(ancestor::*[@id="ran-booster-danger-zone"])]' );
		yield 'create plain post form' => array( 'create', '//button[@data-ran-booster-install-submit="primary"]', 'Installing…', 1, true, '' );
		yield 'index bulk htmx form' => array( 'index', '//button[@data-ran-booster-bulk-apply]', 'Applying…', 1, false, '' );
		yield 'recovery plain post form' => array( 'recovery', '//button[starts-with(normalize-space(), "Stop managing ")]', 'Stopping…', 1, true, '' );
		yield 'danger zone unlink and delete forms' => array( 'danger-zone', '//form[@data-ran-booster-unlink-form]//button[@data-ran-booster-package-removal-submit]', 'Stopping…', 2, true, '' );
		yield 'danger zone working copy single form' => array( 'danger-zone-working-copy', '//form[@data-ran-booster-unlink-form]//button[@data-ran-booster-package-removal-submit]', 'Stopping…', 1, true, '' );
	}

	#[DataProvider( 'busy_view_cases' )]
	public function test_package_views_translate_busy_labels_and_pair_one_status_region_per_form(
		string $view,
		string $button_xpath,
		string $busy_label,
		int $expected_status,
		bool $opt_in,
		string $scope
	): void {
		$translated = 'Translated ' . $busy_label;
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $busy_label ] = $translated;

		$xpath   = $this->render_view( $view );
		$buttons = $xpath->query( $button_xpath );
		self::assertInstanceOf( DOMNodeList::class, $buttons );
		self::assertCount( 1, $buttons, 'Expected one action button for ' . $view );

		$button = $buttons->item( 0 );
		self::assertInstanceOf( DOMElement::class, $button );
		self::assertSame( $translated, $button->getAttribute( 'data-ran-booster-busy-label' ) );
		self::assertNotSame( '', trim( $button->getAttribute( 'data-ran-booster-busy-message' ) ) );

		self::assert_xpath_count( $expected_status, $xpath, self::STATUS_XPATH . $scope );
		self::assert_xpath_count( $opt_in ? $expected_status : 0, $xpath, '//*[@data-ran-booster-submit-busy]' . $scope );
	}

	private function render_view( string $view ): DOMXPath {
		$template = match ( $view ) {
			'edit', 'index', 'recovery'               => $view,
			'create'                                  => 'create',
			'danger-zone', 'danger-zone-working-copy' => 'danger-zone',
			default                                   => throw new InvalidArgumentException( 'Unknown package view: ' . $view ),
		};

		$package_view = PackagePagePresenter::plugin();
		$package      = Plugin::from_wp_array(
			'example/example.php',
			array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
				+ array(
					'Name'    => 'Example Plugin',
					'Network' => false,
				)
		);
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repo-42', 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );

		$identifier_value          = 'example/example.php';
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                  => 'gh',
					'label'                 => 'GitHub',
					'owner_label'           => 'Owner',
					'repository_url_base'   => 'https://github.com/',
					'credentials_url'       => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'default_credential_id' => '',
					'public_lookup'         => null,
					'credential_profiles'   => array(),
				) + array_fill_keys( array( 'available', 'browse', 'deploy', 'webhooks' ), true )
					+ array_fill_keys( array( 'credentialed_public_browse', 'provider_default_public_lookup_profile' ), false ),
			),
		);
		$package_providers         = $package_provider_settings['providers'];
		$packages                  = array( $package );
		$package_source            = array();
		$package_working_copy      = 'danger-zone-working-copy' === $view;
		$package_danger_open       = 'danger-zone' === $template;

		if ( 'create' === $template ) {
			$_POST['ran_booster']       = array(
				'action'     => 'install-plugin',
				'provider'   => 'gh',
				'repository' => 'owner/example',
			);
			$explicit_provider          = false;
			$open_repository_picker     = false;
			$managed_package_identifier = '';
		} elseif ( 'recovery' === $view ) {
			$recovery_identifier   = $identifier_value;
			$recovery_name         = 'Example Plugin';
			$recovery_state        = 'damaged';
			$recovery_reason       = 'Saved settings are damaged.';
			$recovery_blocker      = null;
			$recovery_confirmation = array(
				'id'               => '1',
				'package'          => $identifier_value,
				'type'             => 1,
				'adoption_token'   => str_repeat( 'a', 64 ),
				'source'           => 'branch',
				'digest'           => str_repeat( 'b', 64 ),
				'installed_digest' => str_repeat( 'c', 64 ),
			);
		}

		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/packages/' . $template . '.php';
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		return self::dom_xpath( $html );
	}
}
