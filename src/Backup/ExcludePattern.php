<?php
/**
 * One exclude pattern of a backup.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Backup;

use BackupsForRestic\Support\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * A pattern of the setting backup.excludes or of the filter backups_for_restic_backup_excludes,
 * with the meaning that docs/02-architecture.md §6.1 gives it.
 *
 * The pattern is cut into names at "/"; a leading, repeated or trailing "/" leaves no name. A
 * pattern that starts with "/" matches a path whose first names it matches, and so the path
 * and everything below it. Any other pattern matches a path whose last names it matches: a
 * pattern of one name matches the name of a file or folder wherever it lies. A name "**"
 * stands for any number of names, none included. Each other name of the pattern is compared
 * with one name of the path, character by character: "*" stands for any characters, "?" for
 * one, "[...]" for one of the characters or ranges such as "a-z" between the brackets, and
 * "[!...]" or "[^...]" for one that is none of them; "\" takes the next character as it is,
 * and a "[" that no "]" closes stands for itself. Names are read as UTF-8, and a byte that is
 * no part of a UTF-8 character counts as one character; a name with "*", "?", "[" or "\"
 * does not tell it from the code point it is read as (LONE_BYTES). The empty pattern matches
 * nothing.
 *
 * The comparison is made here and not by fnmatch(), whose answers depend on the C library and
 * on the locale: with C.UTF-8, which PHP sets, one C library reads a byte that is no UTF-8 as
 * a character and another one fails on it, so that "*" would not match such a name, and the
 * refusal of a pattern that leaves out everything (leaves_out()) would differ between servers.
 */
final readonly class ExcludePattern {

	/**
	 * The characters that a name can hold, as ranges of code points: all but NUL, "/" and the
	 * UTF-16 surrogates, which UTF-8 does not encode.
	 *
	 * @var list<array{int, int}>
	 */
	private const array CHARACTERS = [ [ 0x01, 0x2e ], [ 0x30, 0xd7ff ], [ 0xe000, 0x10ffff ] ];

	/**
	 * The code point at which a byte that is no part of a UTF-8 character is read, plus the
	 * byte: the last 128 code points of the last private use plane.
	 */
	private const int LONE_BYTES = 0x10ff00;

	/**
	 * One UTF-8 character, as PCRE takes one with the u flag: no overlong form, no surrogate,
	 * nothing above U+10FFFF.
	 */
	private const string UTF8 = '[\x00-\x7f]|[\xc2-\xdf][\x80-\xbf]|\xe0[\xa0-\xbf][\x80-\xbf]|[\xe1-\xec\xee\xef][\x80-\xbf]{2}|\xed[\x80-\x9f][\x80-\xbf]|\xf0[\x90-\xbf][\x80-\xbf]{2}|[\xf1-\xf3][\x80-\xbf]{3}|\xf4[\x80-\x8f][\x80-\xbf]{2}';

	/**
	 * Whether the pattern starts with "/" and so is compared with the first names of a path.
	 *
	 * @var bool
	 */
	public bool $anchored;

	/**
	 * The names to compare, without empty ones: a "**" that the pattern's own end leaves open
	 * anyway is dropped, and so is one that follows another.
	 *
	 * @var list<string>
	 */
	private array $names;

	/**
	 * Whether a name "**" remains, so that the pattern can match paths of several lengths.
	 *
	 * @var bool
	 */
	private bool $deep;

	/**
	 * The regular expression of each name with "*", "?", "[" or "\", by the name; any other
	 * name is compared as it is.
	 *
	 * @var array<string, string>
	 */
	private array $expressions;

	/**
	 * The names that match every name, such as "*" or "?*".
	 *
	 * @var array<string, true>
	 */
	private array $every;

	/**
	 * Reads a pattern.
	 *
	 * @param string $pattern The pattern as written.
	 */
	public function __construct( public string $pattern ) {
		$this->anchored = str_starts_with( $pattern, '/' );
		$names          = [];
		foreach ( explode( '/', $pattern ) as $name ) {
			if ( '' !== $name && ( '**' !== $name || '**' !== ( $names[ count( $names ) - 1 ] ?? null ) ) ) {
				$names[] = $name;
			}
		}
		// A pattern from "/" matches every path below what it matches, any other one a path
		// whatever lies above it: a "**" at that open end adds nothing.
		if ( $this->anchored && '**' === ( $names[ count( $names ) - 1 ] ?? null ) ) {
			array_pop( $names );
		}
		if ( ! $this->anchored && '**' === ( $names[0] ?? null ) ) {
			array_shift( $names );
		}
		$expressions = [];
		$every       = [];
		foreach ( $names as $name ) {
			if ( '**' !== $name && false !== strpbrk( $name, '*?[\\' ) ) {
				[ $expressions[ $name ], $all ] = self::expression( $name );
				if ( $all ) {
					$every[ $name ] = true;
				}
			}
		}
		$this->names       = $names;
		$this->deep        = in_array( '**', $names, true );
		$this->expressions = $expressions;
		$this->every       = $every;
	}

	/**
	 * The pattern that matches one path, and everything below it, whatever characters its
	 * names hold.
	 *
	 * @param string $path Absolute path.
	 * @return string Pattern.
	 */
	public static function literal( string $path ): string {
		return addcslashes( $path, '\\*?[]' );
	}

	/**
	 * Whether the pattern matches a path.
	 *
	 * @param string $path Absolute path without empty, "." or ".." names.
	 * @return bool True if the path is left out.
	 */
	public function matches( string $path ): bool {
		return $this->compare( explode( '/', substr( $path, 1 ) ) );
	}

	/**
	 * Whether the pattern matches a path given by its names.
	 *
	 * @param list<string> $path Names of an absolute path, from the top.
	 * @return bool True if the path is left out.
	 */
	public function matches_names( array $path ): bool {
		return $this->compare( $path );
	}

	/**
	 * The root that the pattern would leave out as a whole, or null. The walk of a backup reads
	 * a root that lies below no other root whatever a pattern says of the root itself; it leaves
	 * out a root below another one where the pattern matches the root or a folder between the
	 * two. And it keeps none of a root's content where the pattern matches every name directly
	 * in the root.
	 *
	 * @param list<string> $roots Roots of the backup, absolute and without empty, "." or ".." names.
	 * @return string|null The first root left out, or null.
	 */
	public function leaves_out( array $roots ): ?string {
		$split = [];
		foreach ( $roots as $root ) {
			$split[] = [ $root, explode( '/', substr( $root, 1 ) ) ];
		}
		foreach ( $split as [ $root, $names ] ) {
			// The walk reaches a root below others through the outermost of them.
			$outer = count( $names );
			foreach ( $split as [ $other, $other_names ] ) {
				if ( count( $other_names ) < $outer && str_starts_with( $root, $other . '/' ) ) {
					$outer = count( $other_names );
				}
			}
			$depth = count( $names );
			for ( $above = $outer + 1; $above <= $depth; $above++ ) {
				if ( $this->compare( array_slice( $names, 0, $above ) ) ) {
					return $root;
				}
			}
			if ( $this->compare( [ ...$names, null ] ) ) {
				return $root;
			}
		}
		return null;
	}

	/**
	 * Whether the pattern matches a path. A null for the last name stands for every name: the
	 * pattern then matches only if it matches the path whatever that name is. That is exact:
	 * the last name of the path meets either a "**" at the pattern's end, whatever the name, or
	 * the pattern's last other name, which must then match every name.
	 *
	 * @param list<string|null> $path Names of an absolute path, from the top.
	 * @return bool True if the path is left out.
	 */
	private function compare( array $path ): bool {
		if ( '' === $this->pattern ) {
			return false;
		}
		if ( $this->deep ) {
			return $this->sequence( $this->anchored ? [ ...$this->names, '**' ] : [ '**', ...$this->names ], $path );
		}
		$count = count( $this->names );
		if ( count( $path ) < $count ) {
			return false;
		}
		$offset = $this->anchored ? 0 : count( $path ) - $count;
		foreach ( $this->names as $index => $name ) {
			if ( ! $this->name( $name, $path[ $offset + $index ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether names of a pattern, with "**" among them, match all names of a path.
	 *
	 * @param list<string>      $pattern Names of the pattern.
	 * @param list<string|null> $path    Names of the path; null stands for every name.
	 * @return bool True if they match.
	 */
	private function sequence( array $pattern, array $path ): bool {
		$length = count( $path );
		// $reached[ $j ]: the names of the pattern so far match the first $j names of the path.
		$reached = array_fill( 0, $length + 1, false );
		// One more than the names of the path, so that it is never empty.
		$reached[0] = true;
		foreach ( $pattern as $name ) {
			$next = array_fill( 0, $length + 1, false );
			if ( '**' === $name ) {
				$any = false;
				for ( $j = 0; $j <= $length; $j++ ) {
					$any        = $any || $reached[ $j ];
					$next[ $j ] = $any;
				}
			} else {
				for ( $j = 1; $j <= $length; $j++ ) {
					$next[ $j ] = $reached[ $j - 1 ] && $this->name( $name, $path[ $j - 1 ] );
				}
			}
			$reached = $next;
		}
		return $reached[ $length ];
	}

	/**
	 * Whether a name of the pattern matches a name of a path.
	 *
	 * @param string      $pattern Name of the pattern.
	 * @param string|null $name    Name of the path, or null for every name.
	 * @return bool True if it matches.
	 */
	private function name( string $pattern, ?string $name ): bool {
		if ( null === $name ) {
			return isset( $this->every[ $pattern ] );
		}
		$expression = $this->expressions[ $pattern ] ?? null;
		return null === $expression ? $pattern === $name : 1 === preg_match( $expression, self::characters( $name ) );
	}

	/**
	 * A text as UTF-8 that the u flag of PCRE takes: each byte that is no part of a UTF-8
	 * character becomes a code point of its own (LONE_BYTES), so that it counts as one
	 * character and matches no other byte. A name that holds that code point itself reads the
	 * same: the u flag leaves no code point free for the bytes.
	 *
	 * @param string $text Name of a pattern or of a path.
	 * @return string Valid UTF-8.
	 */
	private static function characters( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/(?:' . self::UTF8 . ')|(.)/s',
			static fn ( array $found ): string => isset( $found[1] ) ? Utf8::chr( self::LONE_BYTES + ord( $found[1] ) ) : $found[0],
			$text
		);
	}

	/**
	 * The regular expression of one name of a pattern, and whether the name matches every name.
	 * The parts between the "*" have a fixed number of characters; the expression takes the
	 * first place where each part fits and lets only the last one move, so it needs time in
	 * proportion to the name compared and does not try every way that the "*" could split it.
	 *
	 * A name matches every name exactly when it holds a "*" and at most one other element, and
	 * that one, if it comes, matches every character: a name of one character needs one element
	 * that takes it, and a longer name a "*".
	 *
	 * @param string $name Name of the pattern, with "*", "?", "[" or "\".
	 * @return array{string, bool} The expression, and whether the name matches every name.
	 */
	private static function expression( string $name ): array {
		$characters = preg_split( '//u', self::characters( $name ), -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $characters ) {
			// Not reached: characters() gives valid UTF-8.
			$characters = [];
		}
		$count  = count( $characters );
		$parts  = [ '' ];
		$star   = false;
		$others = 0;
		$all    = true;
		for ( $at = 0; $at < $count; $at++ ) {
			$character = $characters[ $at ];
			if ( '*' === $character ) {
				if ( ! $star ) {
					$parts[] = '';
				}
				$star = true;
				continue;
			}
			$star  = false;
			$class = '[' === $character ? self::brackets( $characters, $at + 1 ) : null;
			++$others;
			if ( null !== $class ) {
				[ $part, $takes_all, $at ] = $class;
				$all                       = $all && $takes_all;
			} elseif ( '?' === $character ) {
				$part = '.';
			} else {
				if ( '\\' === $character && $at + 1 < $count ) {
					$character = $characters[ ++$at ];
				}
				$part = self::character( self::code( $character ) );
				$all  = false;
			}
			$parts[ count( $parts ) - 1 ] .= $part;
		}
		$last = count( $parts ) - 1;
		if ( 0 === $last ) {
			return [ '/\A' . $parts[0] . '\z/su', false ];
		}
		$middle = '';
		for ( $index = 1; $index < $last; $index++ ) {
			$middle .= '(?>.*?' . $parts[ $index ] . ')';
		}
		return [ '/\A' . $parts[0] . $middle . '.*' . $parts[ $last ] . '\z/su', $others <= 1 && $all ];
	}

	/**
	 * The expression of the brackets that start before a position of a name: one character
	 * among the characters and ranges between them, or, after "!" or "^", one that is none of
	 * them. A "]" right after the opening is one of the characters; a range whose end comes
	 * before its start holds none.
	 *
	 * @param list<string> $characters Characters of the name of the pattern.
	 * @param int          $at         Position after the "[".
	 * @return array{string, bool, int}|null The expression, whether it takes every character a name can hold, and the position of the closing "]"; null if no "]" closes the brackets.
	 */
	private static function brackets( array $characters, int $at ): ?array {
		$count   = count( $characters );
		$negated = $at < $count && ( '!' === $characters[ $at ] || '^' === $characters[ $at ] );
		if ( $negated ) {
			++$at;
		}
		$ranges = [];
		$first  = true;
		while ( $at < $count && ( $first || ']' !== $characters[ $at ] ) ) {
			$first        = false;
			[ $low, $at ] = self::member( $characters, $at );
			$high         = $low;
			if ( $at + 1 < $count && '-' === $characters[ $at ] && ']' !== $characters[ $at + 1 ] ) {
				[ $high, $at ] = self::member( $characters, $at + 1 );
			}
			if ( $low <= $high ) {
				$ranges[] = [ $low, $high ];
			}
		}
		if ( $at >= $count ) {
			return null;
		}
		if ( [] === $ranges ) {
			return [ $negated ? '.' : '(?!)', $negated, $at ];
		}
		$class = '';
		foreach ( $ranges as [ $low, $high ] ) {
			$class .= self::character( $low ) . '-' . self::character( $high );
		}
		return [ '[' . ( $negated ? '^' : '' ) . $class . ']', $negated ? ! self::meets( $ranges ) : self::covers( $ranges ), $at ];
	}

	/**
	 * One character between brackets, with "\\" taking the next one as it is.
	 *
	 * @param list<string> $characters Characters of the name of the pattern.
	 * @param int          $at         Position of the character.
	 * @return array{int, int} Its code point and the position after it.
	 */
	private static function member( array $characters, int $at ): array {
		if ( '\\' === $characters[ $at ] && $at + 1 < count( $characters ) ) {
			++$at;
		}
		return [ self::code( $characters[ $at ] ), $at + 1 ];
	}

	/**
	 * Whether ranges of code points hold every character that a name can hold.
	 *
	 * @param list<array{int, int}> $ranges Ranges.
	 * @return bool True if they do.
	 */
	private static function covers( array $ranges ): bool {
		usort( $ranges, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		foreach ( self::CHARACTERS as [ $low, $high ] ) {
			// The first code point of this span that no range has held so far.
			$next = $low;
			foreach ( $ranges as [ $from, $to ] ) {
				if ( $from <= $next && $to >= $next ) {
					$next = $to + 1;
				}
			}
			if ( $next <= $high ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether ranges of code points hold any character that a name can hold.
	 *
	 * @param list<array{int, int}> $ranges Ranges.
	 * @return bool True if they do.
	 */
	private static function meets( array $ranges ): bool {
		foreach ( $ranges as [ $from, $to ] ) {
			foreach ( self::CHARACTERS as [ $low, $high ] ) {
				if ( $from <= $high && $to >= $low ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The code point of one character of valid UTF-8.
	 *
	 * @param string $character Character.
	 * @return int Code point.
	 */
	private static function code( string $character ): int {
		return Utf8::ord( $character );
	}

	/**
	 * A character in an expression with the u flag, written so that it stands for itself.
	 *
	 * @param int $code Code point.
	 * @return string Expression.
	 */
	private static function character( int $code ): string {
		return sprintf( '\\x{%x}', $code );
	}
}
