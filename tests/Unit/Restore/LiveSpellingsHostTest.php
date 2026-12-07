<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\LiveSpellings;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The live writer's name index against the worker's clock (LiveSpellings): which listing it keeps
 * and for how long, what it learns from the writer's own changes, and how many names it keeps across
 * folders. A folder's change time is a whole second; a listing that began a margin of a quarter
 * second after that second ended is kept while the folder's identity holds, and a wide folder's
 * listing within that second only until it and the margin have passed. A folder counts its two dot
 * entries among its names.
 *
 * Each test runs in a process of its own, whose worker clock is the time that the test sets
 * (tests/Fixtures/restore-file-host.php): the file system's clock cannot be set, and only so is
 * every boundary of a quarter second met exactly.
 */
final class LiveSpellingsHostTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		$this->root = TempDir::create( 'live-spellings-host' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/** Sets the time that the worker's clock shows in this process to the microsecond. */
	private static function now( float $time ): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/restore-file-host.php';
		// Infection ends a mutant's PHPUnit process at its timeout, but not this process of the
		// test's own: a loop that a mutant makes endless ends here after 10 s of CPU time.
		set_time_limit( 10 );
		$GLOBALS['backups_for_restic_file_host']['microtime'] = $time;
	}

	/** A folder with the given number of files, named f0, f1 and so on. */
	private function folder( string $name, int $files ): string {
		$folder = $this->root . '/' . $name;
		mkdir( $folder );
		for ( $number = 0; $number < $files; ++$number ) {
			touch( $folder . '/f' . $number );
		}
		return $folder;
	}

	/** The second of a folder's last change. */
	private static function changed( string $folder ): int {
		clearstatcache();
		return (int) filectime( $folder );
	}

	/** A time at which the last change of every folder lies more than its second and the margin back. */
	private static function settled( string ...$folders ): float {
		return max( array_map( self::changed( ... ), $folders ) ) + 2.0;
	}

	#[RunInSeparateProcess]
	public function test_a_kept_listing_lasts_from_the_folder_s_change_second_and_the_margin(): void {
		$wide   = $this->folder( 'wide', 5 );
		$narrow = $this->folder( 'narrow', 1 );
		$edge   = $this->folder( 'edge', 2 );
		// Folders of more than four names, the dot entries included, are wide.
		$index = new LiveSpellings( 100, 4 );

		// A wide folder listed within the second of its last change is kept until that second and
		// the margin have passed, and then listed again.
		$second = self::changed( $wide );
		self::now( $second + 0.5 );
		self::assertTrue( $index->unique( $wide, 'f0' ) );
		self::now( $second + 1.0 );
		self::assertTrue( $index->unique( $wide, 'f0' ) );
		self::assertSame( 1, $index->listings( $wide ) );
		self::now( $second + 1 + LiveSpellings::CLOCK_MARGIN );
		self::assertTrue( $index->unique( $wide, 'f0' ) );
		self::assertSame( 2, $index->listings( $wide ) );
		// That listing began once the margin had passed: it is kept while the folder is as it was.
		self::now( $second + 1000.0 );
		self::assertFalse( $index->unique( $wide, 'F0' ) );
		self::assertSame( 2, $index->listings( $wide ) );

		// A narrow folder is kept only from a listing that began once that second and the margin
		// had passed, not a moment before.
		$second = self::changed( $narrow );
		self::now( $second + 1.0 );
		self::assertTrue( $index->unique( $narrow, 'f0' ) );
		self::assertTrue( $index->unique( $narrow, 'f0' ) );
		self::assertSame( 2, $index->listings( $narrow ) );
		self::now( $second + 1 + LiveSpellings::CLOCK_MARGIN );
		self::assertTrue( $index->unique( $narrow, 'f0' ) );
		self::assertTrue( $index->unique( $narrow, 'f0' ) );
		self::assertSame( 3, $index->listings( $narrow ) );

		// A folder of four names is not wide: a listing within its change second is not kept.
		$second = self::changed( $edge );
		self::now( $second + 0.5 );
		self::assertTrue( $index->unique( $edge, 'f0' ) );
		self::assertTrue( $index->unique( $edge, 'f0' ) );
		self::assertSame( 2, $index->listings( $edge ) );
	}

	#[RunInSeparateProcess]
	public function test_the_writer_s_own_changes_are_learned_only_in_a_wide_folder_whose_change_time_shows_them(): void {
		$wide    = $this->folder( 'wide', 5 );
		$unmoved = $this->folder( 'unmoved', 5 );
		$narrow  = $this->folder( 'narrow', 2 );
		$index   = new LiveSpellings( 100, 4 );
		$settled = self::settled( $wide, $unmoved, $narrow );
		self::now( $settled );
		foreach ( [ $wide, $unmoved, $narrow ] as $folder ) {
			self::assertTrue( $index->unique( $folder, 'f0' ) );
		}

		// The writer adds a name to the wide folder: the index learns it, and trusts the folder
		// until the second of that change and the margin have passed.
		touch( $wide . '/new' );
		$second = self::changed( $wide );
		self::now( $second + 0.5 );
		$index->changed( $wide . '/new', true );
		self::assertTrue( $index->unique( $wide, 'new' ) );
		self::assertFalse( $index->unique( $wide, 'NEW' ) );
		self::assertSame( 1, $index->listings( $wide ) );
		self::now( $second + 1 + LiveSpellings::CLOCK_MARGIN );
		self::assertTrue( $index->unique( $wide, 'new' ) );
		self::assertSame( 2, $index->listings( $wide ) );

		// A wide folder that looks settled right after the writer's change, as where the change
		// time does not move with it, shows no other process's change either: it is listed again.
		touch( $unmoved . '/new' );
		self::now( self::changed( $unmoved ) + 2.0 );
		$index->changed( $unmoved . '/new', true );
		self::assertTrue( $index->unique( $unmoved, 'new' ) );
		self::assertSame( 2, $index->listings( $unmoved ) );

		// A folder of four names is listed again after each of the writer's changes.
		touch( $narrow . '/new' );
		self::now( self::changed( $narrow ) + 0.5 );
		$index->changed( $narrow . '/new', true );
		self::assertTrue( $index->unique( $narrow, 'new' ) );
		self::assertSame( 2, $index->listings( $narrow ) );
	}

	#[RunInSeparateProcess]
	public function test_the_index_keeps_no_more_names_than_its_room_across_folders(): void {
		// Room for six names: two folders of three (one file and the two dot entries) fit exactly,
		// a third takes the place of the one used least recently.
		$a = $this->folder( 'a', 1 );
		$b = $this->folder( 'b', 1 );
		$c = $this->folder( 'c', 1 );
		self::now( self::settled( $a, $b, $c ) );
		$index = new LiveSpellings( 6, 100 );
		$index->unique( $a, 'f0' );
		$index->unique( $b, 'f0' );
		$index->unique( $a, 'f0' );
		self::assertSame( [ 1, 1 ], [ $index->listings( $a ), $index->listings( $b ) ] );
		$index->unique( $c, 'f0' );
		$index->unique( $a, 'f0' );
		self::assertSame( 1, $index->listings( $a ), 'The folder used last stays.' );
		$index->unique( $b, 'f0' );
		self::assertSame( 2, $index->listings( $b ), 'The folder used least recently was dropped.' );
		$index->unique( $a, 'f0' );
		self::assertSame( 1, $index->listings( $a ) );

		// A dropped folder gives its names back: room for eight, folders of five and two names,
		// then two of two and three, which fit beside the second once the first is dropped.
		$p     = $this->folder( 'p', 3 );
		$q     = $this->folder( 'q', 0 );
		$r     = $this->folder( 'r', 0 );
		$s     = $this->folder( 's', 1 );
		$index = new LiveSpellings( 8, 100 );
		self::now( self::settled( $p, $q, $r, $s ) );
		foreach ( [ $p, $q, $r, $s, $q ] as $folder ) {
			$index->unique( $folder, 'f0' );
		}
		self::assertSame( [ 1, 1, 1, 1 ], [ $index->listings( $p ), $index->listings( $q ), $index->listings( $r ), $index->listings( $s ) ] );

		// A folder that changed is listed again in its own place: room for seven, two folders of
		// three, and one of them grows to four.
		$first  = $this->folder( 'first', 1 );
		$second = $this->folder( 'second', 1 );
		self::now( self::settled( $first, $second ) );
		$index = new LiveSpellings( 7, 100 );
		$index->unique( $first, 'f0' );
		$index->unique( $second, 'f0' );
		// A name more, and the folder's modification time of its own, as a change in a later
		// second gives it: on a file system whose folders keep their size, the times alone
		// change the folder's identity, and they count whole seconds.
		touch( $second . '/f1' );
		touch( $second, self::changed( $second ) + 10 );
		self::now( self::settled( $first, $second ) + 10 );
		$index->unique( $second, 'f0' );
		$index->unique( $first, 'f0' );
		self::assertSame( [ 1, 2 ], [ $index->listings( $first ), $index->listings( $second ) ] );

		// A folder of exactly as many names as the room is kept.
		$full  = $this->folder( 'full', 1 );
		$index = new LiveSpellings( 3, 100 );
		self::now( self::settled( $full ) );
		$index->unique( $full, 'f0' );
		$index->unique( $full, 'f0' );
		self::assertSame( 1, $index->listings( $full ) );
	}

	#[RunInSeparateProcess]
	public function test_a_kept_listing_of_two_spellings_of_a_name_refuses_both(): void {
		$folder = $this->folder( 'logos', 0 );
		touch( $folder . '/Logo' );
		touch( $folder . '/logo' );
		clearstatcache();
		if ( 2 !== count( (array) glob( $folder . '/[Ll]ogo' ) ) ) {
			self::markTestSkipped( 'This file system folds the case of names.' );
		}
		$index = new LiveSpellings();
		self::now( self::settled( $folder ) );
		self::assertTrue( $index->unique( $folder, 'other' ) );
		foreach ( [ 'Logo', 'logo', 'LOGO' ] as $name ) {
			self::assertFalse( $index->unique( $folder, $name ), $name );
		}
		self::assertSame( 1, $index->listings( $folder ) );
	}

	#[RunInSeparateProcess]
	public function test_the_names_that_the_writer_adds_replaces_or_removes_count_against_the_room(): void {
		// Room for seven names, and a wide folder of five, the dot entries included.
		$folder = $this->folder( 'wide', 3 );
		$index  = new LiveSpellings( 7, 2 );
		self::now( self::settled( $folder ) );
		self::assertTrue( $index->unique( $folder, 'f0' ) );
		// The writer's changes follow, all half a second after the first one's change second.
		touch( $folder . '/n1' );
		self::now( self::changed( $folder ) + 0.5 );
		$index->changed( $folder . '/n1', true );
		// A replacement of a name that is there adds none.
		file_put_contents( $folder . '/n1.new', 'replacement' );
		rename( $folder . '/n1.new', $folder . '/n1' );
		$index->changed( $folder . '/n1', true );
		touch( $folder . '/n2' );
		$index->changed( $folder . '/n2', true );
		// Seven names, as many as the room: the folder is kept.
		self::assertTrue( $index->unique( $folder, 'n2' ) );
		self::assertSame( 1, $index->listings( $folder ) );
		unlink( $folder . '/n1' );
		$index->changed( $folder . '/n1', false );
		touch( $folder . '/n3' );
		$index->changed( $folder . '/n3', true );
		self::assertTrue( $index->unique( $folder, 'n3' ) );
		self::assertTrue( $index->unique( $folder, 'n1' ) );
		self::assertSame( 1, $index->listings( $folder ) );
		// An eighth name: the folder is dropped and listed again.
		touch( $folder . '/n4' );
		$index->changed( $folder . '/n4', true );
		self::assertTrue( $index->unique( $folder, 'n4' ) );
		self::assertSame( 2, $index->listings( $folder ) );
	}

	#[RunInSeparateProcess]
	public function test_a_second_spelling_of_a_name_that_the_writer_adds_refuses_both(): void {
		$other = $this->folder( 'other', 3 );
		$index = new LiveSpellings( 100, 2 );
		self::now( self::settled( $other ) );
		self::assertTrue( $index->unique( $other, 'f0' ) );
		touch( $other . '/n0' );
		touch( $other . '/N0' );
		clearstatcache();
		if ( 2 !== count( (array) glob( $other . '/[Nn]0' ) ) ) {
			self::markTestSkipped( 'This file system folds the case of names.' );
		}
		self::now( self::changed( $other ) + 0.5 );
		$index->changed( $other . '/n0', true );
		$index->changed( $other . '/N0', true );
		self::assertFalse( $index->unique( $other, 'n0' ) );
		self::assertFalse( $index->unique( $other, 'N0' ) );
		self::assertSame( 1, $index->listings( $other ) );
	}
}
