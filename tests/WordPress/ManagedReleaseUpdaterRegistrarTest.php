<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\TestCase;
use RAN\PackageArtifactLimit;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\Tests\Support\RecordingReleaseUpdaterRuntime;

/** Proves the current release-updater registrar argument contract. */
final class ManagedReleaseUpdaterRegistrarTest extends TestCase {
	public function test_default_native_target_limit_uses_eight_argument_updater_contract(): void {
		$runtime   = new RecordingReleaseUpdaterRuntime();
		$registrar = new ManagedReleaseUpdaterRegistrar( $runtime );

		$registrar->plugin(
			'/wordpress/wp-content/plugins/example/example.php',
			'owner/example',
			'42',
			'github',
			'stable',
			'manual',
			null,
			PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES
		);

		self::assertSame( 'plugin', $runtime->method );
		self::assertSame(
			array(
				'/wordpress/wp-content/plugins/example/example.php',
				'owner/example',
				'42',
				'github',
				'stable',
				'manual',
				null,
				PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES,
			),
			$runtime->arguments
		);
	}

	public function test_non_default_native_target_limit_uses_eight_argument_updater_contract(): void {
		$runtime   = new RecordingReleaseUpdaterRuntime();
		$registrar = new ManagedReleaseUpdaterRegistrar( $runtime );

		$registrar->plugin(
			'/wordpress/wp-content/plugins/example/example.php',
			'owner/example',
			'42',
			'github',
			'stable',
			'manual',
			null,
			1048576
		);

		self::assertCount( 8, $runtime->arguments );
		self::assertSame( 1048576, $runtime->arguments[7] );
	}

	public function test_theme_and_releases_forward_typed_protocol_sixteen_arguments_with_sensitive_credentials(): void {
		$runtime   = new RecordingReleaseUpdaterRuntime();
		$registrar = new ManagedReleaseUpdaterRegistrar( $runtime );

		$registrar->theme( '/wordpress/wp-content/themes/example/style.css', 'owner/example', '42', 'github' );
		self::assertSame( 'theme', $runtime->method );
		self::assertSame(
			array(
				'/wordpress/wp-content/themes/example/style.css',
				'owner/example',
				'42',
				'github',
				'stable',
				'manual',
				null,
				PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES,
			),
			$runtime->arguments
		);

		$credentials = static fn (): ?array => null;
		$registrar->releases( 'plugin', 'owner/example', '42', 'github', 'prerelease', $credentials, 2097152 );
		self::assertSame( 'releases', $runtime->method );
		self::assertSame(
			array( 'plugin', 'owner/example', '42', 'github', 'prerelease', $credentials, 2097152 ),
			$runtime->arguments
		);

		$sensitive_positions = array(
			'plugin'   => 6,
			'theme'    => 6,
			'releases' => 5,
		);
		foreach ( $sensitive_positions as $method => $index ) {
			$parameter = ( new \ReflectionMethod( ManagedReleaseUpdaterRegistrar::class, $method ) )->getParameters()[ $index ];
			self::assertSame( 'credentials', $parameter->getName() );
			self::assertNotSame( array(), $parameter->getAttributes( \SensitiveParameter::class ) );
		}
	}

	public function test_descriptor_admission_fails_closed_on_an_incompatible_runtime(): void {
		$registrar = new ManagedReleaseUpdaterRegistrar( new RecordingReleaseUpdaterRuntime() );

		self::assertNull( $registrar->with_descriptor_admission( static fn (): bool => true ) );
	}

	public function test_descriptor_admission_wraps_the_protocol_seven_clone(): void {
		$runtime = new class() {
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
