<?php
/**
 * Covers release immutability warning rendering in the deployment-policy field view.
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageStatusProjection;

final class DeploymentPolicyImmutabilityToggleTest extends TestCase {
	#[Before]
	protected function reset_translations(): void {
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
		$GLOBALS['ran_booster_package_view_translations']     = array();
	}

	public function test_release_not_immutable_warning_initial_visibility_and_aria_describedby_by_policy(): void {
		$base = array(
			'package_automation_source'  => 'release_asset',
			'package_operation_layout'   => true,
			'package_policy_labelled_by' => 'ran-booster-package-operation-heading',
			'edit_projection'            => array( 'release_not_immutable_warning' => self::warning_payload() ),
		);

		self::assert_html(
			$this->render_policy( 'automatic', $base ),
			array(
				'id="ran-booster-release-not-immutable-warning"',
				'data-ran-booster-release-not-immutable-warning',
				'Automatic won&#039;t install v3.1.0: the release isn&#039;t immutable.',
				'aria-describedby="ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning"',
			),
			array( 'data-ran-booster-release-not-immutable-warning hidden' )
		);

		foreach ( array( 'manual', 'disabled' ) as $policy ) {
			self::assert_html(
				$this->render_policy( $policy, $base ),
				array(
					'id="ran-booster-release-not-immutable-warning"',
					'data-ran-booster-release-not-immutable-warning hidden',
					'Automatic won&#039;t install v3.1.0: the release isn&#039;t immutable.',
					'aria-describedby="ran-booster-deployment-policy-description"',
				),
				array( 'ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning' ),
				$policy
			);
		}
	}

	/**
	 * When PackageStatusProjection::edit() leaves release_not_immutable_warning null under
	 * manual/disabled policy, deployment-policy.php still resolves the hidden warning from
	 * $package_source['release_summary'] so switching Updates to Automatic reveals it live.
	 *
	 * @param array<string, mixed> $release_summary
	 */
	#[DataProvider( 'release_summary_facts_provider' )]
	public function test_release_summary_fallback_renders_hidden_warning_only_for_not_immutable_facts(
		string $policy,
		array $release_summary,
		bool $expects_warning,
		bool $expects_hidden
	): void {
		$html = $this->render_policy(
			$policy,
			array(
				'package_automation_source'  => 'release_asset',
				'package_operation_layout'   => true,
				'package_policy_labelled_by' => 'ran-booster-package-operation-heading',
				'edit_projection'            => array( 'release_not_immutable_warning' => null ),
				'package_source'             => array( 'release_summary' => $release_summary ),
			)
		);

		if ( ! $expects_warning ) {
			self::assert_html(
				$html,
				array( 'aria-describedby="ran-booster-deployment-policy-description"' ),
				array( 'data-ran-booster-release-not-immutable-warning', 'isn&#039;t immutable' )
			);
			return;
		}

		$message = 'Automatic won&#039;t install v1.4.0: the release isn&#039;t immutable.';
		if ( $expects_hidden ) {
			self::assert_html(
				$html,
				array(
					'data-ran-booster-release-not-immutable-warning hidden',
					'aria-describedby="ran-booster-deployment-policy-description"',
					$message,
				)
			);
			return;
		}

		self::assert_html(
			$html,
			array(
				'data-ran-booster-release-not-immutable-warning',
				'aria-describedby="ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning"',
				$message,
			),
			array( 'data-ran-booster-release-not-immutable-warning hidden' )
		);
	}

	/** @return iterable<string, array{string, array<string, mixed>, bool, bool}> */
	public static function release_summary_facts_provider(): iterable {
		yield 'manual with publication_immutable false renders hidden' => array( 'manual', self::release_summary( false, true ), true, true );
		yield 'disabled with immutable release and provenance_verified false omits warning' => array( 'disabled', self::release_summary( true, false, 'release_version' ), false, false );
		yield 'automatic with both false renders visible' => array( 'automatic', self::release_summary( false, false, 'tag' ), true, false );
		yield 'manual with immutable release omits warning' => array( 'manual', self::release_summary( true, true ), false, false );
		yield 'manual with unknown immutability omits warning' => array( 'manual', self::release_summary( null, null ), false, false );
		yield 'disabled with partial true/null omits warning' => array( 'disabled', self::release_summary( true, null ), false, false );
	}

	public function test_branch_packages_and_empty_warnings_never_render_immutability_notice(): void {
		$warning_payload = self::warning_payload();

		foreach ( array( 'automatic', 'manual', 'disabled' ) as $policy ) {
			$branch_html = $this->render_policy(
				$policy,
				array(
					'package_automation_source' => 'branch',
					'package_operation_layout'  => true,
					'edit_projection'           => array( 'release_not_immutable_warning' => $warning_payload ),
					'package_source'            => array( 'release_summary' => self::release_summary( false, false, 'latest_version', 'v3.1.0' ) ),
				)
			);
			self::assert_html(
				$branch_html,
				array(),
				array( 'data-ran-booster-release-not-immutable-warning', 'isn&#039;t immutable' ),
				'branch/' . $policy
			);

			$empty_release_html = $this->render_policy(
				$policy,
				array(
					'package_automation_source' => 'release_asset',
					'package_operation_layout'  => true,
					'edit_projection'           => array( 'release_not_immutable_warning' => null ),
				)
			);
			self::assert_html( $empty_release_html, array(), array( 'data-ran-booster-release-not-immutable-warning' ), 'empty/' . $policy );
		}
	}

	public function test_standalone_grid_layout_preserves_hidden_and_aria_describedby_without_heading(): void {
		$base = array(
			'package_automation_source' => 'release_asset',
			'package_field_layout'      => 'grid',
			'edit_projection'           => array( 'release_not_immutable_warning' => self::warning_payload( 'v2.0.0', true ) ),
		);

		self::assert_html(
			$this->render_policy( 'manual', $base ),
			array( 'data-ran-booster-release-not-immutable-warning hidden' ),
			array( 'aria-describedby=' )
		);
		self::assert_html(
			$this->render_policy( 'automatic', $base ),
			array( 'data-ran-booster-release-not-immutable-warning', 'aria-describedby="ran-booster-release-not-immutable-warning"' ),
			array( 'data-ran-booster-release-not-immutable-warning hidden' )
		);
	}

	public function test_create_form_immutability_warning_reflects_mutable_auto_update_setting_and_provider_link(): void {
		$docs_url      = PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL;
		$settings_link = 'page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates">Mutable release auto-update setting</a>';
		$base          = array(
			'package_operation_layout'     => true,
			'package_policy_source_toggle' => true,
		);

		self::assert_html(
			$this->render_policy( 'automatic', $base ),
			array(
				'data-ran-booster-create-release-not-immutable-warning',
				'data-ran-booster-allow-mutable-release-auto-updates="0"',
				'data-ran-booster-github-docs-url="' . $docs_url . '"',
				'data-ran-booster-mutable-settings-url="',
				'href="' . $docs_url . '" target="_blank" rel="noopener noreferrer">Immutable releases documentation',
				'(opens in a new tab)',
			)
		);

		self::assert_html(
			$this->render_policy( 'automatic', $base + array( 'allow_mutable_release_auto_updates' => true ) ),
			array( 'data-ran-booster-allow-mutable-release-auto-updates="1"' )
		);

		$bitbucket_base = $base + array(
			'provider_code'                      => 'bb',
			'allow_mutable_release_auto_updates' => false,
		);

		self::assert_html(
			$this->render_policy( 'automatic', $bitbucket_base + array( 'provider_options' => array( array( 'code' => 'bb' ) ) ) ),
			array( 'data-ran-booster-create-release-not-immutable-action', $settings_link ),
			array( $docs_url, 'data-ran-booster-github-docs-url', 'target="_blank"', '(opens in a new tab)' )
		);

		self::assert_html(
			$this->render_policy(
				'automatic',
				$bitbucket_base + array( 'provider_options' => array( array( 'code' => 'bb' ), array( 'code' => 'gh' ) ) )
			),
			array( $settings_link, 'data-ran-booster-github-docs-url="' . $docs_url . '"' ),
			array( 'target="_blank"' )
		);
	}

	/** @return array<string, mixed> */
	private static function release_summary( ?bool $publication_immutable, ?bool $provenance_verified, string $version_key = 'latest_version', string $version = 'v1.4.0' ): array {
		return array(
			$version_key            => $version,
			'publication_immutable' => $publication_immutable,
			'provenance_verified'   => $provenance_verified,
		);
	}

	/** @return array<string, mixed> */
	private static function warning_payload( string $version = 'v3.1.0', bool $provenance_verified = false ): array {
		$payload = PackageStatusProjection::release_not_immutable_warning( 'release_asset', 'automatic', false, $provenance_verified, $version );
		self::assertIsArray( $payload );

		return $payload;
	}

	/**
	 * @param list<string> $contains
	 * @param list<string> $omits
	 */
	private static function assert_html( string $html, array $contains = array(), array $omits = array(), string $message = '' ): void {
		foreach ( $contains as $needle ) {
			self::assertStringContainsString( $needle, $html, $message );
		}
		foreach ( $omits as $needle ) {
			self::assertStringNotContainsString( $needle, $html, $message );
		}
	}

	/** @param array<string, mixed> $overrides */
	private function render_policy( string $policy, array $overrides = array() ): string {
		$variables = array_merge(
			array(
				'deployment_policy'          => $policy,
				'provider_code'              => 'gh',
				'provider_webhook_available' => true,
			),
			$overrides
		);

		return ( static function () use ( $variables ): string {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Focused template fixture supplies the exact view variables.
			extract( $variables, EXTR_SKIP );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';

			return (string) ob_get_clean();
		} )();
	}
}
