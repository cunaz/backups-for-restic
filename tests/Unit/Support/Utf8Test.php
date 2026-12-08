<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Support;

use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Support\Utf8;
use PHPUnit\Framework\TestCase;
use ValueError;

/**
 * Utf8 stands in for mb_chr() and mb_ord() in GoQuote and ExcludePattern (docs/04 §5.8): it must
 * answer as mbstring does for every code point, and refuse what mbstring does not read as one
 * UTF-8 character.
 */
final class Utf8Test extends TestCase {

	public function test_chr_writes_every_code_point_as_mb_chr_does(): void {
		$different = [];
		for ( $code = 0; $code <= 0x10FFFF; $code++ ) {
			if ( $code >= 0xD800 && $code <= 0xDFFF ) {
				continue;
			}
			if ( mb_chr( $code, 'UTF-8' ) !== Utf8::chr( $code ) && count( $different ) < 10 ) {
				$different[] = sprintf( 'U+%04X', $code );
			}
		}
		self::assertSame( [], $different );
	}

	public function test_ord_reads_every_character_as_mb_ord_does(): void {
		$different = [];
		for ( $code = 0; $code <= 0x10FFFF; $code++ ) {
			if ( $code >= 0xD800 && $code <= 0xDFFF ) {
				continue;
			}
			$character = (string) mb_chr( $code, 'UTF-8' );
			if ( ( mb_ord( $character, 'UTF-8' ) !== Utf8::ord( $character ) || Utf8::ord( $character ) !== $code ) && count( $different ) < 10 ) {
				$different[] = sprintf( 'U+%04X', $code );
			}
		}
		self::assertSame( [], $different );
	}

	public function test_chr_refuses_every_number_that_mb_chr_refuses(): void {
		// Every UTF-16 surrogate besides the numbers out of range: UTF-8 encodes none of them.
		$numbers  = array_merge( [ PHP_INT_MIN, -1, 0x110000, 0x110001, 0x7FFFFFFF, 0xFFFFFFFF, PHP_INT_MAX ], range( 0xD800, 0xDFFF ) );
		$accepted = [];
		foreach ( $numbers as $number ) {
			self::assertFalse( mb_chr( $number, 'UTF-8' ), (string) $number );
			try {
				Utf8::chr( $number );
				$accepted[] = $number;
			} catch ( InvalidArgument $refusal ) {
				self::assertSame( 'The number is no Unicode code point that UTF-8 encodes.', $refusal->getMessage() );
			}
		}
		self::assertSame( [], $accepted );
	}

	public function test_ord_takes_exactly_what_mbstring_reads_as_one_character(): void {
		$different = [];
		foreach ( self::byte_strings() as $bytes ) {
			$one      = mb_check_encoding( $bytes, 'UTF-8' ) && 1 === mb_strlen( $bytes, 'UTF-8' );
			$expected = $one ? mb_ord( $bytes, 'UTF-8' ) : null;
			try {
				$actual = Utf8::ord( $bytes );
			} catch ( InvalidArgument $refusal ) {
				self::assertSame( 'The text is not exactly one UTF-8 character.', $refusal->getMessage() );
				$actual = null;
			}
			if ( $expected !== $actual && count( $different ) < 10 ) {
				$different[] = bin2hex( $bytes ) . ': mbstring ' . var_export( $expected, true ) . ', Utf8 ' . var_export( $actual, true );
			}
		}
		self::assertSame( [], $different );
	}

	public function test_ord_refuses_an_empty_text_on_which_mb_ord_throws(): void {
		$this->assert_refused( '' );
		$this->expectException( ValueError::class );
		mb_ord( '', 'UTF-8' );
	}

	public function test_ord_refuses_a_character_followed_by_more_where_mb_ord_reads_the_first(): void {
		foreach ( [ 'ab', "\u{E9}x", "\u{20AC}\u{20AC}", "\u{1F600}\u{1F600}", "x\x80", "\xC3\xA9\x80", "a\n" ] as $text ) {
			self::assertSame( mb_ord( mb_substr( $text, 0, 1, 'UTF-8' ), 'UTF-8' ), mb_ord( $text, 'UTF-8' ), bin2hex( $text ) );
			$this->assert_refused( $text );
		}
	}

	/**
	 * Asserts that ord() refuses a text.
	 *
	 * @param string $text Text.
	 */
	private function assert_refused( string $text ): void {
		try {
			Utf8::ord( $text );
			self::fail( 'Utf8::ord() read ' . bin2hex( $text ) . '.' );
		} catch ( InvalidArgument $refusal ) {
			self::assertSame( 'The text is not exactly one UTF-8 character.', $refusal->getMessage() );
		}
	}

	/**
	 * Every text of one or two bytes, and the texts of three and four bytes around each boundary
	 * of UTF-8: every second byte after each lead byte of three and four bytes, with the bytes
	 * around the range of a continuation byte after it, and a few texts of five bytes.
	 *
	 * @return iterable<string>
	 */
	private static function byte_strings(): iterable {
		for ( $first = 0; $first < 256; $first++ ) {
			yield chr( $first );
			for ( $second = 0; $second < 256; $second++ ) {
				yield chr( $first ) . chr( $second );
			}
		}
		$edges = [ 0x00, 0x7F, 0x80, 0x81, 0xBE, 0xBF, 0xC0, 0xFF ];
		for ( $first = 0xC0; $first < 256; $first++ ) {
			for ( $second = 0; $second < 256; $second++ ) {
				foreach ( $edges as $third ) {
					yield chr( $first ) . chr( $second ) . chr( $third );
					if ( $first >= 0xF0 ) {
						yield chr( $first ) . chr( $second ) . chr( $third ) . "\x80";
						yield chr( $first ) . chr( $second ) . "\xBF" . chr( $third );
					}
				}
			}
		}
		yield "\xF4\x8F\xBF\xBF\x80";
		yield "\xF8\x88\x80\x80\x80";
		yield "\xFB\xBF\xBF\xBF\xBF";
	}
}
