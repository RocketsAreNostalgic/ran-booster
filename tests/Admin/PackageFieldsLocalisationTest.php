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
