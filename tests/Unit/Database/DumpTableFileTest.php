<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Dump\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The name of a table's file in spool/database/: at most the 255 bytes that filesystems take,
 * whatever the table's name, and the same as before for every name whose file name fits.
 */
final class DumpTableFileTest extends TestCase {

	private static function file( string $name ): string {
		return ( new Table( $name, '', [], null, [] ) )->file();
	}

	public function test_a_name_whose_file_name_fits_keeps_it(): void {
		self::assertSame( '010-wp_posts.sql', self::file( 'wp_posts' ) );
		self::assertSame( '010-wp_a%2Eb%7Ec.sql', self::file( 'wp_a.b~c' ), 'A tilde of the name is encoded.' );
		// 11 bytes and six for each Cyrillic letter: 40 of them make 251 bytes.
		$name = 'wp_' . str_repeat( 'ж', 40 );
		self::assertSame( '010-' . rawurlencode( $name ) . '.sql', self::file( $name ) );
		self::assertSame( 251, strlen( self::file( $name ) ) );
	}

	/** @return iterable<string, array{string}> */
	public static function long_names(): iterable {
		yield '41 Cyrillic letters, 257 bytes encoded' => [ 'wp_' . str_repeat( 'ж', 41 ) ];
		yield '61 Cyrillic letters, as MySQL takes them' => [ 'wp_' . str_repeat( 'ж', 61 ) ];
		yield '61 CJK characters' => [ 'wp_' . str_repeat( '内', 61 ) ];
		yield 'letters of three widths' => [ 'wp_' . str_repeat( 'aжहद', 15 ) ];
	}

	/**
	 * Before, such a name gave a file name of more than 255 bytes, so that no restore of the whole
	 * snapshot could stage the database directory.
	 *
	 * @param string $name Table name.
	 */
	#[DataProvider( 'long_names' )]
	public function test_a_long_name_keeps_its_characters_as_far_as_they_fit_and_a_hash_of_the_whole( string $name ): void {
		$file = self::file( $name );
		self::assertLessThanOrEqual( 255, strlen( $file ) );
		self::assertSame( 1, preg_match( '/\A010-([A-Za-z0-9_$%-]+)~([0-9a-f]{32})\.sql\z/', $file, $parts ), $file );
		self::assertSame( substr( hash( 'sha256', $name ), 0, 32 ), $parts[2] );
		$kept = rawurldecode( $parts[1] );
		self::assertTrue( mb_check_encoding( $kept, 'UTF-8' ), 'The name is cut between its characters.' );
		self::assertStringStartsWith( $kept, $name );
		self::assertGreaterThan( 255 - 37 - 4 - 9, strlen( $parts[1] ), 'As many characters as fit are kept.' );
		self::assertSame( $file, self::file( $name ), 'The same name gives the same file.' );
	}

	public function test_two_long_names_that_differ_only_after_the_cut_get_two_files(): void {
		$prefix = 'wp_' . str_repeat( 'ж', 59 );
		self::assertNotSame( self::file( $prefix . 'аб' ), self::file( $prefix . 'ба' ) );
	}

	public function test_a_name_that_is_not_utf8_is_cut_between_its_bytes(): void {
		$file = self::file( 'wp_' . str_repeat( "\xff", 100 ) );
		self::assertLessThanOrEqual( 255, strlen( $file ) );
		self::assertStringStartsWith( '010-wp_%FF%FF', $file );
	}
}
