<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionRenderer.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;

final class PackageIndexWorkingCopyBadgeTest extends TestCase {
	public function test_working_copy_badge_renders_beside_paused_on_updates_line_with_label_only(): void {
		$packages               = array(
			$this->plugin( 'working/working.php', 'Working Plugin' ),
			$this->plugin( 'unpaused-working/unpaused-working.php', 'Unpaused Working Plugin' ),
			$this->plugin( 'clean/clean.php', 'Clean Plugin' ),
		);
		$package_providers      = array(
			array(
				'code'                => 'gh',
				'label'               => 'GitHub',
				'deploy'              => true,
				'credential_profiles' => array(),
			),
		);
		$package_view           = PackagePagePresenter::plugin();
		$package_paused         = array( 'working/working.php' );
		$package_working_copies = array( 'working/working.php', 'unpaused-working/unpaused-working.php' );
		$package_activity       = array(
			'items'       => array(),
			'unavailable' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new \DOMXPath( $document );

		$rows = '//tr[contains(@class, "ran-booster-package-row--primary")]';
		self::assertSame( 3.0, $xpath->evaluate( 'count(' . $rows . '//p[contains(@class, "ran-booster-package-row__update-state")])' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count((' . $rows . ')[1]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count((' . $rows . ')[1]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")][1][normalize-space()="Manual"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count((' . $rows . ')[1]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")][2][normalize-space()="Paused" and contains(@class, "is-medium-intent")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count((' . $rows . ')[1]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")][3][normalize-space()="Working copy" and contains(@class, "is-medium-intent")])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count((' . $rows . ')[2]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count((' . $rows . ')[2]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")][1][normalize-space()="Manual"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count((' . $rows . ')[2]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")][2][normalize-space()="Working copy" and contains(@class, "is-medium-intent")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count((' . $rows . ')[2]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")][normalize-space()="Paused"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count((' . $rows . ')[3]//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge")])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(' . $rows . '//p[contains(@class, "ran-booster-package-row__update-state")]/*[contains(@class, "ran-wp-ui-badge") and normalize-space()="Working copy"])' ) );
		self::assertSame(
			'Working copy: Booster never overwrites these files. Updates are off.',
			trim( (string) $xpath->evaluate( 'string((' . $rows . ')[1]//p[contains(@class, "ran-booster-package-row__status-line")][1])' ) )
		);
		self::assertSame(
			'Working copy: Booster never overwrites these files. Updates are off.',
			trim( (string) $xpath->evaluate( 'string((' . $rows . ')[2]//p[contains(@class, "ran-booster-package-row__status-line")][1])' ) )
		);
		self::assertSame(
			'Manual: use Reinstall when you\'re ready.',
			trim( (string) $xpath->evaluate( 'string((' . $rows . ')[3]//p[contains(@class, "ran-booster-package-row__status-line")][1])' ) )
		);

		$reason = PackagePagePresenter::working_copy_disabled_reason();
		foreach ( array( 1, 2 ) as $working_row ) {
			self::assertSame(
				'0',
				(string) $xpath->evaluate( 'string((' . $rows . ')[' . $working_row . ']//input[@data-ran-booster-package-checkbox]/@data-ran-booster-branch-reinstall-eligible)' )
			);
			self::assertSame(
				1.0,
				$xpath->evaluate( 'count((' . $rows . ')[' . $working_row . ']//button[@data-ran-booster-update-button][@disabled][@aria-disabled="true"][@data-update-can-run="0"][@title="' . $reason . '"])' )
			);
		}
		self::assertSame(
			'1',
			(string) $xpath->evaluate( 'string((' . $rows . ')[3]//input[@data-ran-booster-package-checkbox]/@data-ran-booster-branch-reinstall-eligible)' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count((' . $rows . ')[3]//button[@data-ran-booster-update-button][not(@disabled)][@aria-disabled="false"][@data-update-can-run="1"])' )
		);
	}

	public function test_working_copy_badge_renders_on_package_edit_heading_only_for_a_working_copy(): void {
		$package                          = $this->plugin( 'working/working.php', 'Working Plugin' );
		$package_view                     = PackagePagePresenter::plugin();
		$package_provider_settings        = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                  => 'gh',
					'label'                 => 'GitHub',
					'owner_label'           => 'Owner',
					'repository_url_base'   => 'https://github.com/',
					'credentials_url'       => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
					'available'             => true,
					'browse'                => true,
					'deploy'                => true,
					'webhooks'              => true,
					'default_credential_id' => '',
					'credential_profiles'   => array(),
				),
			),
		);
		$package_source                   = $package_view->get_source_choice_defaults( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=working/working.php' );
		$development_environment_detected = true;
		$repository_branch_check_args     = array( 'check' => '1' );
		$reason                           = PackagePagePresenter::working_copy_disabled_reason();

		foreach ( array( true, false ) as $package_working_copy ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();

			$document = new \DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$document->loadHTML( $html );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			$xpath = new \DOMXPath( $document );

			$heading = '//header[contains(@class, "ran-booster-package-settings__heading")]/div[contains(@class, "ran-booster-identity-header__title-row")]/h2[contains(@class, "ran-booster-page-heading__title")]';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $heading . '[normalize-space()="Edit Working Plugin"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(' . $heading . '[contains(normalize-space(), "Working copy")])' ) );
			self::assertSame(
				$package_working_copy ? 1.0 : 0.0,
				$xpath->evaluate( 'count(' . $heading . '/following-sibling::*[contains(@class, "ran-wp-ui-badge") and contains(@class, "is-medium-intent") and normalize-space()="Working copy"])' )
			);
			self::assertSame( $package_working_copy ? 1 : 0, substr_count( $html, 'Working copy' ) );

			// No-JS working-copy state: one visible reason line, disabled Reinstall, enabled Check now, hidden local-edits warning, unchanged Updates select.
			self::assertSame(
				$package_working_copy ? 1.0 : 0.0,
				$xpath->evaluate( 'count(//p[@id="ran-booster-working-copy-reason"][@data-ran-booster-working-copy-reason][normalize-space()="' . $reason . '"])' )
			);
			self::assertSame(
				$package_working_copy ? 1.0 : 0.0,
				$xpath->evaluate( 'count(//button[@data-ran-booster-settings-reinstall][@disabled][@aria-disabled="true"][@aria-describedby="ran-booster-working-copy-reason"][@data-ran-booster-working-copy="1"][@data-ran-booster-reinstall-capable="0"])' )
			);
			self::assertSame(
				1.0,
				$xpath->evaluate( 'count(//button[@id="ran-booster-branch-readiness-check"][not(@disabled)])' )
			);
			self::assertSame(
				$package_working_copy ? 0.0 : 1.0,
				$xpath->evaluate( 'count(//*[@data-ran-booster-local-development-warning])' )
			);
			self::assertSame(
				1.0,
				$xpath->evaluate( 'count(//select[@id="ran-booster-deployment-policy"][not(@disabled)]/option[@value="manual"][@selected])' )
			);
		}
	}

	/** @return array<string, array{'plugin'|'theme', bool}> */
	public static function danger_zone_working_copy_cases(): array {
		return array(
			'plugin working copy'     => array( 'plugin', true ),
			'plugin non-working copy' => array( 'plugin', false ),
			'theme working copy'      => array( 'theme', true ),
			'theme non-working copy'  => array( 'theme', false ),
		);
	}

	#[DataProvider( 'danger_zone_working_copy_cases' )]
	public function test_danger_zone_omits_delete_form_and_explains_refusal_for_working_copies(
		string $type,
		bool $package_working_copy
	): void {
		$is_theme = 'theme' === $type;
		if ( $is_theme ) {
			$package = new \RAN\Theme();
			$package->set_repository( new ManagedRepository( 'gh', 'owner/working-theme', 'repository-2', 'main' ) );
			$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		} else {
			$package = $this->plugin( 'working/working.php', 'Working Plugin' );
		}
		$package_view        = $is_theme ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
		$identifier_value    = $is_theme ? 'working-theme' : 'working/working.php';
		$package_danger_open = true;
		$unlink_checkbox_id  = 'ran-booster-confirm-unlink-' . $type;
		$delete_checkbox_id  = 'ran-booster-confirm-delete-' . $type;
		$description_id      = $delete_checkbox_id . '-description';
		$notice_id           = 'ran-booster-delete-working-copy-notice-' . $type;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/danger-zone.php';
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . (string) ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		// Stop managing form remains rendered and enabled in both states.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-unlink-form]//input[@id="' . $unlink_checkbox_id . '"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-unlink-form]//button[@type="submit" and not(@disabled)])' ) );

		$notice_nodes = $xpath->query( '//*[@id="' . $notice_id . '" and @data-ran-booster-working-copy-delete-notice]' );
		self::assertInstanceOf( \DOMNodeList::class, $notice_nodes );
		$notice = $notice_nodes->item( 0 );

		if ( $package_working_copy ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@data-ran-booster-confirmed-package-removal])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@name="ran_booster[action]" and @value="unlink-delete-' . $type . '"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@id="' . $delete_checkbox_id . '"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//button[contains(normalize-space(), "Stop managing and delete")])' ) );
			self::assertInstanceOf( \DOMElement::class, $notice );
			$notice_text = (string) $xpath->evaluate( 'string(//*[@id="' . $notice_id . '"])' );
			foreach ( array( 'Deletion unavailable for working copies', 'version-controlled working copy', '.git', '.svn', '.hg', '.bzr', 'Stop managing ' . $type, $is_theme ? 'Themes screen' : 'Plugins screen' ) as $phrase ) {
				self::assertStringContainsString( $phrase, $notice_text );
			}
		} else {
			self::assertNull( $notice );
			self::assertSame( 2.0, $xpath->evaluate( 'count(//form[@data-ran-booster-confirmed-package-removal])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[action]" and @value="unlink-delete-' . $type . '"])' ) );
			self::assertSame( $description_id, (string) $xpath->evaluate( 'string(//input[@id="' . $delete_checkbox_id . '"]/@aria-describedby)' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $description_id . '"])' ) );
			self::assertSame( 'I understand this will remove the ' . $type . ' from this WordPress site.', trim( (string) $xpath->evaluate( 'string(//label[@for="' . $delete_checkbox_id . '"])' ) ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//form[.//input[@id="' . $delete_checkbox_id . '"]]//button[@type="submit" and not(@disabled) and not(@aria-describedby)])' ) );
		}
	}

	private function plugin( string $identifier, string $name ): Plugin {
		$plugin = Plugin::from_wp_array(
			$identifier,
			array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
				+ array(
					'Name'    => $name,
					'Network' => false,
				)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/' . dirname( $identifier ), 'repository-1', 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );
		return $plugin;
	}
}
