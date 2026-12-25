<?php
/**
 * Rendered DOM and translation contracts for opt-in busy labels and live announcements on slow package form actions.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;

/** Markup and translation contract for opt-in busy labels and status regions on slow package actions. */
final class PackageBusyLabelContractTest extends TestCase {

	private const STATUS_XPATH = '//*[@role="status" and @aria-live="polite" and @data-ran-booster-submit-busy-status]';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST = array();

		$GLOBALS['ran_booster_admin_test_translations']          = array();
		$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'   => true,
			'update_plugins'   => true,
			'delete_plugins'   => true,
			'activate_plugins' => true,
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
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

	/**
	 * Each row: view key, XPath for the action button, expected untranslated busy label msgid.
	 *
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function action_provider(): iterable {
		yield 'branch check now' => array( 'branch-readiness', '//button[@id="ran-booster-branch-readiness-check" and normalize-space()="Check now"]', 'Checking…' );
		yield 'save settings' => array( 'edit', '//button[@data-ran-booster-package-settings-save]', 'Saving…' );
		yield 'install' => array( 'create', '//button[@data-ran-booster-install-submit="primary" and normalize-space()="Install plugin"]', 'Installing…' );
		yield 'bulk apply' => array( 'index', '//button[@data-ran-booster-bulk-apply and normalize-space()="Apply"]', 'Applying…' );
		yield 'stop managing recovery' => array( 'recovery', '//button[starts-with(normalize-space(), "Stop managing ")]', 'Stopping…' );
		yield 'stop managing danger zone' => array( 'danger-zone', '//form[@data-ran-booster-unlink-form]//button[@data-ran-booster-package-removal-submit and normalize-space()="Stop managing plugin"]', 'Stopping…' );
		yield 'stop managing and delete' => array( 'danger-zone', '//button[@data-ran-booster-package-removal-submit and starts-with(normalize-space(), "Stop managing and delete")]', 'Deleting…' );
	}

	#[DataProvider( 'action_provider' )]
	public function test_the_button_carries_a_busy_label_and_message( string $view, string $button_xpath, string $busy_label ): void {
		$translated = 'Translated ' . $busy_label;
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $busy_label ] = $translated;

		$xpath   = $this->xpath( $this->render_view( $view ) );
		$buttons = $xpath->query( $button_xpath );
		self::assertInstanceOf( DOMNodeList::class, $buttons );
		self::assertCount( 1, $buttons, 'Expected one action button for ' . $view );

		$button = $buttons->item( 0 );
		self::assertInstanceOf( DOMElement::class, $button );
		self::assertSame( $translated, $button->getAttribute( 'data-ran-booster-busy-label' ), 'The busy label is translated in the ran-booster domain.' );
		self::assertNotSame( '', trim( $button->getAttribute( 'data-ran-booster-busy-message' ) ) );
	}

	/**
	 * Each row: marker inside ReleaseManagementDisplay.php button, expected busy label.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function release_action_provider(): iterable {
		yield 'check now' => array( "'Check now'", 'Checking…' );
		yield 'use releases' => array( 'data-ran-booster-use-releases ', 'Switching…' );
		yield 'check branch' => array( 'data-ran-booster-use-branch ', 'Checking…' );
	}

	#[DataProvider( 'release_action_provider' )]
	public function test_release_display_button_carries_a_busy_label_and_message( string $marker, string $busy_label ): void {
		$button = $this->button_containing( $this->release_display_source(), $marker );

		self::assertStringContainsString( "__( '" . $busy_label . "', 'ran-booster' )", $button, 'The busy label is translatable.' );
		self::assertStringContainsString( 'data-ran-booster-busy-label="', $button );
		self::assertStringContainsString( 'data-ran-booster-busy-message="', $button );
	}

	/**
	 * Each row: view key, expected status count, whether plain POST forms opt in, optional XPath scope filter.
	 *
	 * @return iterable<string, array{string, int, bool, string}>
	 */
	public static function view_provider(): iterable {
		// Exclude the nested danger-zone include so edit.php asserts only its own HTMX edit form.
		yield 'edit' => array( 'edit', 1, false, '[not(ancestor::*[@id="ran-booster-danger-zone"])]' );
		yield 'create' => array( 'create', 1, true, '' );
		yield 'create managed' => array( 'create-managed', 1, true, '' );
		yield 'bulk' => array( 'index', 1, false, '' );
		yield 'recovery' => array( 'recovery', 1, true, '' );
		yield 'danger zone' => array( 'danger-zone', 2, true, '' );
		yield 'danger zone working copy' => array( 'danger-zone-working-copy', 1, true, '' );
	}

	#[DataProvider( 'view_provider' )]
	public function test_the_view_announces_through_one_status_element_per_form(
		string $view,
		int $expected_status,
		bool $opt_in,
		string $scope
	): void {
		$xpath = $this->xpath( $this->render_view( $view ) );

		self::assertSame(
			(float) $expected_status,
			$xpath->evaluate( 'count(' . self::STATUS_XPATH . $scope . ')' ),
			'Each busy form has exactly one status element.'
		);
		self::assertSame(
			(float) ( $opt_in ? $expected_status : 0 ),
			$xpath->evaluate( 'count(//*[@data-ran-booster-submit-busy]' . $scope . ')' ),
			'Only plain POST forms opt in; HTMX forms use the same attributes through the mutation path.'
		);
	}

	public function test_release_view_has_a_status_in_each_busy_form(): void {
		$source = $this->release_display_source();

		// Check releases, branch track form (literal), switch confirmation inline + dialog, managed review dialog, return-to-branch Step 1 + Step 2 inline + dialog, and managed track (shared template). Switch-to-releases Recheck uses HTMX + single ranBoosterAnnounce().
		self::assertSame( 9, substr_count( $source, 'role="status" aria-live="polite" data-ran-booster-submit-busy-status' ) );
		self::assertStringContainsString( "'branch' === \$mode", $source );
	}

	public function test_create_form_gives_each_install_button_its_own_label_and_status_once(): void {
		$xpath = $this->xpath( $this->render_view( 'create' ) );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-submit-busy])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . self::STATUS_XPATH . ')' ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//button[@data-ran-booster-install-submit="another" and contains(@data-ran-booster-busy-message, "Installing and preparing another.")])' )
		);
		// Both install buttons are enabled once a repository is found (before lookup, create.php renders them disabled while keeping busy labels).
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//button[@disabled and (@data-ran-booster-busy-label or @data-ran-booster-busy-message)])' )
		);

		$managed = $this->xpath( $this->render_view( 'create-managed' ) );
		self::assertSame(
			1.0,
			$managed->evaluate( 'count(//button[@name="ran_booster[install_another]" and @data-ran-booster-busy-label and @data-ran-booster-busy-message])' )
		);
		self::assertSame(
			0.0,
			$managed->evaluate( 'count(//button[@disabled and (@data-ran-booster-busy-label or @data-ran-booster-busy-message)])' )
		);

		$release = $this->release_display_source();
		self::assertStringContainsString( 'data-ran-booster-release-install hidden', $release );
		self::assertStringNotContainsString( 'Installing the published release.', $release );
	}

	private function render_view( string $view ): string {
		$package_view              = PackagePagePresenter::plugin();
		$package                   = $this->make_plugin();
		$identifier_value          = 'example/example.php';
		$package_provider_settings = $this->provider_settings();
		$package_providers         = $package_provider_settings['providers'];
		$packages                  = array( $package );

		ob_start();
		if ( 'branch-readiness' === $view ) {
			$provider_code                = 'gh';
			$provider_webhook_available   = true;
			$branch_value                 = 'main';
			$deployment_policy            = DeploymentPolicy::MANUAL->value;
			$stored_deployment_policy     = DeploymentPolicy::MANUAL->value;
			$is_package_edit              = true;
			$provider_repository_id       = 'repo-42';
			$repository_value             = 'owner/example';
			$repository_branch_check_args = array(
				'ran_booster_repository_branch_check'  => '0123456789abcdef',
				'_ran_booster_repository_branch_nonce' => 'check-nonce',
			);
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
		} elseif ( 'edit' === $view ) {
			$package_source       = array();
			$package_working_copy = false;
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		} elseif ( 'create' === $view || 'create-managed' === $view ) {
			$_POST['ran_booster'] = array(
				'action'     => 'install-plugin',
				'provider'   => 'gh',
				'repository' => 'owner/example',
			);

			$explicit_provider          = false;
			$open_repository_picker     = false;
			$managed_package_identifier = 'create-managed' === $view ? $identifier_value : '';
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		} elseif ( 'index' === $view ) {
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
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
			require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
		} elseif ( 'danger-zone' === $view || 'danger-zone-working-copy' === $view ) {
			$package_danger_open  = true;
			$package_working_copy = 'danger-zone-working-copy' === $view;
			require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
		} else {
			ob_end_clean();
			throw new \InvalidArgumentException( 'Unknown package view: ' . $view );
		}

		return (string) ob_get_clean();
	}

	private function make_plugin(): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
				+ array(
					'Name'    => 'Example Plugin',
					'Network' => false,
				)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repo-42', 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );

		return $plugin;
	}

	/** @return array{default_provider: string, providers: list<array<string, mixed>>} */
	private function provider_settings(): array {
		return array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new DOMXPath( $document );
	}

	private function button_containing( string $source, string $marker ): string {
		$position = strpos( $source, $marker );
		self::assertIsInt( $position, 'Marker not found: ' . $marker );
		$start = strrpos( substr( $source, 0, $position ), '<button' );
		$end   = strpos( $source, '</button>', $position );
		self::assertIsInt( $start, 'No opening button for marker: ' . $marker );
		self::assertIsInt( $end, 'No closing button for marker: ' . $marker );

		return substr( $source, $start, $end - $start );
	}

	private function release_display_source(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Focused contract for fenced ReleaseManagement display source.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php' );
		self::assertIsString( $source );

		return $source;
	}
}
