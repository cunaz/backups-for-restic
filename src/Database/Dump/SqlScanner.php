<?php
/**
 * Where strings, quoted names and comments begin and end in a statement that SHOW CREATE wrote.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Dump;

defined( 'ABSPATH' ) || exit;

/**
 * Splits a statement into pieces as the server reads it under the SQL mode that the dump sets for
 * SHOW CREATE (Catalog) and that each of its files sets again: NO_AUTO_VALUE_ON_ZERO, so neither
 * ANSI_QUOTES nor NO_BACKSLASH_ESCAPES. A string stands in single or double quotes; inside it a
 * backslash escapes the byte after it, and a quote written twice is one. A name stands in
 * backticks, where a backtick written twice is one and a backslash is a backslash. A comment runs
 * from slash and star to star and slash, or from "#", or from "--" before a blank or another
 * control character, to the end of its line. An executable comment, which MySQL and MariaDB write
 * around a clause of a later version, starts with slash, star, an optional M, "!" and the version;
 * what follows is code, up to its star and slash. Blanks are spaces, tabs and line breaks between
 * tokens, and code is everything else. Joined, the pieces give back the statement byte for byte; a
 * string, name or comment that the statement leaves open runs to its end.
 */
final class SqlScanner {

	/** Spaces, tabs and line breaks between tokens. */
	public const string BLANK = 'blank';

	/** Keywords, numbers, operators and punctuation: everything else, in runs as long as they go. */
	public const string CODE = 'code';

	/** A comment, with what opens and closes it; one to the end of its line without the line break. */
	public const string COMMENT = 'comment';

	/** A name with its backticks. */
	public const string NAME = 'name';

	/** A string with its quotes. */
	public const string STRING = 'string';

	/** What opens an executable comment, with the version: slash, star, "!" and digits. */
	public const string OPEN = 'open';

	/** The star and slash that close an executable comment. */
	public const string CLOSE = 'close';

	/** The bytes that MySQL and MariaDB read as blanks between tokens. */
	private const string BLANKS = " \t\n\r\f\v";

	/**
	 * Splits a statement: where each piece starts and ends, one after another. A caller reads the
	 * bytes it needs from the statement, so that a statement of any length is split without a copy
	 * of its pieces; a list of them took about 90 times the bytes of a line in small tokens. Code
	 * runs as far as it goes.
	 *
	 * @param string $sql Statement as the server wrote it.
	 * @return \Generator<int, array{0: string, 1: int, 2: int}> Kind, start and end of each piece, in order.
	 */
	public static function spans( string $sql ): \Generator {
		$length     = strlen( $sql );
		$executable = 0;
		$code       = null;
		for ( $offset = 0; $offset < $length; $offset = $end ) {
			[ $kind, $end ] = self::piece( $sql, $offset, $executable > 0 );
			if ( self::CODE === $kind ) {
				// A byte that can start another piece but did not goes on with the code before it.
				$code ??= $offset;
				continue;
			}
			if ( null !== $code ) {
				yield [ self::CODE, $code, $offset ];
				$code = null;
			}
			if ( self::OPEN === $kind ) {
				++$executable;
			} elseif ( self::CLOSE === $kind ) {
				--$executable;
			}
			yield [ $kind, $offset, $end ];
		}
		if ( null !== $code ) {
			yield [ self::CODE, $code, $length ];
		}
	}

	/**
	 * The storage engine of a CREATE TABLE: its option ENGINE=, among the options that follow the
	 * parenthesis that closes the definitions, outside executable comments and parentheses. A name
	 * or a string can hold the same text; MySQL can write an executable comment before the option,
	 * and the partitions of a table name an engine of their own after it.
	 *
	 * @param string $create CREATE TABLE as SHOW CREATE TABLE wrote it.
	 * @return string Engine, for example InnoDB; empty if the statement names none.
	 */
	public static function engine( string $create ): string {
		foreach ( self::options( $create ) as [ , $text ] ) {
			if ( 1 === preg_match( '/\AENGINE=([A-Za-z0-9_]+)\z/', $text, $match ) ) {
				return $match[1];
			}
		}
		return '';
	}

	/**
	 * A CREATE TABLE without its option AUTO_INCREMENT= and the blank before it, which change with
	 * every insert, so that a digest of the rest says whether the definition changed.
	 *
	 * @param string $create CREATE TABLE as SHOW CREATE TABLE wrote it.
	 * @return string Statement without the counter.
	 */
	public static function without_counter( string $create ): string {
		foreach ( self::options( $create ) as [ $offset, $text, $blank ] ) {
			if ( 1 === preg_match( '/\AAUTO_INCREMENT=[0-9]+\z/', $text ) ) {
				return substr( $create, 0, $offset - $blank ) . substr( $create, $offset + strlen( $text ) );
			}
		}
		return $create;
	}

	/**
	 * Whether a line of a table's file stops inside a name, or has a CR in one: a name that holds
	 * a line break, which a statement can only write as it is, so that its statement spans lines.
	 *
	 * @param string $line Line without its LF.
	 * @return bool True if a name in it holds a CR or goes on past the line's end.
	 */
	public static function broken_name( string $line ): bool {
		foreach ( self::spans( $line ) as [ $kind, $offset, $end ] ) {
			// A name that the line closes has an even number of backticks: two around it and two for each one in it.
			if ( self::NAME === $kind && ( strcspn( $line, "\r\n", $offset, $end - $offset ) < $end - $offset || 1 === substr_count( $line, '`', $offset, $end - $offset ) % 2 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The options of a CREATE TABLE: each run of code after the parenthesis that closes its
	 * definitions, outside executable comments and parentheses.
	 *
	 * @param string $create CREATE TABLE.
	 * @return \Generator<int, array{0: int, 1: string, 2: int}> Offset and bytes of each run of code, and the length of the blank before it.
	 */
	private static function options( string $create ): \Generator {
		$depth      = 0;
		$closed     = false;
		$executable = 0;
		$blank      = 0;
		foreach ( self::spans( $create ) as [ $kind, $offset, $end ] ) {
			if ( self::OPEN === $kind ) {
				++$executable;
			} elseif ( self::CLOSE === $kind ) {
				--$executable;
			} elseif ( self::CODE === $kind ) {
				$text = substr( $create, $offset, $end - $offset );
				if ( $closed && 0 === $depth && 0 === $executable ) {
					yield [ $offset, $text, $blank ];
				}
				$size = strlen( $text );
				for ( $at = strcspn( $text, '()' ); $at < $size; $at += 1 + strcspn( $text, '()', $at + 1 ) ) {
					$depth += '(' === $text[ $at ] ? 1 : -1;
					$closed = $closed || 0 === $depth;
				}
			}
			$blank = self::BLANK === $kind ? $end - $offset : 0;
		}
	}

	/**
	 * The piece that starts at an offset.
	 *
	 * @param string $sql        Statement.
	 * @param int    $offset     Start of the piece.
	 * @param bool   $executable Whether the piece is inside an executable comment.
	 * @return array{0: string, 1: int} Kind, and the offset after the piece.
	 */
	private static function piece( string $sql, int $offset, bool $executable ): array {
		$byte = $sql[ $offset ];
		$two  = substr( $sql, $offset, 2 );
		if ( "'" === $byte || '"' === $byte ) {
			return [ self::STRING, self::closing( $sql, $offset, $byte ) ];
		}
		if ( '`' === $byte ) {
			return [ self::NAME, self::closing( $sql, $offset, '`' ) ];
		}
		if ( '/*' === $two ) {
			if ( 1 === preg_match( '/\G\/\*M?![0-9]*/', $sql, $match, 0, $offset ) ) {
				return [ self::OPEN, $offset + strlen( $match[0] ) ];
			}
			$end = strpos( $sql, '*/', $offset + 2 );
			return [ self::COMMENT, false === $end ? strlen( $sql ) : $end + 2 ];
		}
		if ( $executable && '*/' === $two ) {
			return [ self::CLOSE, $offset + 2 ];
		}
		$after = ord( $sql[ $offset + 2 ] ?? "\0" );
		if ( '#' === $byte || ( '--' === $two && ( $after <= 32 || 127 === $after ) ) ) {
			$end = strpos( $sql, "\n", $offset );
			return [ self::COMMENT, false === $end ? strlen( $sql ) : $end ];
		}
		$blanks = strspn( $sql, self::BLANKS, $offset );
		if ( $blanks > 0 ) {
			return [ self::BLANK, $offset + $blanks ];
		}
		// This byte is code, and so is what follows up to a byte that can start another piece.
		return [ self::CODE, $offset + 1 + strcspn( $sql, "'\"`/*#-" . self::BLANKS, $offset + 1 ) ];
	}

	/**
	 * The offset after the quote that closes a string or a name.
	 *
	 * @param string $sql    Statement.
	 * @param int    $offset The opening quote.
	 * @param string $quote  Single or double quote, or backtick.
	 * @return int Offset after the closing quote, or the statement's length if it has none.
	 */
	private static function closing( string $sql, int $offset, string $quote ): int {
		$length = strlen( $sql );
		$stops  = '`' === $quote ? '`' : $quote . '\\';
		for ( $at = $offset + 1 + strcspn( $sql, $stops, $offset + 1 ); $at < $length; $at += 2 + strcspn( $sql, $stops, $at + 2 ) ) {
			// A backslash escapes the byte after it, and a quote written twice is one.
			if ( $quote === $sql[ $at ] && $quote !== ( $sql[ $at + 1 ] ?? '' ) ) {
				return $at + 1;
			}
		}
		return $length;
	}
}
