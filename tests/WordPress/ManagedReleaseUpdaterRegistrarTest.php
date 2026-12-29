<?php
/**
 * Unit tests for ManagedReleaseUpdaterRegistrar Protocol 16 argument forwarding and descriptor admission.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\PackageArtifactLimit;
use RAN\Tests\Support\RecordingReleaseUpdaterRuntime;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;

/** Proves the current release-updater registrar argument contract. */
final class ManagedReleaseUpdaterRegistrarTest extends TestCase {

	#[TestWith( array( PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES ), 'default limit' )]
	#[TestWith( array( 1048576 ), 'custom limit' )]
	public function test_plugin_native_target_uses_eight_argument_updater_contract( int $limit ): void {
		$runtime = new RecordingReleaseUpdaterRuntime();
		( new ManagedReleaseUpdaterRegistrar( $runtime ) )->plugin( '/wordpress/wp-content/plugins/example/example.php', 'owner/example', '42', 'github', 'stable', 'manual', null, $limit );
		self::assertSame( array( 'plugin', array( '/wordpress/wp-content/plugins/example/example.php', 'owner/example', '42', 'github', 'stable', 'manual', null, $limit ) ), array( $runtime->method, $runtime->arguments ) );
	}

	public function test_theme_and_releases_forward_typed_protocol_sixteen_arguments_with_sensitive_credentials(): void {
		$runtime   = new RecordingReleaseUpdaterRuntime();
		$registrar = new ManagedReleaseUpdaterRegistrar( $runtime );

		$registrar->theme( '/wordpress/wp-content/themes/example/style.css', 'owner/example', '42', 'github' );
		self::assertSame( array( 'theme', array( '/wordpress/wp-content/themes/example/style.css', 'owner/example', '42', 'github', 'stable', 'manual', null, PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES ) ), array( $runtime->method, $runtime->arguments ) );

		$credentials = static fn (): ?array => null;
		$registrar->releases( 'plugin', 'owner/example', '42', 'github', 'prerelease', $credentials, 2097152 );
		self::assertSame( array( 'releases', array( 'plugin', 'owner/example', '42', 'github', 'prerelease', $credentials, 2097152 ) ), array( $runtime->method, $runtime->arguments ) );

		foreach ( array(
			'plugin'   => 6,
			'theme'    => 6,
			'releases' => 5,
		) as $method => $index ) {
			$parameter = ( new \ReflectionMethod( ManagedReleaseUpdaterRegistrar::class, $method ) )->getParameters()[ $index ];
			self::assertSame( 'credentials', $parameter->getName() );
			self::assertNotSame( array(), $parameter->getAttributes( \SensitiveParameter::class ) );
		}
	}

	public function test_descriptor_admission_fails_closed_or_wraps_compatible_clone(): void {
		self::assertNull( ( new ManagedReleaseUpdaterRegistrar( new RecordingReleaseUpdaterRuntime() ) )->with_descriptor_admission( static fn (): bool => true ) );

		$runtime  = new class() {
			public mixed $admission = null;
			public function with_descriptor_admission( callable $admission ): object {
				$this->admission = $admission;
				return new class() {};
			}
		};
		$admitted = ( new ManagedReleaseUpdaterRegistrar( $runtime ) )->with_descriptor_admission( static fn (): bool => true );
		self::assertInstanceOf( ManagedReleaseUpdaterRegistrar::class, $admitted );
		self::assertIsCallable( $runtime->admission );
	}
}
