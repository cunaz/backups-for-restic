<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\DiskFilePlan;
use BackupsForRestic\Restore\KeptList;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The list of kept entries across its page boundaries and at its limits: the index slots of full
 * pages, a retry at a boundary, a seal after an earlier seal, a list of more than sixty pages,
 * the largest page, and counted page versions that do not hold what their names count. See
 * KeptListTest for the invariants and the stops at every write.
 */
final class KeptListPagesTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'kept-list-pages' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * A kept entry.
	 *
	 * @return array<string, mixed>
	 */
	private static function row( int $number ): array {
		return ApplyManifest::row( Bytes::base64url_encode( '/site/file-' . $number ), '/site/file-' . $number, 'keep', 'changed_since_apply' );
	}

	/**
	 * Keeps the entries from the given count on, as an undo does, and returns the last digest.
	 *
	 * @param list<array<string, mixed>> $rows Entries.
	 */
	private static function keep( KeptList $kept, int $from, ?string $digest, array $rows ): ?string {
		foreach ( $rows as $offset => $row ) {
			$digest = $kept->append( $from + $offset, $digest, $row );
		}
		return $digest;
	}

	/**
	 * Every entry of a sealed list, read as the undo's readers read it.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function entries( string $sealed ): array {
		$plan  = new DiskFilePlan( $this->directory );
		$count = $plan->open( $sealed )['entries'];
		$read  = [];
		for ( $offset = 0; $offset < $count; $offset += DiskFilePlan::PAGE ) {
			$read = [ ...$read, ...$plan->page( $offset ) ];
		}
		return $read;
	}

	public function test_only_a_canonical_directory_holds_a_list(): void {
		mkdir( $this->directory . '/real' );
		symlink( $this->directory . '/real', $this->directory . '/link' );
		foreach ( [ 'link', 'missing' ] as $name ) {
			try {
				new KeptList( $this->directory . '/' . $name );
				self::fail( 'A list must not be kept in ' . $name . '.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'The private file plan directory is unavailable.', $refused->getMessage(), $name );
			}
		}
	}

	public function test_a_list_across_two_page_boundaries_is_sealed_twice_alike_and_read_back(): void {
		$list = new KeptList( $this->directory );
		$rows = array_map( self::row( ... ), range( 0, 2 * DiskFilePlan::PAGE ) );
		// The first page fills: the next entry begins the second page, and the version of the
		// first with one entry less is gone.
		$digest = self::keep( $list, 0, null, array_slice( $rows, 0, DiskFilePlan::PAGE + 1 ) );
		self::assertFileDoesNotExist( $this->directory . '/' . DiskFilePlan::page_version( 'rows', 0, DiskFilePlan::PAGE - 1 ) );
		self::assertFileExists( $this->directory . '/' . DiskFilePlan::page_version( 'rows', 0, DiskFilePlan::PAGE ) );
		$digest = self::keep( $list, DiskFilePlan::PAGE + 1, $digest, array_slice( $rows, DiskFilePlan::PAGE + 1, DiskFilePlan::PAGE - 1 ) );
		// The entry that begins the third page is written, and the worker stops before the
		// document counts it; the retry writes it again, after the index holds both slots.
		$full = (string) $digest;
		$list->append( 2 * DiskFilePlan::PAGE, $full, $rows[ 2 * DiskFilePlan::PAGE ] );
		self::assertSame( 2 * 64, filesize( $this->directory . '/rows.idx' ) );
		$last   = $list->append( 2 * DiskFilePlan::PAGE, $full, $rows[ 2 * DiskFilePlan::PAGE ] );
		$sealed = $list->seal( 'apply', 'restore', 2 * DiskFilePlan::PAGE + 1, $last );
		// A seal after a stop of this one finds the last slot in the index and writes the same.
		self::assertSame( $sealed, $list->seal( 'apply', 'restore', 2 * DiskFilePlan::PAGE + 1, $last ) );
		self::assertSame( $rows, $this->entries( $sealed ) );
	}

	public function test_a_list_of_more_than_sixty_three_pages_gets_its_slots_in_place(): void {
		// The document counts 6,400 kept entries: the index holds the slots of the 63 pages
		// before the last full one, as the documents that counted them named them.
		$slots = '';
		for ( $page = 0; $page < 63; ++$page ) {
			$slots .= hash( 'sha256', 'page ' . $page );
		}
		file_put_contents( $this->directory . '/rows.idx', $slots );
		$list   = new KeptList( $this->directory );
		$full   = hash( 'sha256', 'page 63' );
		$digest = $list->append( 64 * DiskFilePlan::PAGE, $full, self::row( 6400 ) );
		self::assertSame( $slots . $full, file_get_contents( $this->directory . '/rows.idx' ) );
		$sealed = $list->seal( 'apply', 'restore', 64 * DiskFilePlan::PAGE + 1, $digest );
		self::assertSame( $slots . $full . $digest, file_get_contents( $this->directory . '/rows.idx' ) );
		$plan = new DiskFilePlan( $this->directory );
		self::assertSame( 6401, $plan->open( $sealed )['entries'] );
		self::assertSame( [ self::row( 6400 ) ], $plan->page( 6400 ) );
	}

	public function test_a_page_of_two_mebibytes_is_kept_and_sealed_and_a_larger_one_is_refused(): void {
		$list = new KeptList( $this->directory );
		// One entry whose page is exactly as long as a page may be.
		$row    = [ 'x' => str_repeat( 'a', 2097152 - 10 ) ];
		$digest = $list->append( 0, null, $row );
		self::assertSame( 2097152, filesize( $this->directory . '/rows-0.1' ) );
		$sealed = $list->seal( 'apply', 'restore', 1, $digest );
		self::assertSame( 1, ( new DiskFilePlan( $this->directory ) )->open( $sealed )['entries'] );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A private file plan page exceeds its storage limit.' );
		$list->append( 0, null, [ 'x' => str_repeat( 'a', 2097152 - 9 ) ] );
	}

	/**
	 * Counted versions of a page that do not hold the entries that their name counts, though
	 * their digest is the one the document holds.
	 *
	 * @return iterable<string, array{0: string, 1: int, 2: string}>
	 */
	public static function counted_versions(): iterable {
		$entries = 'A page of the kept entries does not hold the entries that its name counts.';
		$invalid = 'A page of the kept entries holds an invalid entry.';
		yield 'more entries than its name counts' => [ (string) json_encode( [ [ 'a' => 1 ], [ 'b' => 2 ], [ 'c' => 3 ] ] ), 2, $entries ];
		yield 'no list' => [ '5', 1, $entries ];
		yield 'an object' => [ '{"a":{"b":1}}', 1, $entries ];
		yield 'an entry that is no object' => [ '[5]', 1, $invalid ];
		yield 'an empty entry' => [ '[[]]', 1, $invalid ];
		yield 'an entry with a field that is a number' => [ '[{"0":"x"}]', 1, $invalid ];
	}

	#[DataProvider( 'counted_versions' )]
	public function test_a_counted_version_that_does_not_hold_what_its_name_counts_is_refused( string $content, int $count, string $refusal ): void {
		file_put_contents( $this->directory . '/' . DiskFilePlan::page_version( 'rows', 0, $count ), $content );
		$list = new KeptList( $this->directory );
		foreach ( [
			'seal'       => fn () => $list->seal( 'apply', 'restore', $count, hash( 'sha256', $content ) ),
			'next entry' => fn () => $list->append( $count, hash( 'sha256', $content ), self::row( $count ) ),
		] as $case => $call ) {
			try {
				$call();
				self::fail( 'The version must be refused: ' . $case );
			} catch ( StorageFailed $refused ) {
				self::assertSame( $refusal, $refused->getMessage(), $case );
			}
		}
		self::assertFileDoesNotExist( $this->directory . '/sealed.json' );
	}

	public function test_a_counted_version_that_is_no_file_is_refused(): void {
		mkdir( $this->directory . '/' . DiskFilePlan::page_version( 'rows', 0, 1 ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A file of the kept entries is missing or unreadable.' );
		( new KeptList( $this->directory ) )->seal( 'apply', 'restore', 1, hash( 'sha256', '' ) );
	}
}
