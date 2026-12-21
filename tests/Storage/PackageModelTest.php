<?php

declare(strict_types=1);

namespace RAN\Tests\Storage;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Storage\PackageModel;
use RAN\Tests\RANBoosterTestCase;

#[CoversClass( PackageModel::class )]
final class PackageModelTest extends RANBoosterTestCase {

	/** @return array<string, array{string}> */
	public static function valid_branch_provider(): array {
		return array(
			'standard branch'           => array( 'main' ),
			'percent octet preserved'   => array( 'feature/100%20coverage' ),
			'percent encoded literal'   => array( 'fix/50%25-discount' ),
			'angle brackets preserved'  => array( 'release/<v2>' ),
			'unclosed angle bracket'    => array( 'feature/a<b' ),
			'exact 255 byte length cap' => array( str_repeat( 'a', 255 ) ),
		);
	}

	#[DataProvider( 'valid_branch_provider' )]
	public function test_branch_preserves_valid_git_characters_and_length_bound( string $branch ): void {
		$model = new PackageModel( array( 'branch' => $branch ) );

		self::assertSame( $branch, $model->branch );
	}

	/** @return array<string, array{mixed}> */
	public static function invalid_branch_provider(): array {
		return array(
			'empty string'       => array( '' ),
			'leading space'      => array( ' main' ),
			'trailing space'     => array( 'main ' ),
			'newline control'    => array( "main\n" ),
			'null byte'          => array( "main\0" ),
			'invalid utf-8'      => array( "main\xFF" ),
			'exceeds 255 bytes'  => array( str_repeat( 'a', 256 ) ),
			'non-string integer' => array( 42 ),
			'non-string null'    => array( null ),
			'non-string array'   => array( array( 'main' ) ),
		);
	}

	#[DataProvider( 'invalid_branch_provider' )]
	public function test_branch_rejects_invalid_or_overlong_values( mixed $branch ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'The managed package branch is invalid.' );

		new PackageModel( array( 'branch' => $branch ) );
	}

	public function test_validated_attributes_are_public_readonly_without_magic_getters(): void {
		$model      = new PackageModel(
			array(
				'branch'            => 'feature/100%20ok',
				'deployment_policy' => 'automatic',
			)
		);
		$reflection = new \ReflectionClass( PackageModel::class );

		self::assertTrue( $reflection->isFinal() );
		self::assertTrue( $reflection->isReadOnly() );
		self::assertFalse( $reflection->hasMethod( '__get' ) );
		self::assertSame( 'feature/100%20ok', $model->branch );
		self::assertSame( 'automatic', $model->deployment_policy );
		self::assertNull( $model->credential_id );
		self::assertNull( $model->private );

		$this->expectException( \Error::class );
		$reflection->getProperty( 'branch' )->setValue( $model, 'mutated' );
	}

	public function test_credential_id_rejects_embedded_newline_and_out_of_bounds_ids(): void {
		foreach ( array( "profile\none", 'ab', str_repeat( 'a', 65 ) ) as $invalid ) {
			try {
				new PackageModel( array( 'credential_id' => $invalid ) );
				self::fail( 'Expected invalid credential_id to be rejected.' );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'The repository credential identity is invalid.', $exception->getMessage() );
			}
		}
	}
}
