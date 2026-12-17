<?php
/**
 * Tests unavailable-provider restore routing for GitHub, curated Extensions catalog providers, and third-party providers.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class UnavailableProviderRestoreRoutingTest extends TestCase {
	private const array GH_TAB     = array(
		'page' => 'ran-booster',
		'tab'  => 'gh',
	);
	private const array EXTENSIONS = array( 'page' => 'ran-booster-extensions' );

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_package_view_multisite'] = false;
		$GLOBALS['ran_booster_test_capabilities']      = array(
			'manage_options'         => true,
			'activate_plugins'       => true,
			'manage_network_plugins' => true,
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	/** @return array<string, array{string, string, array<string, string>}> */
	public static function restore_args_cases(): array {
		return array(
			'failed bundled github'     => array( 'bundled_failed', 'gh', self::GH_TAB ),
			'supersede failed github'   => array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, 'gh', self::GH_TAB ),
			'supersede conflict github' => array( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, 'gh', self::GH_TAB ),
			'unregistered github'       => array( 'empty', 'gh', self::EXTENSIONS ),
			'curated catalog bitbucket' => array( 'empty', 'bb', self::EXTENSIONS ),
			'third-party gitlab'        => array( 'empty', 'gl', array() ),
			'conflicted third-party gl' => array( 'conflicted_gl', 'gl', array() ),
			'third-party gitea'         => array( 'empty', 'gitea', array() ),
			'empty provider code'       => array( 'empty', '', array() ),
		);
	}

	/** @param array<string, string> $expected */
	#[DataProvider( 'restore_args_cases' )]
	public function test_provider_restore_args_and_existing_package_form_route_by_catalog_and_github_state( string $registry_mode, string $provider_code, array $expected ): void {
		$registry = 'bundled_failed' === $registry_mode
			? new ProviderRegistry( bundled_github_factory: static fn (): null => null )
			: new ProviderRegistry();
		if ( 'bundled_failed' === $registry_mode ) {
			$registry->seal();
		} elseif ( 'conflicted_gl' === $registry_mode ) {
			$registry = new ProviderRegistry( credential_store_factory: static fn (): null => null, bundled_github_factory: static fn (): null => null );
			$alpha    = require dirname( __DIR__ ) . '/fixtures/github-supersede/alpha/factory.php';
			$registry->register_with_credential_store( 'gl', $alpha['valid'] );
			$registry->register_with_credential_store( 'gl', require dirname( __DIR__ ) . '/fixtures/github-supersede/beta/factory.php' );
			$registry->seal();
		} elseif ( 'empty' !== $registry_mode ) {
			$registry = GitHubSupplierState::apply( $registry, $registry_mode, array( 'supplier-a', 'supplier-b' ) );
			$registry->seal();
		}

		$presenter = new ProviderSettingsPresenter(
			$registry,
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		);

		self::assertSame( $expected, $presenter->provider_restore_args( $provider_code ) );
		self::assertSame( $expected, $presenter->build_existing_package_form( $provider_code )['restore_args'] ?? null );
		if ( 'conflicted_gl' === $registry_mode ) {
			self::assertFalse( $presenter->overview_provider_facts()['gl']['admitted'] ?? true );
		}

		if ( 'bb' === $provider_code ) {
			$catalog_codes = array_filter( array_column( Booster::extension_declarations( false ), 'provider_code' ), 'is_string' );
			self::assertNotEmpty( $catalog_codes );
			foreach ( $catalog_codes as $catalog_code ) {
				self::assertSame( self::EXTENSIONS, $presenter->provider_restore_args( $catalog_code ) );
			}
		}
	}

	/** @return array<string, array{string, array<string, string>|null, bool, bool, bool, string, bool, bool}> */
	public static function projection_routing_cases(): array {
		return array(
			'3p empty, single, cap'       => array( 'gl', array(), false, true, true, 'https://example.test/wp-admin/plugins.php', true, false ),
			'3p omitted, single, cap'     => array( 'gl', null, false, true, true, 'https://example.test/wp-admin/plugins.php', true, false ),
			'3p empty, single, no cap'    => array( 'gl', array(), false, true, false, '', false, false ),
			'3p omitted, multi, cap'      => array( 'gl', null, true, true, true, 'https://example.test/wp-admin/network/plugins.php', true, false ),
			'3p empty, multi, no cap'     => array( 'gl', array(), true, true, false, '', false, false ),
			'3p conflict, single, cap'    => array( 'gl', array(), false, true, true, 'https://example.test/wp-admin/plugins.php', true, true ),
			'3p conflict, single, no cap' => array( 'gl', array(), false, true, false, '', false, true ),
			'3p conflict, multi, cap'     => array( 'gl', array(), true, true, true, 'https://example.test/wp-admin/network/plugins.php', true, true ),
			'3p conflict, multi, no cap'  => array( 'gl', array(), true, true, false, '', false, true ),
			'catalog, manage_options'     => array( 'bb', null, false, true, true, 'https://example.test/wp-admin/admin.php?page=ran-booster-extensions', true, false ),
			'catalog, no manage_option'   => array( 'bb', null, false, false, true, '', true, false ),
			'github explicit tab'         => array( 'gh', self::GH_TAB, false, true, true, 'https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh', true, false ),
			'github inferred tab'         => array( 'gh', null, false, true, true, 'https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh', true, false ),
		);
	}

	/** @param array<string, string>|null $restore_args */
	#[DataProvider( 'projection_routing_cases' )]
	public function test_list_and_edit_projections_route_unavailable_providers_without_sending_third_party_to_extensions(
		string $provider_code,
		?array $restore_args,
		bool $multisite,
		bool $can_manage_options,
		bool $can_manage_plugins,
		string $expected_href,
		bool $expected_list_html,
		bool $conflicted
	): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$GLOBALS['ran_booster_test_capabilities']      = array(
			'manage_options'         => $can_manage_options,
			'activate_plugins'       => $multisite ? true : $can_manage_plugins,
			'manage_network_plugins' => $can_manage_plugins,
		);

		$package = new Plugin();
		$package->set_repository( new ManagedRepository( $provider_code, 'owner/example', 'repo-1', 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$view     = PackagePagePresenter::plugin();
		$row      = PackageStatusProjection::list_row( $package, $view, null, null !== $restore_args ? array( $provider_code => $restore_args ) : array(), array(), array(), array(), false, false, false, null, null, array(), $can_manage_options, $conflicted );
		$settings = array(
			'default_provider' => $provider_code,
			'providers'        => array(
				array(
					'code'      => $provider_code,
					'label'     => $provider_code,
					'available' => false,
				),
			),
		) + ( null !== $restore_args ? array( 'restore_args' => $restore_args ) : array() );
		$edit     = PackageStatusProjection::edit( $package, $view, $settings, null, array(), false );
		$row_line = (string) $row['status_line'];

		self::assertSame( $expected_list_html, $row['status_line_html'] );
		if ( 'gl' === $provider_code ) {
			self::assertStringContainsString( $conflicted ? 'Deactivate one of the conflicting plugins' : 'Reinstall or reactivate', $row_line );
			self::assertStringNotContainsString( $conflicted ? 'Reinstall or reactivate' : 'Deactivate one of the conflicting plugins', $row_line );
		}
		foreach ( $conflicted ? array( $row_line ) : array( $row_line, (string) $edit['provider_unavailable_lead_html'] ) as $surface ) {
			if ( 'gl' === $provider_code ) {
				self::assertStringNotContainsString( 'page=ran-booster-extensions', $surface );
			}
			if ( '' !== $expected_href ) {
				self::assertStringContainsString( 'href="' . $expected_href . '"', $surface );
			} else {
				self::assertStringNotContainsString( '<a ', $surface );
				self::assertStringNotContainsString( 'plugins.php', $surface );
			}
		}
	}
}
