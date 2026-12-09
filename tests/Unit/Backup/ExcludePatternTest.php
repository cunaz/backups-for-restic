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
	 * A warning fails the test: a list read past its end gives null with a warning, and the
	 * answer can then be right by chance.
	 */
	protected function setUp(): void {
		set_error_handler(
			static function ( int $level, string $message, string $file, int $line ): never {
				throw new \ErrorException( $message, 0, $level, $file, $line );
			}
		);
	}

	protected function tearDown(): void {
		restore_error_handler();
	}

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
		yield 'three stars, each part in order' => [ '*a*b*', '/xaxbx', true ];
		yield 'three stars, not without a part' => [ '*a*b*', '/xbx', false ];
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
		yield 'a byte that is no UTF-8, not the code point it is read as' => [ "caf\xe9", "/caf\u{10ffe9}", false ];
		yield 'a byte that is no UTF-8 in a name with a star, also the code point it is read as' => [ "caf\xe9*", "/caf\u{10ffe9}", true ];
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
		yield 'hyphen first' => [ '[-a]', '/-', true ];
		yield 'hyphen first, another byte' => [ '[-a]', '/b', false ];
		yield 'range backwards holds nothing' => [ '[z-a]', '/m', false ];
		yield 'range backwards, negated, holds everything' => [ '[!z-a]', '/m', true ];
		yield 'escaped closing bracket' => [ '[\\]]', '/]', true ];
		yield 'brackets without end stand for themselves' => [ '[abc', '/[abc', true ];
		yield 'brackets without end, not one byte' => [ '[abc', '/a', false ];
		yield 'brackets without end, the bracket last' => [ 'x[', '/x[', true ];
		yield 'brackets without end, a hyphen last' => [ 'x[a-', '/x[a-', true ];
		yield 'brackets without end, a backslash last' => [ 'x[a\\', '/x[a\\', true ];
		yield 'brackets whose closing bracket is escaped stand for themselves' => [ 'x[\\]', '/x[]', true ];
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
		yield 'double star in a pattern from the root' => [ '/srv/**/tmp', '/srv/a/b/tmp', true ];
		yield 'double star in a pattern from the root, below the folder' => [ '/srv/**/tmp', '/srv/tmp/a', true ];
		yield 'double star in a pattern from the root, not without the last name' => [ '/srv/**/tmp', '/srv/a/b', false ];
		yield 'double star in a pattern from the root, not elsewhere' => [ '/srv/**/tmp', '/var/srv/tmp', false ];
		yield 'double star first in a pattern from the root' => [ '/**/cache', '/srv/site/cache', true ];
		yield 'double star at the end of a relative pattern' => [ 'logs/**', '/srv/logs/a', true ];
		yield 'double star at the end of a relative pattern, the folder itself' => [ 'logs/**', '/srv/logs', true ];
		yield 'double star at the end of a relative pattern, a path of one name' => [ 'logs/**', '/logs', true ];
		yield 'double stars apart, the last one at the end' => [ 'logs/**/old/**', '/srv/logs/old/a', true ];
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

	/**
	 * Patterns and the root of three that each would leave out, or null.
	 *
	 * @return iterable<string, array{string, string|null}>
	 */
	public static function roots_left_out(): iterable {
		yield 'every name' => [ '*', '/srv/site' ];
		yield 'every name of one byte or more' => [ '?*', '/srv/site' ];
		yield 'one byte and any more, the other way' => [ '*?', '/srv/site' ];
		yield 'any bytes around one' => [ '*?*', '/srv/site' ];
		yield 'every name, from the root' => [ '/', '/srv/site' ];
		yield 'a folder above a root' => [ '/srv', '/srv/site' ];
		yield 'everything in a root' => [ '/srv/site/*', '/srv/site' ];
		yield 'everything in a root, as last names' => [ 'site/*', '/srv/site' ];
		yield 'everything in a root, below any folder' => [ 'site/**', '/srv/site' ];
		yield 'every character between brackets' => [ "[\u{1}-.0-\u{10ffff}]*", '/srv/site' ];
		yield 'every character between brackets, one alone first' => [ "[\u{1}\u{2}-.0-\u{10ffff}]*", '/srv/site' ];
		yield 'every character between brackets, in ranges that overlap' => [ "[\u{1}-.0-\u{100}\u{80}-\u{10ffff}]*", '/srv/site' ];
		yield 'every character between brackets, in ranges that overlap, out of order' => [ "[\u{1}-.\u{80}-\u{10ffff}0-\u{100}]*", '/srv/site' ];
		yield 'every character but NUL and slash, in brackets with a caret' => [ "[^\0]*", '/srv/site' ];
		yield 'a root inside another, by name' => [ 'wp-content', '/srv/site/wp-content' ];
		yield 'a folder between a root and the one inside it' => [ '/srv/site/wp-content', '/srv/site/wp-content' ];
		yield 'a root inside another, by last names' => [ 'wp-content/uploads', '/srv/site/wp-content/uploads' ];
		yield 'a root inside another, by a pattern of its name' => [ 'up*', '/srv/site/wp-content/uploads' ];
		yield 'the name of a root that lies inside no other' => [ 'site', null ];
		yield 'a folder above every root, by name' => [ 'srv', null ];
		yield 'names of one byte' => [ '?', null ];
		yield 'names of two bytes or more' => [ '??*', '/srv/site/wp-content' ];
		yield 'every name but those that start with a dot' => [ '[!.]*', '/srv/site/wp-content' ];
		yield 'names that start with a small letter' => [ '[a-z]*', '/srv/site/wp-content' ];
		yield 'every character between brackets but a control character' => [ "[\u{2}-.0-\u{10ffff}]*", '/srv/site/wp-content' ];
		yield 'every character between brackets but the last code point' => [ "[\u{1}-.0-\u{10fffe}]*", '/srv/site/wp-content' ];
		yield 'every character but one beyond ASCII' => [ "[!\u{e9}]*", '/srv/site/wp-content' ];
		yield 'every character but the first of a span' => [ '[!0]*', '/srv/site/wp-content' ];
		yield 'names of two characters or more that end with a dot' => [ '?*.', null ];
		yield 'a file name' => [ '*.php', null ];
		yield 'a folder deep inside' => [ '/srv/site/wp-content/uploads/cache', null ];
		yield 'the empty pattern' => [ '', null ];
	}

	/**
	 * @param string      $pattern Pattern.
	 * @param string|null $root    The root left out, or null.
	 */
	#[DataProvider( 'roots_left_out' )]
	public function test_a_pattern_names_the_root_it_would_leave_out( string $pattern, ?string $root ): void {
		self::assertSame( $root, ( new ExcludePattern( $pattern ) )->leaves_out( [ '/srv/site', '/srv/site/wp-content', '/srv/site/wp-content/uploads' ] ) );
	}

	/**
	 * The walk reaches a root inside another through the outermost one, and checks each folder
	 * between them: a pattern that matches one of them leaves out the root inside.
	 */
	public function test_a_root_inside_another_is_left_out_by_any_folder_between_them(): void {
		$roots = [ '/srv/site', '/srv/site/a/b/c' ];
		foreach ( [ 'a', '/srv/site/a', 'b', 'site/a/b', 'c', '/srv/site/a/b/c' ] as $pattern ) {
			self::assertSame( '/srv/site/a/b/c', ( new ExcludePattern( $pattern ) )->leaves_out( $roots ), $pattern );
		}
		self::assertNull( ( new ExcludePattern( 'srv' ) )->leaves_out( $roots ) );
		self::assertNull( ( new ExcludePattern( 'd' ) )->leaves_out( $roots ) );
		self::assertSame( '/srv/site/a/b/c', ( new ExcludePattern( 'b' ) )->leaves_out( [ '/srv/site/a/b/c', '/srv/site/a', '/srv/site' ] ), 'Whatever the order of the roots.' );
	}

	/**
	 * A root that lies inside no other is walked whatever a pattern says of it, also where
	 * another root lies higher up elsewhere or where its path starts with another root's path.
	 */
	public function test_a_root_inside_no_other_is_walked_whatever_a_pattern_says_of_it(): void {
		self::assertNull( ( new ExcludePattern( 'extra' ) )->leaves_out( [ '/srv/site', '/var/backup/extra' ] ) );
		self::assertNull( ( new ExcludePattern( 'files' ) )->leaves_out( [ '/srv/site', '/srv/site-old/files' ] ) );
		self::assertNull( ( new ExcludePattern( 'site-old' ) )->leaves_out( [ '/srv/site', '/srv/site-old/files' ] ) );
	}
}
