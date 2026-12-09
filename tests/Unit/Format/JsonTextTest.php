<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Format;

use BackupsForRestic\Format\JsonText;
use PHPUnit\Framework\TestCase;

/**
 * JsonText::last_member() decodes a member's name only where it can spell the name looked for,
 * so that a name as long as a tree's or an index file's text is passed over rather than copied
 * and decoded beside the text (threat T-19).
 */
final class JsonTextTest extends TestCase {

	/**
	 * The name spelled with an escape for each of its bytes, the longest spelling that JSON has
	 * for it.
	 */
	private static function escaped( string $name ): string {
		$text = '';
		foreach ( str_split( $name ) as $byte ) {
			// chr( 92 ) avoids a literal backslash-u sequence in this file.
			$text .= chr( 92 ) . sprintf( 'u%04x', ord( $byte ) );
		}
		return '"' . $text . '"';
	}

	/**
	 * The longest spelling of a name, six characters for each byte and the quotes, is found, and
	 * the last member with the name decides.
	 */
	public function test_the_longest_spelling_of_a_name_is_found(): void {
		$name = self::escaped( 'nodes' );
		self::assertSame( 32, strlen( $name ) );
		$json = '{"nodes":1,' . $name . ':[],"x":2}';
		self::assertSame( [ strlen( $json ) - 1, strpos( $json, '[' ) ], JsonText::last_member( $json, 0, 'nodes' ) );
		self::assertSame( [ 13, null ], JsonText::last_member( '{"nodes ":[1]}', 0, 'nodes' ) );
	}

	/**
	 * A name longer than any spelling of the name looked for is neither copied nor decoded, which
	 * took twice its length at once.
	 */
	public function test_a_name_longer_than_any_spelling_of_the_one_looked_for_is_not_decoded(): void {
		$json = '{"' . str_repeat( 'n', 16 * 1048576 ) . '":0,"nodes":[]}';
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$found  = JsonText::last_member( $json, 0, 'nodes' );
		$extra  = memory_get_peak_usage() - $before;
		self::assertSame( [ strlen( $json ) - 1, strlen( $json ) - 3 ], $found );
		self::assertLessThan( 1048576, $extra, 'The long name was copied or decoded.' );
	}

	/**
	 * The bound is exact: a name one character longer than the longest spelling of the name
	 * looked for is passed over. Here the name looked for has 1 MiB, its longest spelling 6 MiB
	 * and two characters, and decoding the name one character longer would take twice that.
	 */
	public function test_a_name_one_character_longer_than_the_longest_spelling_is_not_decoded(): void {
		$key  = str_repeat( 'k', 1048576 );
		$json = '{"' . str_repeat( 'k', 6 * 1048576 + 1 ) . '":0}';
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$found  = JsonText::last_member( $json, 0, $key );
		$extra  = memory_get_peak_usage() - $before;
		self::assertSame( [ strlen( $json ) - 1, null ], $found );
		self::assertLessThan( 1048576, $extra, 'The name was copied or decoded.' );
	}

	/**
	 * Text that ends inside a value has no end there: a string, a list or an object that never
	 * closes, also where a bracket or a quote that would close it is inside a string, and an
	 * object whose members run to the end of the text, whose value with the name is still found.
	 * The callers take null as the end of their walk, and the decoder then refuses the text.
	 */
	public function test_text_that_never_closes_has_no_end(): void {
		self::assertNull( JsonText::string_end( '"ab' . chr( 92 ) . '"', 0 ) );
		self::assertNull( JsonText::container_end( '[[1]', 0 ) );
		self::assertNull( JsonText::container_end( '{"a":"]}', 0 ) );
		self::assertSame( [ null, 5 ], JsonText::last_member( '{"a":1', 0, 'a' ) );
		self::assertSame( [ null, null ], JsonText::last_member( '{"a":[1', 0, 'b' ) );
	}
}
