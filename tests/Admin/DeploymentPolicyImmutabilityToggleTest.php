<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageStatusProjection;

final class DeploymentPolicyImmutabilityToggleTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
		$GLOBALS['ran_booster_package_view_translations']     = array();
	}

	public function test_release_not_immutable_warning_initial_visibility_and_aria_describedby_by_policy(): void {
		$warning_payload = PackageStatusProjection::release_not_immutable_warning(
			'release_asset',
			'automatic',
			false,
			false,
			'v3.1.0'
		);
		self::assertIsArray( $warning_payload );

		$automatic_html = $this->render(
			array(
				'deployment_policy'          => 'automatic',
				'provider_code'              => 'gh',
				'provider_webhook_available' => true,
				'package_automation_source'  => 'release_asset',
				'package_operation_layout'   => true,
				'package_policy_labelled_by' => 'ran-booster-package-operation-heading',
				'edit_projection'            => array(
					'release_not_immutable_warning' => $warning_payload,
				),
			)
		);

		self::assertStringContainsString( 'id="ran-booster-release-not-immutable-warning"', $automatic_html );
		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $automatic_html );
		self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning hidden', $automatic_html );
		self::assertStringContainsString( 'Automatic won&#039;t install v3.1.0: the release isn&#039;t immutable.', $automatic_html );
		self::assertStringContainsString(
			'aria-describedby="ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning"',
			$automatic_html
		);

		foreach ( array( 'manual', 'disabled' ) as $policy ) {
			$hidden_html = $this->render(
				array(
					'deployment_policy'          => $policy,
					'provider_code'              => 'gh',
					'provider_webhook_available' => true,
					'package_automation_source'  => 'release_asset',
					'package_operation_layout'   => true,
					'package_policy_labelled_by' => 'ran-booster-package-operation-heading',
					'edit_projection'            => array(
						'release_not_immutable_warning' => $warning_payload,
					),
				)
			);

			self::assertStringContainsString( 'id="ran-booster-release-not-immutable-warning"', $hidden_html, $policy );
			self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning hidden', $hidden_html, $policy );
			self::assertStringContainsString( 'Automatic won&#039;t install v3.1.0: the release isn&#039;t immutable.', $hidden_html, $policy );
			self::assertStringContainsString(
				'aria-describedby="ran-booster-deployment-policy-description"',
				$hidden_html,
				$policy
			);
			self::assertStringNotContainsString(
				'ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning',
				$hidden_html,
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
		$html = $this->render(
			array(
				'deployment_policy'          => $policy,
				'provider_code'              => 'gh',
				'provider_webhook_available' => true,
				'package_automation_source'  => 'release_asset',
				'package_operation_layout'   => true,
				'package_policy_labelled_by' => 'ran-booster-package-operation-heading',
				'edit_projection'            => array(
					'release_not_immutable_warning' => null,
				),
				'package_source'             => array(
					'release_summary' => $release_summary,
				),
			)
		);

		if ( ! $expects_warning ) {
			self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning', $html );
			self::assertStringNotContainsString( 'isn&#039;t immutable', $html );
			self::assertStringContainsString( 'aria-describedby="ran-booster-deployment-policy-description"', $html );
			return;
		}

		if ( $expects_hidden ) {
			self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning hidden', $html );
			self::assertStringContainsString( 'aria-describedby="ran-booster-deployment-policy-description"', $html );
		} else {
			self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $html );
			self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning hidden', $html );
			self::assertStringContainsString(
				'aria-describedby="ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning"',
				$html
			);
		}
		$expected_message = true === ( $release_summary['publication_immutable'] ?? null )
			&& false === ( $release_summary['provenance_verified'] ?? null )
			? 'Automatic won&#039;t install v1.4.0: the release provenance isn&#039;t verified.'
			: 'Automatic won&#039;t install v1.4.0: the release isn&#039;t immutable.';
		self::assertStringContainsString( $expected_message, $html );
	}

	/** @return iterable<string, array{string, array<string, mixed>, bool, bool}> */
	public static function release_summary_facts_provider(): iterable {
		yield 'manual with publication_immutable false renders hidden' => array(
			'manual',
			array(
				'latest_version'        => 'v1.4.0',
				'publication_immutable' => false,
				'provenance_verified'   => true,
			),
			true,
			true,
		);
		yield 'disabled with provenance_verified false renders hidden' => array(
			'disabled',
			array(
				'release_version'       => 'v1.4.0',
				'publication_immutable' => true,
				'provenance_verified'   => false,
			),
			true,
			true,
		);
		yield 'automatic with both false renders visible' => array(
			'automatic',
			array(
				'tag'                   => 'v1.4.0',
				'publication_immutable' => false,
				'provenance_verified'   => false,
			),
			true,
			false,
		);
		yield 'manual with immutable release omits warning' => array(
			'manual',
			array(
				'latest_version'        => 'v1.4.0',
				'publication_immutable' => true,
				'provenance_verified'   => true,
			),
			false,
			false,
		);
		yield 'manual with unknown immutability omits warning' => array(
			'manual',
			array(
				'latest_version'        => 'v1.4.0',
				'publication_immutable' => null,
				'provenance_verified'   => null,
			),
			false,
			false,
		);
		yield 'disabled with partial true/null omits warning' => array(
			'disabled',
			array(
				'latest_version'        => 'v1.4.0',
				'publication_immutable' => true,
				'provenance_verified'   => null,
			),
			false,
			false,
		);
	}

	public function test_branch_packages_and_empty_warnings_never_render_immutability_notice(): void {
		$warning_payload = PackageStatusProjection::release_not_immutable_warning(
			'release_asset',
			'automatic',
			false,
			false,
			'v3.1.0'
		);
		self::assertIsArray( $warning_payload );

		foreach ( array( 'automatic', 'manual', 'disabled' ) as $policy ) {
			$branch_html = $this->render(
				array(
					'deployment_policy'          => $policy,
					'provider_code'              => 'gh',
					'provider_webhook_available' => true,
					'package_automation_source'  => 'branch',
					'package_operation_layout'   => true,
					'edit_projection'            => array(
						'release_not_immutable_warning' => $warning_payload,
					),
					'package_source'             => array(
						'release_summary' => array(
							'latest_version'        => 'v3.1.0',
							'publication_immutable' => false,
							'provenance_verified'   => false,
						),
					),
				)
			);

			self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning', $branch_html, 'branch/' . $policy );
			self::assertStringNotContainsString( 'isn&#039;t immutable', $branch_html, 'branch/' . $policy );

			$empty_release_html = $this->render(
				array(
					'deployment_policy'          => $policy,
					'provider_code'              => 'gh',
					'provider_webhook_available' => true,
					'package_automation_source'  => 'release_asset',
					'package_operation_layout'   => true,
					'edit_projection'            => array(
						'release_not_immutable_warning' => null,
					),
				)
			);

			self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning', $empty_release_html, 'empty/' . $policy );
		}
	}

	public function test_standalone_grid_layout_preserves_hidden_and_aria_describedby_without_heading(): void {
		$warning_payload = PackageStatusProjection::release_not_immutable_warning(
			'release_asset',
			'automatic',
			false,
			true,
			'v2.0.0'
		);
		self::assertIsArray( $warning_payload );

		$manual_html    = $this->render(
			array(
				'deployment_policy'          => 'manual',
				'provider_code'              => 'gh',
				'provider_webhook_available' => true,
				'package_automation_source'  => 'release_asset',
				'package_field_layout'       => 'grid',
				'edit_projection'            => array(
					'release_not_immutable_warning' => $warning_payload,
				),
			)
		);
		$automatic_html = $this->render(
			array(
				'deployment_policy'          => 'automatic',
				'provider_code'              => 'gh',
				'provider_webhook_available' => true,
				'package_automation_source'  => 'release_asset',
				'package_field_layout'       => 'grid',
				'edit_projection'            => array(
					'release_not_immutable_warning' => $warning_payload,
				),
			)
		);

		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning hidden', $manual_html );
		self::assertStringNotContainsString( 'aria-describedby=', $manual_html );
		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $automatic_html );
		self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning hidden', $automatic_html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-release-not-immutable-warning"', $automatic_html );
	}

	public function test_create_form_immutability_warning_reflects_mutable_auto_update_setting_and_provider_link(): void {
		$github_off = $this->render(
			array(
				'deployment_policy'            => 'automatic',
				'provider_code'                => 'gh',
				'provider_webhook_available'   => true,
				'package_operation_layout'     => true,
				'package_policy_source_toggle' => true,
			)
		);
		self::assertStringContainsString( 'data-ran-booster-create-release-not-immutable-warning', $github_off );
		self::assertStringContainsString( 'data-ran-booster-allow-mutable-release-auto-updates="0"', $github_off );
		self::assertStringContainsString( 'data-ran-booster-github-docs-url="' . PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL . '"', $github_off );
		self::assertStringContainsString( 'data-ran-booster-mutable-settings-url="', $github_off );
		self::assertStringContainsString( 'href="' . PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL . '" target="_blank" rel="noopener noreferrer">Immutable releases documentation', $github_off );
		self::assertStringContainsString( '(opens in a new tab)', $github_off );

		$github_on = $this->render(
			array(
				'deployment_policy'                  => 'automatic',
				'provider_code'                      => 'gh',
				'provider_webhook_available'         => true,
				'package_operation_layout'           => true,
				'package_policy_source_toggle'       => true,
				'allow_mutable_release_auto_updates' => true,
			)
		);
		self::assertStringContainsString( 'data-ran-booster-allow-mutable-release-auto-updates="1"', $github_on );

		$bitbucket_only = $this->render(
			array(
				'deployment_policy'                  => 'automatic',
				'provider_code'                      => 'bb',
				'provider_webhook_available'         => true,
				'package_operation_layout'           => true,
				'package_policy_source_toggle'       => true,
				'allow_mutable_release_auto_updates' => false,
				'provider_options'                   => array(
					array( 'code' => 'bb' ),
				),
			)
		);
		self::assertStringContainsString( 'data-ran-booster-create-release-not-immutable-action', $bitbucket_only );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates">Mutable release auto-update setting</a>', $bitbucket_only );
		self::assertStringNotContainsString( PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL, $bitbucket_only );
		self::assertStringNotContainsString( 'data-ran-booster-github-docs-url', $bitbucket_only );
		self::assertStringNotContainsString( 'target="_blank"', $bitbucket_only );
		self::assertStringNotContainsString( '(opens in a new tab)', $bitbucket_only );

		$bitbucket_with_github_available = $this->render(
			array(
				'deployment_policy'                  => 'automatic',
				'provider_code'                      => 'bb',
				'provider_webhook_available'         => true,
				'package_operation_layout'           => true,
				'package_policy_source_toggle'       => true,
				'allow_mutable_release_auto_updates' => false,
				'provider_options'                   => array(
					array( 'code' => 'bb' ),
					array( 'code' => 'gh' ),
				),
			)
		);
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates">Mutable release auto-update setting</a>', $bitbucket_with_github_available );
		self::assertStringContainsString( 'data-ran-booster-github-docs-url="' . PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL . '"', $bitbucket_with_github_available );
		self::assertStringNotContainsString( 'target="_blank"', $bitbucket_with_github_available );
	}

	/** @param array<string, mixed> $variables */
	private function render( array $variables ): string {
		return ( static function () use ( $variables ): string {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Focused template fixture supplies the exact view variables.
			extract( $variables, EXTR_SKIP );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';

			return (string) ob_get_clean();
		} )();
	}
}
