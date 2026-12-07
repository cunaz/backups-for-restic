<?php
/**
 * Positions in JSON text.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Finds where the values of a JSON text begin and end without decoding them, so that a large
 * repository file can be decoded part by part (Format\Index\IndexFile, Format\Tree\TreeCodec).
 * Only quotes, backslashes and brackets are looked at, as far as that is enough to tell where a
 * string, a list or an object ends; nothing is decided here about whether the text is valid.
 */
final class JsonText {

	/** The characters JSON allows between its tokens. */
	public const string SPACE = " \t\r\n";

	/**
	 * Walks the members of an object to its end and finds the value of the last member with a
	 * name. With a name that comes more than once, the last member decides, as it does for PHP's
	 * decoder. Only a member's name that can spell the name looked for is decoded: no spelling is
	 * longer than an escape of six characters for each of its bytes and the two quotes, and a
	 * longer name, which could be as long as the text, would take twice its length to copy and
	 * decode.
	 *
	 * @param string $json  JSON.
	 * @param int    $start Position of the object's opening bracket.
	 * @param string $key   Name of the member.
	 * @return array{int|null, int|null} Position of the bracket that closes the object, or null if there is none; and position of the first character of the value of the last member with the name, or null if there is no such member.
	 */
	public static function last_member( string $json, int $start, string $key ): array {
		$found = null;
		// The members of the object: a key, or a value that is skipped as a whole.
		for ( $position = $start + 1; ; ) {
			$position += strcspn( $json, '"{}[]', $position );
			$char      = $json[ $position ] ?? '';
			$end       = match ( $char ) {
				'"'      => self::string_end( $json, $position ),
				'{', '[' => self::container_end( $json, $position ),
				default  => null,
			};
			if ( null === $end ) {
				// The object ends here, or something never closes: the decoder says which.
				return [ '}' === $char || ']' === $char ? $position : null, $found ];
			}
			$colon = $end + 1 + strspn( $json, self::SPACE, $end + 1 );
			if ( '"' === $char && ':' === ( $json[ $colon ] ?? '' ) ) {
				$value = $colon + 1 + strspn( $json, self::SPACE, $colon + 1 );
				if ( $end - $position <= 1 + 6 * strlen( $key ) && $key === json_decode( substr( $json, $position, $end + 1 - $position ) ) ) {
					$found = $value;
				}
				$position = $value;
				continue;
			}
			$position = $end + 1;
		}
	}

	/**
	 * Finds the bracket that closes an object or a list, by counting brackets outside strings.
	 *
	 * @param string $json  JSON.
	 * @param int    $start Position of the opening bracket.
	 * @return int|null Position of the closing bracket, or null if there is none.
	 */
	public static function container_end( string $json, int $start ): ?int {
		$depth = 0;
		for ( $position = $start; ; ++$position ) {
			$position += strcspn( $json, '"{}[]', $position );
			$char      = $json[ $position ] ?? '';
			if ( '' === $char ) {
				return null;
			}
			if ( '"' === $char ) {
				$position = self::string_end( $json, $position );
				if ( null === $position ) {
					return null;
				}
				continue;
			}
			$depth += '{' === $char || '[' === $char ? 1 : -1;
			if ( 0 === $depth ) {
				return $position;
			}
		}
	}

	/**
	 * Finds the quote that closes a string.
	 *
	 * @param string $json  JSON.
	 * @param int    $start Position of the opening quote.
	 * @return int|null Position of the closing quote, or null if the string never ends.
	 */
	public static function string_end( string $json, int $start ): ?int {
		for ( $quote = strpos( $json, '"', $start + 1 ); false !== $quote; $quote = strpos( $json, '"', $quote + 1 ) ) {
			// A quote after an odd number of backslashes is part of the string.
			$slashes = 0;
			while ( $quote - 1 - $slashes > $start && '\\' === $json[ $quote - 1 - $slashes ] ) {
				++$slashes;
			}
			if ( 0 === $slashes % 2 ) {
				return $quote;
			}
		}
		return null;
	}
}
