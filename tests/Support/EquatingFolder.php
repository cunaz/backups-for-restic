<?php
/**
 * A folder of a file system that takes several spellings for one name.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * The folder that BFR_TEST_EQUATING_DIR names: a folder of ext4 or f2fs with casefold, whose
 * folders take two spellings for one name where Unicode's full case folding and canonical
 * equivalence make them one, and leave out characters that Unicode ignores by default. The
 * folder above it is on the same file system and keeps every spelling apart, as the private
 * directory of a site can be while the site's own folders are casefolded. CI's unit jobs
 * prepare both (ci.yml, .github/actions/equating-folder); elsewhere the tests that need them
 * skip.
 *
 * As root, or as the owner of an empty folder on a file system made with casefold:
 * mkfs.ext4 -O casefold -E encoding=utf8, mount, mkdir folded, chattr +F folded.
 */
final class EquatingFolder {

	public const string VARIABLE = 'BFR_TEST_EQUATING_DIR';

	/**
	 * Creates a folder of its own inside the equating folder, which takes the equating rule from
	 * it, and a sibling of the equating folder for files whose names must stay apart. A test
	 * that has no such folder is skipped; one whose folder does not equate the spellings it
	 * relies on, or whose folder above does, fails.
	 *
	 * @param string $prefix Name of the test's folders.
	 * @return array{string, string} The equating folder, and the one that keeps spellings apart.
	 */
	public static function create( string $prefix ): array {
		$folder = getenv( self::VARIABLE );
		if ( ! is_string( $folder ) || '' === $folder ) {
			Assert::markTestSkipped( self::VARIABLE . ' names no folder of a file system that takes several spellings for one name (ext4 with casefold); CI\'s unit jobs prepare one.' );
		}
		Assert::assertDirectoryExists( $folder, self::VARIABLE . ' names no folder.' );
		$suffix   = '-' . bin2hex( random_bytes( 6 ) );
		$equating = $folder . '/bfr-' . $prefix . $suffix;
		$apart    = dirname( $folder ) . '/bfr-' . $prefix . $suffix;
		Assert::assertTrue( mkdir( $equating, 0700 ) && mkdir( $apart, 0700 ), 'The folders of the test could not be created.' );
		// The spellings that the tests rely on: full case folding, canonical equivalence and a
		// character that Unicode ignores by default.
		foreach ( [ [ 'straße', 'STRASSE' ], [ "caf\u{e9}", "cafe\u{301}" ], [ 'photo', "pho\u{ad}to" ] ] as [ $name, $alias ] ) {
			Assert::assertTrue( touch( $equating . '/' . $name ) && touch( $apart . '/' . $name ) );
			clearstatcache();
			Assert::assertFileExists( $equating . '/' . $alias, self::VARIABLE . ' names a folder that keeps ' . json_encode( $name ) . ' and ' . json_encode( $alias ) . ' apart.' );
			Assert::assertFileDoesNotExist( $apart . '/' . $alias, 'The folder above ' . self::VARIABLE . ' takes ' . json_encode( $name ) . ' for ' . json_encode( $alias ) . '.' );
			Assert::assertSame( [ $name ], array_values( array_diff( (array) scandir( $equating ), [ '.', '..' ] ) ), 'The folder lists another spelling than the one it was given.' );
			unlink( $equating . '/' . $name );
			unlink( $apart . '/' . $name );
		}
		Assert::assertSame( lstat( $equating )['dev'] ?? null, lstat( $apart )['dev'] ?? null, 'The folder above ' . self::VARIABLE . ' is on another file system.' );
		return [ $equating, $apart ];
	}

	/**
	 * Removes the test's folders.
	 *
	 * @param string ...$folders Folders that create() returned.
	 */
	public static function remove( string ...$folders ): void {
		foreach ( $folders as $folder ) {
			TempDir::remove( $folder );
		}
	}
}
