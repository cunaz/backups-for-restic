<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Backup;

use BackupsForRestic\Backup\ExcludePattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The meaning of an exclude pattern (docs/02-architecture.md §6.1, issue #92): names cut at
 * "/", each compared character by character with one name of a path, the same on every server.
 */
final class ExcludePatternTest extends TestCase {

	/**
	 * Patterns, paths and whether the pattern matches the path.
	 *
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function patterns_and_paths(): iterable {
		yield 'name anywhere' => [ 'cache', '/srv/site/wp-content/cache', true ];
		yield 'name, only whole' => [ 'cache', '/srv/site/wp-content/cache2', false ];
		yield 'name, not what lies below it' => [ 'cache', '/srv/site/cache/page.html', false ];
		yield 'from the root, the path' => [ '/srv/site/tmp', '/srv/site/tmp', true ];
		yield 'from the root, below it' => [ '/srv/site/tmp', '/srv/site/tmp/a/b', true ];
		yield 'from the root, not a longer name' => [ '/srv/site/tmp', '/srv/site/tmp2', false ];
		yield 'from the root, not elsewhere' => [ '/srv/site/tmp', '/srv/other/srv/site/tmp', false ];
		yield 'slashes repeated and trailing' => [ '//srv//site/tmp//', '/srv/site/tmp/x', true ];
		yield 'last names' => [ 'site/tmp', '/srv/site/tmp', true ];
		yield 'last names, not a part of a name' => [ 'site/tmp', '/srv/mysite/tmp', false ];
		yield 'star within a name' => [ '*.log', '/srv/a.log', true ];
		yield 'star, not across a slash' => [ '/srv/*.log', '/srv/logs/a.log', false ];
		yield 'star, also a leading dot' => [ '*', '/srv/.htaccess', true ];
		yield 'stars and parts' => [ 'a*b*c', '/aXbYc', true ];
		yield 'stars and parts, out of order' => [ 'a*b*c', '/acb', false ];
		yield 'stars and parts, the last one at the end' => [ 'a*bc', '/abcbc', true ];
		yield 'stars and parts, the last one not at the end' => [ 'a*bc', '/abcb', false ];
		yield 'question mark, one character' => [ 'a?c', '/abc', true ];
		yield 'question mark, not none' => [ 'a?c', '/ac', false ];
		yield 'question mark, a character of two bytes' => [ 'caf?.jpg', "/caf\u{e9}.jpg", true ];
		yield 'question marks, not two for one character' => [ 'caf??.jpg', "/caf\u{e9}.jpg", false ];
		yield 'question mark, a character of four bytes' => [ '?', "/\u{1f600}", true ];
		yield 'star, bytes that are no UTF-8' => [ '*.log', "/caf\xe9.log", true ];
		yield 'question mark, a byte that is no UTF-8' => [ '?', "/\xff", true ];
		yield 'question marks, a byte that is no UTF-8 and a letter' => [ '??', "/\xc3x", true ];
		yield 'question mark, not a byte that is no UTF-8 and a letter' => [ '?', "/\xc3x", false ];
		yield 'a byte that is no UTF-8, as itself' => [ "caf\xe9", "/caf\xe9", true ];
		yield 'a byte that is no UTF-8, not another one' => [ "caf\xe9", "/caf\xe8", false ];
		yield 'a byte that is no UTF-8, not the character of that code point' => [ "caf\xe9*", "/caf\u{e9}", false ];
		yield 'range of characters beyond ASCII' => [ "[\u{e0}-\u{ff}]", "/\u{e9}", true ];
		yield 'range of characters beyond ASCII, not a letter of ASCII' => [ "[\u{e0}-\u{ff}]", '/e', false ];
		yield 'brackets, a character of two bytes' => [ "[!\u{e9}]", "/\u{e9}", false ];
		yield 'brackets, a byte that is no UTF-8 is none of the characters' => [ "[!\u{e9}]", "/\xe9", true ];
		yield 'brackets' => [ '[abc]', '/b', true ];
		yield 'brackets, another byte' => [ '[abc]', '/d', false ];
		yield 'range' => [ 'v[0-9]', '/v7', true ];
		yield 'range, outside' => [ 'v[0-9]', '/vx', false ];
		yield 'brackets with an exclamation mark' => [ '[!0-9]*', '/x1', true ];
		yield 'brackets with an exclamation mark, a byte among them' => [ '[!0-9]*', '/1x', false ];
		yield 'brackets with a caret' => [ '[^0-9]*', '/x1', true ];
		yield 'closing bracket first' => [ '[]a]', '/]', true ];
		yield 'closing bracket first after the exclamation mark' => [ '[!]a]', '/]', false ];
		yield 'closing bracket first after the exclamation mark, another byte' => [ '[!]a]', '/b', true ];
		yield 'hyphen last' => [ '[a-]', '/-', true ];
		yield 'range backwards holds nothing' => [ '[z-a]', '/m', false ];
		yield 'range backwards, negated, holds everything' => [ '[!z-a]', '/m', true ];
		yield 'escaped closing bracket' => [ '[\\]]', '/]', true ];
		yield 'brackets without end stand for themselves' => [ '[abc', '/[abc', true ];
		yield 'brackets without end, not one byte' => [ '[abc', '/a', false ];
		yield 'no character classes' => [ '[[:digit:]]', '/1', false ];
		yield 'escaped star' => [ '\\*', '/*', true ];
		yield 'escaped star, not another name' => [ '\\*', '/a', false ];
		yield 'escaped question mark' => [ 'a\\?', '/a?', true ];
		yield 'escaped question mark, not another byte' => [ 'a\\?', '/ab', false ];
		yield 'backslash at the end stands for itself' => [ 'a\\', '/a\\', true ];
		yield 'double star, none' => [ 'uploads/**/tmp', '/srv/uploads/tmp', true ];
		yield 'double star, several' => [ 'uploads/**/tmp', '/srv/uploads/a/b/tmp', true ];
		yield 'double star, not the end' => [ 'uploads/**/tmp', '/srv/uploads/a/tmp2', false ];
		yield 'double star at the start of a relative pattern' => [ '**/node_modules', '/node_modules', true ];
		yield 'double star at the end of a pattern from the root' => [ '/srv/**', '/srv/a/b', true ];
		yield 'double star at the end of a pattern from the root, not elsewhere' => [ '/srv/**', '/var/srv', false ];
		yield 'double star at the end of a relative pattern' => [ 'logs/**', '/srv/logs/a', true ];
		yield 'double star at the end of a relative pattern, the folder itself' => [ 'logs/**', '/srv/logs', true ];
		yield 'double stars in a row' => [ 'a/**/**/b', '/a/x/b', true ];
		yield 'double star alone' => [ '**', '/srv', true ];
		yield 'double star within a name is a star' => [ 'a**b', '/aXYb', true ];
		yield 'the root alone' => [ '/', '/srv', true ];
		yield 'the empty pattern' => [ '', '/srv', false ];
		yield 'a NUL byte' => [ "a\0", '/a', false ];
		yield 'a NUL byte between brackets' => [ "[!\0]", '/a', true ];
	}

	/**
	 * @param string $pattern Pattern.
	 * @param string $path    Path.
	 * @param bool   $matches Whether the pattern matches the path.
	 */
	#[DataProvider( 'patterns_and_paths' )]
	public function test_a_pattern_matches_what_its_documentation_says( string $pattern, string $path, bool $matches ): void {
		self::assertSame( $matches, ( new ExcludePattern( $pattern ) )->matches( $path ) );
	}

	/**
	 * fnmatch() answered differently with the locale and the C library; the comparison here
	 * gives the same answers with any LC_CTYPE.
	 */
	public function test_the_answers_do_not_depend_on_the_locale(): void {
		$before = (string) setlocale( LC_CTYPE, '0' );
		$cases  = iterator_to_array( self::patterns_and_paths() );
		try {
			foreach ( [ 'C', 'C.UTF-8', 'POSIX' ] as $locale ) {
				if ( false === setlocale( LC_CTYPE, $locale ) ) {
					continue;
				}
				foreach ( $cases as $label => [ $pattern, $path, $matches ] ) {
					self::assertSame( $matches, ( new ExcludePattern( $pattern ) )->matches( $path ), $locale . ': ' . $label );
				}
			}
		} finally {
			setlocale( LC_CTYPE, $before );
		}
	}

	/**
	 * A name with many stars takes time in proportion to the name compared, not one try for
	 * every way of splitting it, which would not end.
	 */
	public function test_many_stars_take_time_in_proportion_to_the_name(): void {
		$pattern = new ExcludePattern( str_repeat( '*a', 40 ) . '*b' );
		$started = hrtime( true );
		self::assertFalse( $pattern->matches( '/' . str_repeat( 'a', 255 ) ) );
		self::assertSame( PREG_NO_ERROR, preg_last_error() );
		self::assertTrue( $pattern->matches( '/' . str_repeat( 'a', 200 ) . 'b' ) );
		self::assertLessThan( 1e9, hrtime( true ) - $started );
	}

	public function test_a_literal_path_matches_itself_whatever_it_holds(): void {
		$path    = '/srv/a*b/[x]/c?d\\e/[!y]';
		$pattern = new ExcludePattern( ExcludePattern::literal( $path ) );
		self::assertTrue( $pattern->matches( $path ) );
		self::assertTrue( $pattern->matches( $path . '/below' ) );
		self::assertFalse( $pattern->matches( '/srv/aXb/[x]/c?d\\e/[!y]' ) );
		self::assertFalse( $pattern->matches( '/srv/a*b/x/c?d\\e/[!y]' ) );
		self::assertFalse( $pattern->matches( '/srv/a*b/[x]/cXd\\e/[!y]' ) );
		self::assertFalse( $pattern->matches( '/srv/a*b/[x]/c?d\\e/z' ) );
	}
}
