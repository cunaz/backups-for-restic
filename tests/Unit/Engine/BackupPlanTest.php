<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Exception\InvalidArgument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The roots of a backup after normalizing: clean, distinct, none inside another, in byte order.
 */
final class BackupPlanTest extends TestCase {

	/**
	 * Bytes that names are made of in the generated sets: several sort below "/" (0x2f), so that
	 * a sibling such as "a-" or "a." sorts between "a" and "a/b" in plain byte order.
	 */
	private const array BYTES = [ 'a', 'b', '-', '.', ' ', '!', "\x01", '0', '~', "\x7f", "\xc3\xa4", "\xff" ];

	/** @return iterable<string, array{list<string>, list<string>}> */
	public static function root_sets(): iterable {
		// The example of issue #92: "/var/www/wp-content" sorts between the other two.
		yield 'sibling with a hyphen between a root and its child' => [ [ '/var/www/wp', '/var/www/wp-content', '/var/www/wp/uploads' ], [ '/var/www/wp', '/var/www/wp-content' ] ];
		yield 'sibling with a dot' => [ [ '/srv/site/uploads', '/srv/site.old', '/srv/site' ], [ '/srv/site', '/srv/site.old' ] ];
		yield 'sibling with a space and a control byte' => [ [ '/a/b', "/a\x01", '/a ', '/a', '/a/b/c' ], [ '/a', "/a\x01", '/a ' ] ];
		yield 'child listed before its parent' => [ [ '/site/wp-content/uploads', '/site/wp-content', '/site' ], [ '/site' ] ];
		yield 'unclean spellings of one path' => [ [ '/site//wp/', '/site/./wp', '/site/x/../wp' ], [ '/site/wp' ] ];
		yield 'a name that only starts like its neighbour' => [ [ '/site/wp', '/site/wpx/y', '/site/wp/y' ], [ '/site/wp', '/site/wpx/y' ] ];
	}

	/**
	 * Issue #92: the paths were sorted as plain strings and each one compared with the last kept
	 * path only, so "/var/www/wp/uploads" met "/var/www/wp-content" instead of its parent and
	 * stayed. The snapshot then listed it as a path of its own beside its parent.
	 *
	 * @param list<string> $paths    Roots as configured.
	 * @param list<string> $expected Roots after normalizing.
	 */
	#[DataProvider( 'root_sets' )]
	public function test_a_root_inside_another_is_dropped_whatever_sorts_between_them( array $paths, array $expected ): void {
		self::assertSame( $expected, BackupPlan::normalize( $paths ) );
		self::assertSame( $expected, ( new BackupPlan( $paths ) )->paths );
	}

	/**
	 * A property over generated sets of roots: after normalizing, no root lies inside another or
	 * repeats one, every configured root lies inside or at a kept one, every kept root was
	 * configured, and the kept roots are in byte order. The sets nest roots, give them siblings
	 * whose names go on with a byte below "/", and spell some of them with extra slashes.
	 */
	public function test_after_normalizing_no_root_lies_inside_another_whatever_bytes_the_names_hold(): void {
		$random = new Randomizer( new Mt19937( 92 ) );
		$nested = 0;
		for ( $round = 0; $round < 3000; $round++ ) {
			$paths = [];
			for ( $count = $random->getInt( 1, 8 ); $count > 0; $count-- ) {
				$base    = [] === $paths ? '' : $paths[ $random->getInt( 0, count( $paths ) - 1 ) ];
				$paths[] = match ( '' === $base ? 0 : $random->getInt( 0, 2 ) ) {
					0       => self::names( $random, $random->getInt( 1, 3 ) ),
					// Below an earlier root.
					1       => rtrim( $base, '/' ) . self::names( $random, $random->getInt( 1, 2 ) ),
					// Beside it: its last name goes on.
					default => rtrim( $base, '/' ) . self::BYTES[ $random->getInt( 0, count( self::BYTES ) - 1 ) ],
				};
				if ( 0 === $random->getInt( 0, 4 ) ) {
					$last           = count( $paths ) - 1;
					$paths[ $last ] = str_replace( '/', '//', $paths[ $last ] ) . '/';
				}
			}
			$clean = array_map( self::clean( ... ), $paths );
			$kept  = BackupPlan::normalize( $paths );
			$set   = json_encode( array_map( 'bin2hex', $paths ) );
			foreach ( $kept as $i => $root ) {
				foreach ( $kept as $j => $other ) {
					self::assertFalse( $i !== $j && ( $root === $other || str_starts_with( $root, $other . '/' ) ), 'A kept root lies inside or at another: ' . $set );
				}
				self::assertContains( $root, $clean, 'A kept root was not configured: ' . $set );
			}
			foreach ( $clean as $root ) {
				$covered = false;
				foreach ( $kept as $other ) {
					$covered = $covered || $root === $other || str_starts_with( $root, $other . '/' );
				}
				self::assertTrue( $covered, 'A configured root is lost: ' . $set );
			}
			$sorted = $kept;
			sort( $sorted, SORT_STRING );
			self::assertSame( $sorted, $kept, 'The kept roots are not in byte order: ' . $set );
			$nested += count( array_unique( $clean ) ) - count( $kept );
		}
		// The generator must reach the case at all: many configured roots were inside others.
		self::assertGreaterThan( 1000, $nested );
	}

	/** @return iterable<string, array{string}> */
	public static function refused_paths(): iterable {
		yield 'relative' => [ 'site/wp' ];
		yield 'file system root' => [ '/' ];
		yield 'file system root reached by parents' => [ '/site/../..' ];
		yield 'NUL byte' => [ "/site\0" ];
	}

	#[DataProvider( 'refused_paths' )]
	public function test_a_root_that_is_not_an_absolute_path_below_the_file_system_root_is_refused( string $path ): void {
		$this->expectException( InvalidArgument::class );
		BackupPlan::normalize( [ '/site', $path ] );
	}

	/**
	 * A path of generated names.
	 *
	 * @param Randomizer $random Source.
	 * @param int        $depth  Number of names.
	 */
	private static function names( Randomizer $random, int $depth ): string {
		$path = '';
		for ( ; $depth > 0; $depth-- ) {
			$name = '';
			for ( $length = $random->getInt( 1, 2 ); $length > 0; $length-- ) {
				$name .= self::BYTES[ $random->getInt( 0, count( self::BYTES ) - 1 ) ];
			}
			// A name of dots alone would be a step up or none, which the cases above cover.
			$path .= '/' . ( '' === trim( $name, '.' ) ? 'd' . $name : $name );
		}
		return $path;
	}

	/**
	 * The path without empty names, as the generated paths have no "." or ".." names.
	 *
	 * @param string $path Generated path.
	 */
	private static function clean( string $path ): string {
		return '/' . implode( '/', array_filter( explode( '/', $path ), static fn ( string $name ): bool => '' !== $name ) );
	}
}
