<?php
/**
 * One code point and its UTF-8 bytes.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Support;

use BackupsForRestic\Exception\InvalidArgument;

defined( 'ABSPATH' ) || exit;

/**
 * What mb_chr() and mb_ord() do for UTF-8, for GoQuote and ExcludePattern.
 *
 * WordPress 7.1 defines mb_chr() and mb_ord() itself where mbstring is missing, so Plugin Check
 * takes each call of them in a plugin that supports older WordPress versions for a call of a
 * WordPress function that is too new (docs/04-development-and-quality.md §5.8). The core must not
 * rely on WordPress (ADR 0029), and the two conversions are short: they are written out here, and
 * Utf8Test compares them with mbstring for every code point and for invalid input. The plugin
 * still requires mbstring: other code calls mb_check_encoding(), mb_convert_case(),
 * mb_convert_encoding() and mb_strcut(), which no version of WordPress defines. This class spares
 * the reviewers a finding; it does not make the plugin run without the extension.
 */
final class Utf8 {

	/**
	 * The UTF-8 bytes of a code point, as mb_chr( $code, 'UTF-8' ) returns them.
	 *
	 * @param int $code Code point: up to U+10FFFF, no UTF-16 surrogate.
	 * @return string One to four bytes.
	 * @throws InvalidArgument For a number that is no such code point, where mb_chr() returns false.
	 */
	public static function chr( int $code ): string {
		if ( $code < 0 || $code > 0x10FFFF || ( $code >= 0xD800 && $code <= 0xDFFF ) ) {
			throw new InvalidArgument( 'The number is no Unicode code point that UTF-8 encodes.' );
		}
		if ( $code < 0x80 ) {
			return chr( $code );
		}
		if ( $code < 0x800 ) {
			return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		if ( $code < 0x10000 ) {
			return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
	}

	/**
	 * The code point of one UTF-8 character, as mb_ord( $character, 'UTF-8' ) returns it.
	 *
	 * @param string $character Exactly one well-formed UTF-8 character.
	 * @return int Code point.
	 * @throws InvalidArgument For anything else: bytes that are no UTF-8, where mb_ord() returns
	 *                         false; an empty text, where it throws; and more than one character,
	 *                         of which it would read the first.
	 */
	public static function ord( string $character ): int {
		// With the u flag PCRE refuses a subject that is no UTF-8: overlong forms, surrogates
		// and anything above U+10FFFF. The dot then takes exactly one character.
		if ( 1 !== preg_match( '/\A.\z/su', $character ) ) {
			throw new InvalidArgument( 'The text is not exactly one UTF-8 character.' );
		}
		$first = ord( $character[0] );
		return match ( strlen( $character ) ) {
			1       => $first,
			2       => ( ( $first & 0x1F ) << 6 ) | ( ord( $character[1] ) & 0x3F ),
			3       => ( ( $first & 0x0F ) << 12 ) | ( ( ord( $character[1] ) & 0x3F ) << 6 ) | ( ord( $character[2] ) & 0x3F ),
			default => ( ( $first & 0x07 ) << 18 ) | ( ( ord( $character[1] ) & 0x3F ) << 12 ) | ( ( ord( $character[2] ) & 0x3F ) << 6 ) | ( ord( $character[3] ) & 0x3F ),
		};
	}
}
