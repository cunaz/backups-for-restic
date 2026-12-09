<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Support\GoJson;
use BackupsForRestic\Support\RawJson;

final class GoJsonTest extends TestCase {

	public function test_encodes_nested_values_in_key_order(): void {
		$value = [
			'b'    => [ 1, true, null, 'x' ],
			'a'    => new \stdClass(),
			'raw'  => new RawJson( '18446744073709551615' ),
			'list' => [],
		];
		self::assertSame( '{"b":[1,true,null,"x"],"a":{},"raw":18446744073709551615,"list":[]}', GoJson::encode( $value ) );
	}

	public function test_escapes_like_go_with_html_safety(): void {
		$escape = chr( 92 ) . 'u00'; // Avoids a literal backslash-u sequence in this file.
		self::assertSame( '"' . $escape . '3ca href=\\"x\\"' . $escape . '3e' . $escape . '26/é"', GoJson::encode_string( '<a href="x">&/é' ) );
	}

	public function test_rejects_unsupported_types(): void {
		$this->expectException( InvalidArgument::class );
		GoJson::encode( 1.5 );
	}

	public function test_decodes_large_integers_as_strings(): void {
		self::assertSame( [ 'inode' => '18446744073709551615' ], GoJson::decode( '{"inode":18446744073709551615}' ) );
	}

	public function test_decode_object_rejects_lists_and_garbage(): void {
		foreach ( [ '[1,2]', 'not json', '"string"' ] as $text ) {
			try {
				GoJson::decode_object( $text );
				self::fail( 'Expected a FormatException for ' . $text );
			} catch ( FormatException ) {
				self::assertTrue( true );
			}
		}
	}

	public function test_decode_limits_nesting_depth(): void {
		$this->expectException( FormatException::class );
		GoJson::decode( str_repeat( '[', 100 ) . str_repeat( ']', 100 ) );
	}

	/**
	 * validate() takes what decode() takes, without making its values, and refuses the rest as
	 * decode() does, with the same message and the same error of PHP's decoder.
	 */
	public function test_validate_takes_what_decode_takes(): void {
		$texts = [ '{"a":[1,"b",null]}', ' 18446744073709551615 ', str_repeat( '[', 63 ) . str_repeat( ']', 63 ), str_repeat( '[', 64 ) . str_repeat( ']', 64 ), '{"a":1,}', "\"\xff\"", '', '{} {}' ];
		$taken = 0;
		foreach ( $texts as $text ) {
			try {
				GoJson::decode( $text );
				$decoded = null;
			} catch ( FormatException $refused ) {
				$decoded = $refused;
			}
			try {
				GoJson::validate( $text );
				self::assertNull( $decoded, $text );
				++$taken;
			} catch ( FormatException $refused ) {
				self::assertNotNull( $decoded, $text );
				self::assertSame( $decoded->getMessage(), $refused->getMessage() );
				self::assertSame( $decoded->context(), $refused->context() );
			}
		}
		self::assertSame( 3, $taken );
	}

	/**
	 * PHP's decoder takes an integer beyond 64 bits where an object's name belongs, as it reads
	 * such an integer as a string. That is no JSON and Go's decoder refuses it; validate() does.
	 */
	public function test_validate_refuses_an_integer_as_a_name_that_decode_takes(): void {
		$text = '{9223372036854775808:0}';
		self::assertSame( [ '9223372036854775808' => 0 ], GoJson::decode( $text ) );
		$this->expectException( FormatException::class );
		$this->expectExceptionMessage( 'Repository object is not valid JSON.' );
		GoJson::validate( $text );
	}
}
