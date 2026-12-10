<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;

final class PackageFieldsLocalisationTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
		$GLOBALS['ran_booster_package_view_translations']     = array(
			'ran-booster' => array(
				"Managed package type singular label\004Plugin" => 'Extension',
				"Managed package type singular label\004Theme" => 'Habillage',
				'%1$s repository'              => 'Dépôt %1$s',
				'Look up'                      => 'Rechercher',
				'owner/repo'                   => 'propriétaire/dépôt',
				'Git provider'                 => 'Fournisseur de dépôt',
				'Repository branch'            => 'Branche du dépôt',
				'main, development etc.'       => 'main, développement, etc.',
				'Leave empty to use the repository\'s default branch.' => 'Laissez vide pour utiliser la branche par défaut du fournisseur.',
				'Repository access'            => 'Accès au dépôt',
				'Default / public repository'  => 'Dépôt public par défaut',
				'Credential (for example, %s)' => 'Identifiant (par exemple, %s)',
				'an access token'              => 'un jeton d\'accès',
				' — Git provider unavailable'  => ' — Fournisseur indisponible',
			),
		);
	}

	#[DataProvider( 'layout_provider' )]
	public function test_fields_translate_core_copy_in_both_layouts_without_changing_provider_data( string $layout ): void {
		$package_view = 'grid' === $layout ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();

		$repository = $this->render(
			'repository.php',
			array(
				'layout'       => $layout,
				'package_view' => $package_view,
			) + array(
				'package_field_layout'      => $layout,
				'repository_value'          => 'group/example',
				'provider_browse_available' => true,
				'repository_read_only'      => false,
			)
		);
		$provider   = $this->render(
			'provider.php',
			array(
				'package_field_layout'       => $layout,
				'repository_read_only'       => false,
				'package_mutation_available' => true,
				'provider_code'              => 'provider-code',
				'provider_options'           => array(
					array(
						'code'                => 'provider-code',
						'label'               => 'Provider <owned>',
						'available'           => false,
						'deploy'              => false,
						'browse'              => true,
						'webhooks'            => false,
						'repository_url_base' => 'https://provider.test/',
					),
				),
			)
		);
		$branch     = $this->render(
			'branch.php',
			array(
				'package_field_layout' => $layout,
				'branch_read_only'     => false,
				'branch_value'         => 'main',
				'package_field_form'   => '',
			)
		);
		$credential = $this->render(
			'credential.php',
			array(
				'package_field_layout'   => $layout,
				'provider_code'          => 'provider-code',
				'selected_credential_id' => 'credential-id',
				'provider_options'       => array(
					array(
						'code'                => 'provider-code',
						'credential_profiles' => array(
							array(
								'id'         => 'credential-id',
								'label'      => 'Profile <owned>',
								'kind_label' => 'PAT <owned>',
								'detail'     => 'detail <owned>',
							),
						),
					),
				),
			)
		);

		self::assertStringContainsString( 'grid' === $layout ? 'Dépôt Extension' : 'Dépôt Habillage', $repository );
		self::assertStringContainsString( '>Rechercher</button>', $repository );
		self::assertStringContainsString( 'placeholder="propriétaire/dépôt"', $repository );
		self::assertStringContainsString( 'name="ran_booster[repository]"', $repository );
		self::assertStringContainsString( 'data-package-type="' . ( 'grid' === $layout ? 'plugin' : 'theme' ) . '"', $repository );
		self::assertStringContainsString( 'Fournisseur de dépôt', $provider );
		self::assertStringContainsString( 'Provider &lt;owned&gt; — Fournisseur indisponible', $provider );
		self::assertStringContainsString( 'value="provider-code"', $provider );
		self::assertStringContainsString( 'Branche du dépôt', $branch );
		self::assertStringContainsString( 'placeholder="main, développement, etc."', $branch );
		self::assertStringContainsString( 'name="ran_booster[branch]"', $branch );
		self::assertStringContainsString( 'Accès au dépôt', $credential );
		self::assertStringContainsString( 'Dépôt public par défaut', $credential );
		self::assertStringContainsString( 'Identifiant (par exemple, un jeton d&#039;accès)', $credential );
		self::assertStringNotContainsString( 'Private repos require a PAT with appropriate access.', $credential );
		self::assertStringContainsString( 'Profile &lt;owned&gt; — PAT &lt;owned&gt; · detail &lt;owned&gt;', $credential );
		self::assertStringContainsString( 'value="credential-id"', $credential );
	}

	public function test_credential_field_uses_provider_example_and_permission_hint(): void {
		$GLOBALS['ran_booster_package_view_translations'] = array();

		$github = $this->render(
			'credential.php',
			array(
				'package_field_layout' => 'grid',
				'provider_code'        => 'gh',
				'provider_options'     => array(
					array(
						'code'                       => 'gh',
						'credential_example'         => 'a personal access token',
						'credential_permission_hint' => 'Reads the repository. Needs Contents: read.',
						'credential_profiles'        => array(),
					),
				),
			)
		);
		self::assertStringContainsString( 'Credential (for example, a personal access token)', $github );
		self::assertStringContainsString( 'Reads the repository. Needs Contents: read.', $github );

		$bitbucket = $this->render(
			'credential.php',
			array(
				'package_field_layout' => 'grid',
				'provider_code'        => 'bb',
				'provider_options'     => array(
					array(
						'code'                       => 'bb',
						'credential_example'         => 'an access token',
						'credential_permission_hint' => 'Reads the repository. Needs Repositories: Read.',
						'credential_profiles'        => array(),
					),
				),
			)
		);
		self::assertStringContainsString( 'Credential (for example, an access token)', $bitbucket );
		self::assertStringContainsString( 'Reads the repository. Needs Repositories: Read.', $bitbucket );
	}

	public function test_deployment_policy_renders_non_immutable_warning_only_for_automatic_releases_with_not_immutable_verdict(): void {
		$GLOBALS['ran_booster_package_view_translations'] = array();

		$facts = array(
			'both false'          => array( false, false, true ),
			'publication false'   => array( false, true, true ),
			'provenance false'    => array( true, false, true ),
			'pub false prov null' => array( false, null, true ),
			'pub null prov false' => array( null, false, true ),
			'both true'           => array( true, true, false ),
			'both null'           => array( null, null, false ),
			'pub true prov null'  => array( true, null, false ),
			'pub null prov true'  => array( null, true, false ),
		);

		foreach ( $facts as $label => list( $publication_immutable, $provenance_verified, $expects_warning ) ) {
			$html = $this->render(
				'deployment-policy.php',
				array(
					'deployment_policy'             => 'automatic',
					'provider_code'                 => 'gh',
					'provider_webhook_available'    => true,
					'package_automation_source'     => 'release_asset',
					'package_operation_layout'      => true,
					'release_publication_immutable' => $publication_immutable,
					'release_provenance_verified'   => $provenance_verified,
					'release_version'               => 'v2.3.4',
				)
			);

			if ( $expects_warning ) {
				self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $html, $label );
				self::assertStringContainsString( 'Automatic won&#039;t install v2.3.4: the release isn&#039;t immutable.', $html, $label );
				self::assertStringContainsString( 'https://docs.github.com/en/code-security/supply-chain-security/understanding-your-software-supply-chain/immutable-releases', $html, $label );
				self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html, $label );
				self::assertStringContainsString( '(opens in a new tab)', $html, $label );
				self::assertStringContainsString( 'class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions', $html, $label );
			} else {
				self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning', $html, $label );
				self::assertStringNotContainsString( 'isn&#039;t immutable', $html, $label );
			}
		}

		// Manual, Disabled, and Branch packages never show the non-immutable warning even when facts are false.
		foreach ( array(
			array( 'release_asset', 'manual' ),
			array( 'release_asset', 'disabled' ),
			array( 'branch', 'automatic' ),
			array( 'branch', 'manual' ),
		) as list( $source, $policy ) ) {
			$html = $this->render(
				'deployment-policy.php',
				array(
					'deployment_policy'             => $policy,
					'provider_code'                 => 'gh',
					'provider_webhook_available'    => true,
					'package_automation_source'     => $source,
					'package_operation_layout'      => true,
					'release_publication_immutable' => false,
					'release_provenance_verified'   => false,
					'release_version'               => 'v2.3.4',
				)
			);

			self::assertStringNotContainsString( 'data-ran-booster-release-not-immutable-warning', $html, $source . '/' . $policy );
			self::assertStringNotContainsString( 'isn&#039;t immutable', $html, $source . '/' . $policy );
		}

		// Projected warning from PackageStatusProjection::edit() (as passed by edit.php) renders under the Updates select.
		$projected_html = $this->render(
			'deployment-policy.php',
			array(
				'deployment_policy'          => 'automatic',
				'provider_code'              => 'gh',
				'provider_webhook_available' => true,
				'package_automation_source'  => 'release_asset',
				'package_operation_layout'   => true,
				'edit_projection'            => array(
					'release_not_immutable_warning' => \RAN\Admin\PackageStatusProjection::release_not_immutable_warning(
						'release_asset',
						'automatic',
						false,
						false,
						'3.0.0'
					),
				),
			)
		);
		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $projected_html );
		self::assertStringContainsString( 'Automatic won&#039;t install 3.0.0: the release isn&#039;t immutable.', $projected_html );
	}

	public function test_deployment_policy_development_notice_moves_links_into_notice_actions_slot(): void {
		$GLOBALS['ran_booster_package_view_translations'] = array();

		$html = $this->render(
			'deployment-policy.php',
			array(
				'deployment_policy'                => 'automatic',
				'provider_code'                    => 'gh',
				'provider_webhook_available'       => true,
				'package_automation_source'        => 'branch',
				'package_operation_layout'         => true,
				'development_environment_detected' => true,
			)
		);

		self::assertMatchesRegularExpression(
			'/<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Making local edits\? Choose Disabled\.<\/div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>\s*Manual and Automatic can overwrite local changes when an update or reinstall runs\.\s*<\/p>\s*<\/div>\s*<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]*panel=push-to-deploy#ran-booster-webhook-secrets-heading">Push-to-Deploy setting<\/a>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]*tab=documentation#ran-booster-push-to-deploy">Docs<\/a>\s*<\/div>/s',
			$html
		);
		self::assertStringNotContainsString( '<br/><a', $html );
	}

	/** @return iterable<string, array{string}> */
	public static function layout_provider(): iterable {
		yield 'grid' => array( 'grid' );
		yield 'table' => array( 'table' );
	}

	/** @param array<string, mixed> $variables */
	private function render( string $name, array $variables ): string {
		return ( static function () use ( $name, $variables ): string {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Focused template fixture supplies the exact view variables.
			extract( $variables, EXTR_SKIP );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/fields/' . $name;

			return (string) ob_get_clean();
		} )();
	}
}
