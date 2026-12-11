<?php

declare(strict_types=1);

namespace RAN\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\PackageStatusProjection;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageSnapshotMatcher;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Theme;
use ReflectionMethod;
use ReflectionNamedType;
use TypeError;

require_once __DIR__ . '/Support/WpThemeStub.php';

/** Contract tests for explicit installed package identity, repository attachment, and fail-closed unknown privacy. */
final class PackageReadContractTest extends TestCase {

	public function test_package_interface_exposes_explicit_installed_and_repository_return_types(): void {
		$expected = array(
			'get_identifier'   => array( 'string', false ),
			'get_slug'         => array( 'string', false ),
			'get_subdirectory' => array( 'string', true ),
			'get_branch'       => array( 'string', true ),
			'is_private'       => array( 'bool', true ),
			'get_private'      => array( 'bool', true ),
			'find_repository'  => array( ManagedRepository::class, true ),
			'get_repository'   => array( ManagedRepository::class, false ),
		);

		foreach ( $expected as $method => list( $type_name, $allows_null ) ) {
			$return_type = ( new ReflectionMethod( Package::class, $method ) )->getReturnType();
			self::assertInstanceOf( ReflectionNamedType::class, $return_type, $method );
			self::assertSame( $type_name, $return_type->getName(), $method );
			self::assertSame( $allows_null, $return_type->allowsNull(), $method );
		}
	}

	public function test_installed_only_plugin_and_theme_expose_typed_identity_and_null_repository_state(): void {
		$cases = array(
			'folder plugin'      => array( $this->installed_plugin( 'example/example.php' ), 'example/example.php', 'example' ),
			'single-file plugin' => array( $this->installed_plugin( 'single.php' ), 'single.php', 'single' ),
			'theme'              => array( $this->installed_theme( 'example-theme' ), 'example-theme', 'example-theme' ),
		);

		foreach ( $cases as $label => list( $package, $identifier, $slug ) ) {
			self::assertSame( $identifier, $package->get_identifier(), $label );
			self::assertSame( $slug, $package->get_slug(), $label );
			self::assertNull( $package->get_subdirectory(), $label );
			self::assertFalse( $package->has_subdirectory(), $label );
			self::assertNull( $package->get_branch(), $label );
			self::assertNull( $package->is_private(), $label );
			self::assertNull( $package->get_private(), $label );
			self::assertNull( $package->get_provider_code(), $label );
			self::assertNull( $package->get_provider_repository_id(), $label );
			self::assertSame( '', $package->get_credential_id(), $label );
			self::assertNull( $package->find_repository(), $label );

			$package->set_subdirectory( 'packages/app/' );
			self::assertSame( 'packages/app', $package->get_subdirectory(), $label );
			self::assertTrue( $package->has_subdirectory(), $label );

			try {
				$package->get_repository();
				self::fail( 'Expected get_repository() to reject installed-only ' . $label );
			} catch ( TypeError $exception ) {
				self::assertNotSame( '', $exception->getMessage() );
			}
		}
	}

	public function test_managed_plugin_and_theme_preserve_repository_identity_privacy_and_adoption(): void {
		foreach ( array( false, true ) as $is_private ) {
			$credential = $is_private ? 'private-cred' : null;
			$repository = new ManagedRepository( 'gh', 'owner/example', 'repo-123', 'develop', $is_private, $credential );
			$token      = AdoptionIdentity::create( 'gh', 'repo-123' );

			foreach ( array(
				$this->installed_plugin( 'example/example.php' ),
				$this->installed_theme( 'example-theme' ),
			) as $package ) {
				$package->set_repository( $repository );
				$package->set_adoption_token( $token );
				$package->set_source( PackageSource::BRANCH, 4 );
				$package->set_subdirectory( 'packages/pkg' );

				self::assertSame( $repository, $package->find_repository() );
				self::assertSame( $repository, $package->get_repository() );
				self::assertSame( 'develop', $package->get_branch() );
				self::assertSame( $is_private, $package->is_private() );
				self::assertSame( $is_private, $package->get_private() );
				self::assertSame( 'gh', $package->get_provider_code() );
				self::assertSame( 'repo-123', $package->get_provider_repository_id() );
				self::assertSame( $credential ?? '', $package->get_credential_id() );
				self::assertSame( 'packages/pkg', $package->get_subdirectory() );
				self::assertSame( PackageSource::BRANCH, $package->get_source() );
				self::assertSame( 4, $package->get_source_revision() );
				self::assertSame( $token, AdoptionIdentity::of( $package ) );
			}
		}
	}

	public function test_snapshot_matcher_fails_closed_for_installed_only_and_unknown_privacy_packages(): void {
		$token     = AdoptionIdentity::create( 'gh', 'repo-42' );
		$operation = PackageOperation::from_input(
			'update-plugin',
			array(
				'file'                            => 'example/example.php',
				'repository'                      => 'owner/example',
				'expected_provider'               => 'gh',
				'expected_provider_repository_id' => 'repo-42',
				'expected_repository'             => 'owner/example',
				'expected_branch'                 => 'main',
				'expected_credential_id'          => '',
				'expected_subdirectory'           => '',
				'expected_private'                => '0',
				'expected_package_slug'           => 'example',
				'expected_deployment_policy'      => DeploymentPolicy::MANUAL->value,
				'expected_source'                 => PackageSource::BRANCH->value,
				'expected_adoption_token'         => $token,
				'expected_source_revision'        => '1',
			)
		);

		$managed_public = $this->installed_plugin( 'example/example.php' );
		$managed_public->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repo-42', 'main', false ) );
		$managed_public->set_adoption_token( $token );
		self::assertTrue( PackageSnapshotMatcher::matches_operation( $operation, $managed_public ) );

		$installed_only = $this->installed_plugin( 'example/example.php' );
		$installed_only->set_adoption_token( $token );
		self::assertFalse( PackageSnapshotMatcher::matches_operation( $operation, $installed_only ) );

		$unknown_privacy = $this->unknown_privacy_plugin( 'example/example.php', $token );
		self::assertFalse( PackageSnapshotMatcher::matches_operation( $operation, $unknown_privacy ) );
	}

	public function test_update_from_saved_package_rejects_installed_only_and_unknown_privacy_packages(): void {
		$token = AdoptionIdentity::create( 'gh', 'repo-42' );
		$edit  = PackageOperation::from_input(
			'edit-plugin',
			array(
				'file'                                => 'example/example.php',
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'provider_repository_id'              => 'repo-42',
				'provider_repository_identity_source' => 'resolved',
				'branch'                              => 'main',
				'private'                             => '0',
				'expected_provider'                   => 'gh',
				'expected_provider_repository_id'     => 'repo-42',
				'expected_repository'                 => 'owner/example',
				'expected_branch'                     => 'main',
				'expected_credential_id'              => '',
				'expected_subdirectory'               => '',
				'expected_private'                    => '0',
				'expected_package_slug'               => 'example',
				'expected_deployment_policy'          => DeploymentPolicy::MANUAL->value,
				'expected_source'                     => PackageSource::BRANCH->value,
				'expected_adoption_token'             => $token,
				'expected_source_revision'            => '1',
			)
		);

		$managed_public = $this->installed_plugin( 'example/example.php' );
		$managed_public->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repo-42', 'main', false ) );
		$managed_public->set_adoption_token( $token );
		$update = PackageOperation::update_from_saved_package( $edit, $managed_public );
		self::assertTrue( $update->has_expected_package() );
		self::assertFalse( $update->expected_package['private'] );

		$installed_only = $this->installed_plugin( 'example/example.php' );
		$installed_only->set_adoption_token( $token );

		$unknown_privacy = $this->unknown_privacy_plugin( 'example/example.php', $token );

		foreach ( array( $installed_only, $unknown_privacy ) as $package ) {
			try {
				PackageOperation::update_from_saved_package( $edit, $package );
				self::fail( 'Expected update_from_saved_package() to reject incomplete package state.' );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'The saved package cannot be reinstalled.', $exception->getMessage() );
			}
		}
	}

	public function test_resolve_unchanged_fails_closed_for_installed_only_and_unknown_privacy_packages(): void {
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry() );
		$request  = array(
			'provider'          => 'gh',
			'repository'        => 'owner/example',
			'branch'            => 'main',
			'subdirectory'      => '',
			'credential_id'     => '',
			'deployment_policy' => DeploymentPolicy::DISABLED->value,
		);

		$managed_public = $this->installed_plugin( 'example/example.php' );
		$managed_public->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repo-42', 'main', false ) );
		$resolved = $resolver->resolve_unchanged( $request, $managed_public );
		self::assertIsArray( $resolved );
		self::assertSame( '0', $resolved['private'] );

		$installed_only = $this->installed_plugin( 'example/example.php' );
		self::assertNull( $resolver->resolve_unchanged( $request, $installed_only ) );

		$unknown_privacy = $this->unknown_privacy_plugin( 'example/example.php', AdoptionIdentity::create( 'gh', 'repo-42' ) );
		self::assertNull( $resolver->resolve_unchanged( $request, $unknown_privacy ) );
	}

	public function test_readiness_and_requires_credential_fail_closed_for_unknown_privacy(): void {
		$installed_only  = $this->installed_plugin( 'example/example.php' );
		$unknown_privacy = $this->unknown_privacy_plugin( 'example/example.php', AdoptionIdentity::create( 'gh', 'repo-42' ) );
		$provider        = array(
			'available'             => true,
			'deploy'                => true,
			'webhooks'              => true,
			'default_credential_id' => '',
			'credential_profiles'   => array(),
		);

		foreach ( array( $installed_only, $unknown_privacy ) as $package ) {
			self::assertTrue( PackageStatusProjection::requires_credential( $package ) );
			$readiness = PackageStatusProjection::readiness( $package, $provider );
			self::assertFalse( $readiness['is_public'] );
			self::assertFalse( $readiness['is_private'] );
			self::assertTrue( $readiness['privacy_unknown'] );
			self::assertTrue( $readiness['requires_credential'] );
			self::assertFalse( $readiness['credential_available'] );
			self::assertSame( 'credential_unavailable', $readiness['blocking_reason'] );
		}
	}

	public function test_get_slug_rejects_empty_identifiers_and_nested_theme_stylesheets(): void {
		$cases = array(
			'empty plugin identifier' => $this->installed_plugin( '' ),
			'empty theme stylesheet'  => $this->installed_theme( '' ),
			'nested theme stylesheet' => $this->installed_theme( 'nested/theme' ),
		);

		foreach ( $cases as $label => $package ) {
			try {
				$package->get_slug();
				self::fail( 'Expected get_slug() to reject ' . $label );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'The package subdirectory must be a normalized relative path.', $exception->getMessage(), $label );
			}
		}
	}

	private function installed_plugin( string $file ): Plugin {
		return Plugin::from_wp_array( $file, $this->plugin_headers() );
	}

	private function installed_theme( string $stylesheet ): Theme {
		return Theme::from_wp_theme_object( new \WP_Theme( $stylesheet ) );
	}

	private function unknown_privacy_plugin( string $file, string $token ): Plugin {
		$plugin = ( new class() extends Plugin {
			public function is_private(): ?bool {
				return null;
			}
		} )::from_wp_array( $file, $this->plugin_headers() );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repo-42', 'main', false ) );
		$plugin->set_adoption_token( $token );

		return $plugin;
	}

	/** @return array{Name:string,PluginURI:string,Version:string,Description:string,Author:string,AuthorURI:string,TextDomain:string,DomainPath:string,Network:bool,Title:string,AuthorName:string} */
	private function plugin_headers(): array {
		return array(
			'Name'        => 'Example Plugin',
			'PluginURI'   => 'https://example.test/plugin',
			'Version'     => '1.0.0',
			'Description' => 'Example plugin.',
			'Author'      => 'Example',
			'AuthorURI'   => 'https://example.test',
			'TextDomain'  => 'example',
			'DomainPath'  => '',
			'Network'     => false,
			'Title'       => 'Example Plugin',
			'AuthorName'  => 'Example',
		);
	}
}
