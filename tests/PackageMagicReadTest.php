<?php

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Theme;
use ReflectionClass;

final class PackageMagicReadTest extends TestCase {

	public function test_removal_identifier_bounds_follow_package_type(): void {
		foreach ( array( array( 'plugin', 195, true ), array( 'plugin', 255, true ), array( 'plugin', 256, false ), array( 'theme', 191, true ), array( 'theme', 192, false ) ) as $case ) {
			list( $type, $length, $accepted ) = $case;
			$identifier                       = 'plugin' === $type
				? ( 195 === $length ? str_repeat( 'A', 100 ) . '/' . str_repeat( 'b', 90 ) . '.php' : str_repeat( 'A', $length - 105 ) . '/' . str_repeat( 'b', 100 ) . '.php' )
				: str_repeat( 'a', $length );
			$input                            = array(
				'plugin' === $type ? 'file' : 'stylesheet' => $identifier,
				'confirm_package_removal'                  => '1',
				'expected_source_revision'                 => '1',
			);
			foreach ( array( 'unlink-', 'unlink-delete-' ) as $action ) {
				try {
					$operation = \RAN\PackageOperation::from_input( $action . $type, $input );
					self::assertTrue( $accepted );
					self::assertSame( $identifier, $operation->identifier );
				} catch ( \InvalidArgumentException ) {
					self::assertFalse( $accepted );
				}
			}
		}
	}

	public function test_unhydrated_optional_repository_getters_return_null_without_warnings(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Regression promotes unexpected unhydrated getter warnings to exceptions.
		set_error_handler(
			static function ( int $severity, string $message ): never {
				throw new \ErrorException( $message, 0, $severity );
			}
		);
		try {
			foreach ( array( Plugin::class, Theme::class ) as $class ) {
				$package = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
				self::assertNull( $package->get_branch() );
				self::assertNull( $package->get_provider_code() );
				self::assertNull( $package->get_provider_repository_id() );
				self::assertNull( $package->is_private() );
				self::assertNull( $package->get_private() );
				self::assertSame( '', $package->get_credential_id() );
			}
		} finally {
			restore_error_handler();
		}
	}

	public function test_unhydrated_required_repository_getter_retains_type_error(): void {
		foreach ( array( Plugin::class, Theme::class ) as $class ) {
			$package = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
			try {
				$package->get_repository();
				self::fail( 'A required repository must reject an unhydrated package.' );
			} catch ( \TypeError $exception ) {
				self::assertNotSame( '', $exception->getMessage() );
			}
		}
	}

	public function test_plugin_factory_accepts_owned_named_arguments_with_unchanged_headers(): void {
		$headers = array(
			'Name'        => 'Example plugin',
			'PluginURI'   => 'https://example.org/plugin',
			'Version'     => '2.3.4',
			'Description' => 'Example description',
			'Author'      => 'Example author',
			'AuthorURI'   => 'https://example.org/author',
			'TextDomain'  => 'example-plugin',
			'DomainPath'  => '/languages',
			'Network'     => true,
			'Title'       => 'Example title',
			'AuthorName'  => 'Example author name',
		);
		$named   = Plugin::from_wp_array( file: 'example/example.php', plugin_data: $headers );
		self::assertEquals( Plugin::from_wp_array( 'example/example.php', $headers ), $named );
		self::assertSame( 'example/example.php', $named->get_identifier() );
		self::assertSame( 'Example plugin', $named->get_display_name() );
		self::assertSame( '2.3.4', $named->get_version() );
	}

	public function test_packages_expose_explicit_typed_getters_without_magic_dispatch(): void {
		$reflection = new ReflectionClass( AbstractPackage::class );
		self::assertFalse( $reflection->hasMethod( '__get' ) );
		self::assertFalse( $reflection->hasMethod( '__toString' ) );

		$repository = new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'release', true, 'credential-one' );
		$packages   = array(
			'example/example.php' => Plugin::from_wp_array(
				'example/example.php',
				array(
					'Name'    => ' Example package ',
					'Version' => '2.0.0',
				)
			),
			'example-theme'       => new class() extends Theme {
				public function __construct() {
					$this->stylesheet = 'example-theme';
					$this->name       = ' Example package ';
					$this->version    = '2.0.0';
				}
			},
		);

		foreach ( $packages as $identifier => $package ) {
			$package->set_repository( $repository );
			$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
			$package->set_source( PackageSource::RELEASE_ASSET, 7 );
			$package->set_subdirectory( 'packages/installation' );

			self::assertSame( $identifier, $package->get_identifier() );
			self::assertSame( 'Example package', $package->get_display_name() );
			self::assertSame( '2.0.0', $package->get_version() );
			self::assertSame( $package instanceof Plugin ? 'example' : 'example-theme', $package->get_slug() );
			self::assertSame( 'packages/installation', $package->get_subdirectory() );
			self::assertSame( DeploymentPolicy::AUTOMATIC, $package->get_deployment_policy() );
			self::assertSame( PackageSource::RELEASE_ASSET, $package->get_source() );
			self::assertSame( 7, $package->get_source_revision() );
			self::assertSame( $repository, $package->get_repository() );
			self::assertSame( 'release', $package->get_branch() );
			self::assertSame( 'credential-one', $package->get_credential_id() );
			self::assertSame( 'gh', $package->get_provider_code() );
			self::assertSame( 'repository-id', $package->get_provider_repository_id() );
			self::assertTrue( $package->is_private() );
			self::assertTrue( $package->get_private() );
		}
	}
}
