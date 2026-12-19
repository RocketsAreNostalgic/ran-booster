<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\GitReferenceSyntax;

final class GitReferenceSyntaxTest extends TestCase {

	#[DataProvider( 'valid_named_references' )]
	public function test_accepts_the_existing_named_reference_grammar( string $reference ): void {
		self::assertTrue( GitReferenceSyntax::is_valid_named_reference( $reference ) );
	}

	/** @return iterable<string, array{string}> */
	public static function valid_named_references(): iterable {
		yield 'simple branch' => array( 'main' );
		yield 'slash separated' => array( 'feature/release-candidate' );
		yield 'allowed punctuation' => array( 'release_1.2+candidate' );
		yield 'single byte limit' => array( str_repeat( 'a', 255 ) );
		yield 'unicode bytes below limit' => array( str_repeat( 'é', 127 ) );
		yield 'unicode bytes exact limit' => array( str_repeat( 'é', 127 ) . 'a' );
		yield 'accented latin utf8' => array( 'feature/café-release' );
		yield 'japanese cjk utf8' => array( 'release/日本語-1.0' );
		yield 'greek utf8' => array( 'feature/άλφα' );
		yield 'cyrillic utf8' => array( 'release/релиз-2026' );
	}

	#[DataProvider( 'invalid_named_references' )]
	public function test_rejects_every_existing_named_reference_edge( string $reference ): void {
		self::assertFalse( GitReferenceSyntax::is_valid_named_reference( $reference ) );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_named_references(): iterable {
		yield 'empty' => array( '' );
		yield 'leading space' => array( ' main' );
		yield 'trailing space' => array( 'main ' );
		yield 'byte limit exceeded' => array( str_repeat( 'a', 256 ) );
		yield 'unicode byte limit exceeded' => array( str_repeat( 'é', 128 ) );
		yield 'at sign alone' => array( '@' );
		yield 'leading dash' => array( '-main' );
		yield 'leading slash' => array( '/main' );
		yield 'trailing slash' => array( 'main/' );
		yield 'trailing dot' => array( 'main.' );
		yield 'double dot' => array( 'release..candidate' );
		yield 'reflog marker' => array( 'main@{1}' );
		yield 'repeated slash' => array( 'feature//candidate' );

		foreach ( array( "\x00", "\x1F", ' ', "\x7F", '~', '^', ':', '?', '*', '[', '\\', '%' ) as $byte ) {
			yield 'forbidden byte ' . bin2hex( $byte ) => array( 'main' . $byte . 'candidate' );
		}

		yield 'malformed utf8 ff fe' => array( "b\xff\xfe" );
		yield 'malformed utf8 lone continuation byte' => array( "main\x80" );
		yield 'malformed utf8 truncated two byte sequence' => array( "main\xc3" );
		yield 'malformed utf8 truncated three byte sequence' => array( "main\xe2\x82" );
		yield 'malformed utf8 invalid continuation byte' => array( "main\xc3\x28" );
		yield 'malformed utf8 overlong slash' => array( "feature\xc0\xafbranch" );
		yield 'malformed utf8 surrogate code point' => array( "main\xed\xa0\x80" );

		yield 'unicode bidi rlo u+202e' => array( "b\u{202E}x" );
		yield 'unicode bidi lro u+202d' => array( "b\u{202D}x" );
		yield 'unicode bidi lre u+202a' => array( "b\u{202A}x" );
		yield 'unicode bidi lrm u+200e' => array( "main\u{200E}" );
		yield 'unicode bidi rlm u+200f' => array( "main\u{200F}" );
		yield 'unicode bidi lri u+2066' => array( "b\u{2066}x" );
		yield 'unicode bidi rli u+2067' => array( "b\u{2067}x" );
		yield 'unicode bidi fsi u+2068' => array( "b\u{2068}x" );
		yield 'unicode bidi pdi u+2069' => array( "b\u{2069}x" );

		yield 'unicode zero width space u+200b' => array( "main\u{200B}" );
		yield 'unicode zero width non joiner u+200c' => array( "main\u{200C}" );
		yield 'unicode zero width joiner u+200d' => array( "main\u{200D}" );
		yield 'unicode bom u+feff' => array( "\u{FEFF}main" );
		yield 'unicode soft hyphen u+00ad' => array( "feature\u{00AD}branch" );

		yield 'unicode c1 control u+0080' => array( "main\u{0080}branch" );
		yield 'unicode c1 control nel u+0085' => array( "main\u{0085}branch" );
		yield 'unicode c1 control csi u+009b' => array( "main\u{009B}branch" );
		yield 'unicode c1 control u+009f' => array( "main\u{009F}branch" );

		yield 'unicode line separator u+2028' => array( "main\u{2028}branch" );
		yield 'unicode paragraph separator u+2029' => array( "main\u{2029}branch" );

		yield 'dot-prefixed root segment' => array( '.main' );
		yield 'dot-prefixed nested segment' => array( 'feature/.candidate' );
		yield 'lock suffix' => array( 'main.lock' );
		yield 'case-insensitive lock suffix' => array( 'feature/candidate.LOCK' );
	}
}
