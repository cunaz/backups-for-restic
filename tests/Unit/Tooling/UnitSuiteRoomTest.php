<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The room of the unit suite (tests/bootstrap-unit.php) holds in each of its processes: in the
 * one that runs the suite, and in the one of a test that runs by itself, whether that process
 * starts with nothing or with the files of its parent loaded again.
 *
 * In all three PHPUnit applies the 128M of phpunit.xml.dist first and loads the bootstrap after
 * it. For the last kind that needs the bootstrap to keep itself out of the files that are loaded
 * again: they come before the 128M, and a file that counts as loaded is not loaded a second time.
 */
final class UnitSuiteRoomTest extends TestCase {

	/** The limit that tests/bootstrap-unit.php gives a process of the unit suite, in bytes. */
	private const int ROOM = 268435456;

	public function test_the_process_of_the_suite_has_the_room(): void {
		// Not less: a test before this one may have left its process a wider limit, which is not
		// what is asked here.
		self::assertGreaterThanOrEqual( self::ROOM, self::limit() );
	}

	#[RunInSeparateProcess]
	public function test_a_test_in_a_process_of_its_own_has_the_room(): void {
		self::assertSame( self::ROOM, self::limit() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( true )]
	public function test_a_test_in_a_process_of_its_own_that_preserves_the_global_state_has_the_room(): void {
		self::assertContains( dirname( __DIR__, 2 ) . '/bootstrap.php', get_included_files(), 'The files of the parent process were loaded again.' );
		self::assertSame( self::ROOM, self::limit() );
	}

	/**
	 * PHP's memory limit in bytes.
	 */
	private static function limit(): int {
		return ini_parse_quantity( (string) ini_get( 'memory_limit' ) );
	}
}
