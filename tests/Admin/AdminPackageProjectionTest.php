<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminPackageProjection;

final class AdminPackageProjectionTest extends TestCase {

	public function test_subdirectory_normalizes_whitespace_only_root(): void {
		self::assertSame( '', $this->projection( " \t\n " )->subdirectory() );
	}

	public function test_subdirectory_normalizes_aconfigured_path(): void {
		self::assertSame( 'plugins/example', $this->projection( '  plugins/example  ' )->subdirectory() );
	}

	public function test_subdirectory_accepts_a255_character_path_and_rejects_an_overflow(): void {
		self::assertSame( str_repeat( 'a', 255 ), $this->projection( str_repeat( 'a', 255 ) )->subdirectory() );

		$this->expectException( InvalidArgumentException::class );
		$this->projection( str_repeat( 'a', 256 ) );
	}

	public function test_provider_code_rejects_a_trailing_newline(): void {
		self::assertSame( 'fixture-provider', $this->projection( '' )->provider_code() );

		$this->expectException( InvalidArgumentException::class );
		$this->projection( '', "fixture-provider\n" );
	}

	private function projection( string $subdirectory, string $provider_code = 'fixture-provider' ): AdminPackageProjection {
		return new AdminPackageProjection(
			'plugin',
			'example/example.php',
			'Example',
			$provider_code,
			'branch',
			1,
			'manual',
			'https://example.test/settings',
			$subdirectory
		);
	}
}
