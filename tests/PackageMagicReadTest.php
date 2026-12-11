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
use RuntimeException;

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
		self::assertSame( '2.3.4', $named->get_version() );
	}

	public function test_existing_getter_property_reads_retain_their_values_and_case_insensitivity(): void {
		foreach ( array(
			Plugin::class => 'example/example.php',
			Theme::class  => 'example-theme',
		) as $class => $identifier ) {
			$reflection = new ReflectionClass( $class );
			$package    = $reflection->newInstanceWithoutConstructor();
			$reflection->getProperty( Plugin::class === $class ? 'file' : 'stylesheet' )->setValue( $package, $identifier );
			$reflection->getProperty( 'name' )->setValue( $package, ' Example package ' );
			$reflection->getProperty( 'version' )->setValue( $package, '2.0.0' );
			$repository = new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'release', true, 'credential-one' );
			$package->set_repository( $repository );
			$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
			$package->set_source( PackageSource::RELEASE_ASSET, 7 );
			$package->set_deployment_ref( 'v2.0.0' );
			$package->set_subdirectory( 'packages/installation' );
			$expected = array(
				'identifier'           => $identifier,
				'displayName'          => 'Example package',
				'version'              => '2.0.0',
				'slug'                 => Plugin::class === $class ? 'example' : 'example-theme',
				'subdirectory'         => 'packages/installation',
				'deploymentPolicy'     => DeploymentPolicy::AUTOMATIC,
				'source'               => PackageSource::RELEASE_ASSET,
				'sourceRevision'       => 7,
				'repository'           => $repository,
				'branch'               => 'release',
				'deploymentRef'        => 'v2.0.0',
				'credentialId'         => 'credential-one',
				'providerCode'         => 'gh',
				'providerRepositoryId' => 'repository-id',
				'private'              => true,
			);
			foreach ( $expected as $property => $value ) {
				foreach ( array( $property, ucfirst( $property ), strtoupper( $property ), strtolower( $property ) ) as $case ) {
					// @phpstan-ignore property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.protected, property.protected, property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
					self::assertSame( $value, $package->$case, $class . '::$' . $case );
				}
				$snake = strtolower( (string) preg_replace( '/(?<!^)[A-Z]/', '_$0', $property ) );
				self::assertNull( $package->{'_' . $snake} );
				if ( $snake !== $property ) {
					// @phpstan-ignore property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound, property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
					self::assertNull( $package->{'_' . $property} );
					if ( in_array( $snake, array( 'deployment_policy', 'source_revision', 'deployment_ref' ), true ) ) {
						// @phpstan-ignore property.protected, property.protected, property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
						self::assertSame( $value, $package->$snake );
					} else {
						self::assertNull( $package->$snake );
					}
				}
			}
			// @phpstan-ignore property.notFound (The removed transient installation field must behave like an unmapped magic property.)
			self::assertNull( $package->installation_slug );
			// @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
			self::assertNull( $package->_installation_slug );
			self::assertSame( $identifier, (string) $package );
			// @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
			self::assertNull( $package->unknown );
			// @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
			self::assertNull( $package->{''} );
		}
	}

	public function test_renamed_plugin_header_backing_fields_use_exact_snake_case_fallbacks(): void {
		$reflection = new ReflectionClass( Plugin::class );
		$package    = $reflection->newInstanceWithoutConstructor();
		foreach ( array( 'plugin_uri', 'author_uri', 'text_domain', 'domain_path', 'author_name' ) as $field ) {
			$value = 'header-' . $field;
			$reflection->getProperty( $field )->setValue( $package, $value );
			// @phpstan-ignore property.protected, property.protected, property.protected, property.protected, property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
			self::assertSame( $value, $package->$field );
			$old_field = lcfirst( str_replace( ' ', '', ucwords( str_replace( '_', ' ', $field ) ) ) );
			self::assertNull( $package->$old_field );
			// @phpstan-ignore property.notFound, property.notFound, property.notFound, property.notFound, property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
			self::assertNull( $package->{strtoupper( $field )} );
		}
	}

	public function test_renamed_theme_header_backing_fields_use_exact_snake_case_fallbacks(): void {
		$reflection = new ReflectionClass( Theme::class );
		$package    = $reflection->newInstanceWithoutConstructor();
		foreach ( array( 'theme_uri', 'author_uri', 'text_domain', 'domain_path' ) as $field ) {
			$value = 'header-' . $field;
			$reflection->getProperty( $field )->setValue( $package, $value );
			// @phpstan-ignore property.protected, property.protected, property.protected, property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
			self::assertSame( $value, $package->$field );
			$old_field = lcfirst( str_replace( ' ', '', ucwords( str_replace( '_', ' ', $field ) ) ) );
			self::assertNull( $package->$old_field );
			// @phpstan-ignore property.notFound, property.notFound, property.notFound, property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
			self::assertNull( $package->{strtoupper( $field )} );
		}
	}

	public function test_overrides_and_unmapped_property_fallback_keep_their_precedence(): void {
		$package = new class() extends AbstractPackage {
			/** @var string */
			protected $version = 'raw-version';
			/** @var string */
			protected $raw = 'raw-value';
			/** @var null */
			protected $absent = null;
			/** @var string */
			protected $custom = 'raw-custom';
			/** @var string */
			protected $_identifier = 'raw-underscore-identifier'; // phpcs:ignore PSR2.Classes.PropertyDeclaration.Underscore -- Fixture proves existing underscore field fallback after getter migration.

			public function get_identifier(): string {
				return 'override-id';
			}

			public function get_version(): string {
				return 'getter-version';
			}

			// Intentional legacy spelling: this fixture proves existing magic getter fallback precedence.
			// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Intentional legacy getter fixture proves existing magic fallback precedence.
			public function getCustom(): string {
				return 'legacy-custom';
			}

			public function get_custom(): string {
				return 'underscore-custom';
			}
		};

		// @phpstan-ignore property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertSame( 'getter-version', $package->version );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Intentional case-variant probe of the magic getter contract.
		self::assertSame( 'getter-version', $package->VERSION ); // @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		// @phpstan-ignore property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertSame( 'raw-value', $package->raw );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Intentional case-variant probe of the magic getter contract.
		self::assertNull( $package->RAW ); // @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		// @phpstan-ignore property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertNull( $package->absent );
		// @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertNull( $package->unknown );
		// @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertNull( $package->{''} );
		// @phpstan-ignore property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertSame( 'legacy-custom', $package->custom );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Intentional case-variant probe of the magic getter contract.
		self::assertSame( 'legacy-custom', $package->CUSTOM ); // @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		// @phpstan-ignore property.notFound (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertSame( 'underscore-custom', $package->_custom );
		// @phpstan-ignore property.protected (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		self::assertSame( 'raw-underscore-identifier', $package->_identifier );
		self::assertSame( 'override-id', (string) $package );
	}

	public function test_getter_failure_propagates_without_exposing_the_backing_field(): void {
		$package = new class() extends AbstractPackage {
			/** @var string */
			protected $version = 'private-backing-value';

			public function get_identifier(): string {
				return 'throwing-id';
			}

			public function get_version(): string {
				throw new RuntimeException( 'getter failure' );
			}
		};

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'getter failure' );
		// @phpstan-ignore property.protected, expr.resultUnused (Exercise actual PHP magic dispatch for inaccessible and unmapped names without replacing property access with a direct method call.)
		$package->version;
	}
}
