<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\DiskFilePlan;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a background review writes into its private plan: pages of rows and of mutation
 * references, the registry of claimed names, and the sealed summary. A builder holds a bounded
 * part of a plan of up to a million entries in memory, a replayed batch replaces what a stopped
 * tick wrote after its checkpoint, and what it cannot store or read back stops the review.
 */
final class DiskFilePlanBuilderTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'disk-plan-builder' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * A reviewed row.
	 *
	 * @return array<string, mixed>
	 */
	private static function row( int $number ): array {
		return ApplyManifest::row( Bytes::base64url_encode( '/site/file-' . $number ), '/site/file-' . $number, 'keep', 'existing_directory' );
	}

	/**
	 * The plan's files, sorted.
	 *
	 * @return list<string>
	 */
	private function files(): array {
		$names = array_values( array_diff( (array) scandir( $this->directory ), [ '.', '..' ] ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	public function test_only_a_canonical_directory_holds_a_plan(): void {
		mkdir( $this->directory . '/real' );
		symlink( $this->directory . '/real', $this->directory . '/link' );
		file_put_contents( $this->directory . '/file', '' );
		foreach ( [ 'link', 'file', 'missing' ] as $name ) {
			try {
				new DiskFilePlan( $this->directory . '/' . $name );
				self::fail( 'A plan must not be kept in ' . $name . '.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'The private file plan directory is unavailable.', $refused->getMessage(), $name );
			}
		}
		self::assertSame( [], array_diff( (array) scandir( $this->directory . '/real' ), [ '.', '..' ] ) );
	}

	/**
	 * Cursors outside the streams and the range that a plan supports.
	 *
	 * @return iterable<string, array{0: string, 1: int}>
	 */
	public static function invalid_cursors(): iterable {
		yield 'another stream' => [ 'names', 0 ];
		yield 'a reference stream of four digits' => [ 'd1000', 0 ];
		yield 'a negative ordinal' => [ 'rows', -1 ];
		yield 'the ordinal after the last' => [ 'rows', DiskFilePlan::MAX_ENTRIES ];
	}

	#[DataProvider( 'invalid_cursors' )]
	public function test_a_record_outside_the_supported_streams_and_range_is_refused( string $stream, int $index ): void {
		$plan = new DiskFilePlan( $this->directory );
		try {
			$plan->put( $stream, $index, self::row( 0 ) );
			self::fail( 'The cursor must be refused.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file plan cursor is outside its supported range.', $refused->getMessage() );
		}
		$plan->flush();
		self::assertSame( [], $this->files() );
	}

	public function test_the_last_page_of_a_reference_stream_is_stored(): void {
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'd999', DiskFilePlan::MAX_ENTRIES - DiskFilePlan::PAGE, [ 'row' => 0 ] );
		$plan->flush();
		self::assertSame( [ 'd999-9999', 'd999.idx' ], $this->files() );
		self::assertSame( 10000 * 64, filesize( $this->directory . '/d999.idx' ) );
	}

	public function test_a_builder_holds_at_most_six_pages_in_memory(): void {
		$plan = new DiskFilePlan( $this->directory );
		for ( $page = 0; $page < 6; ++$page ) {
			$plan->put( 'rows', $page * DiskFilePlan::PAGE, self::row( $page ) );
		}
		self::assertSame( [], $this->files() );
		// The seventh page writes the six before it.
		$plan->put( 'rows', 6 * DiskFilePlan::PAGE, self::row( 6 ) );
		self::assertSame( [ 'rows-0', 'rows-1', 'rows-2', 'rows-3', 'rows-4', 'rows-5', 'rows.idx' ], $this->files() );
		$plan->flush();
		self::assertContains( 'rows-6', $this->files() );
	}

	public function test_a_replayed_record_replaces_what_a_stopped_tick_wrote_after_it(): void {
		$plan = new DiskFilePlan( $this->directory );
		foreach ( [ 0, 1, 2 ] as $index ) {
			$plan->put( 'rows', $index, self::row( $index ) );
		}
		$plan->flush();
		// The tick that wrote rows 1 and 2 stopped before its checkpoint; the next one writes
		// row 1 again, from the report as it reads it now.
		$replay = new DiskFilePlan( $this->directory );
		$replay->put( 'rows', 1, self::row( 7 ) );
		$digest = $replay->seal( 'apply', 'restore', false, false, [ 'rows' => 2 ], 0, 0 );
		$read   = new DiskFilePlan( $this->directory );
		$read->open( $digest );
		self::assertSame( [ self::row( 0 ), self::row( 7 ) ], $read->page( 0 ) );
	}

	public function test_a_record_after_a_gap_is_refused(): void {
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A paged file plan has a missing record.' );
		$plan->put( 'rows', 2, self::row( 2 ) );
	}

	public function test_claims_and_their_withdrawal_reach_the_disk_and_the_first_claim_stays(): void {
		$plan = new DiskFilePlan( $this->directory );
		self::assertSame( 3, $plan->claim( 'mkdir', '/site/folder', 3 ) );
		self::assertSame( 4, $plan->claim( 'remove', '/site/file', 4 ) );
		$plan->flush();
		// A later tick finds both on disk: the first claim of a name stays its claim.
		$later = new DiskFilePlan( $this->directory );
		self::assertSame( 3, $later->claim( 'mkdir', '/site/folder', 5 ) );
		self::assertSame( 4, $later->lookup( 'remove', '/site/file' ) );
		$later->flush();
		// A tick that withdraws a claim it did not make in memory writes the withdrawal too.
		$withdraw = new DiskFilePlan( $this->directory );
		$withdraw->release( 'remove', '/site/file', 4 );
		$withdraw->flush();
		self::assertNull( ( new DiskFilePlan( $this->directory ) )->lookup( 'remove', '/site/file' ) );
		self::assertSame( 3, ( new DiskFilePlan( $this->directory ) )->lookup( 'mkdir', '/site/folder' ) );
	}

	public function test_a_claim_that_a_later_ordinal_left_is_taken_over_and_one_at_its_own_ordinal_writes_nothing(): void {
		$plan = new DiskFilePlan( $this->directory );
		self::assertSame( 7, $plan->claim( 'created', '/site/new', 7 ) );
		$plan->flush();
		$bucket = $this->directory . '/key-' . substr( hash( 'sha256', "created\0/site/new" ), 0, 3 );
		$inode  = fileinode( $bucket );
		// The replay of a tick that died after this flush, before its checkpoint was saved,
		// reaches the row at the same ordinal: the claim stands, and no bucket is written again.
		$replay = new DiskFilePlan( $this->directory );
		self::assertSame( 7, $replay->claim( 'created', '/site/new', 7 ) );
		$replay->flush();
		clearstatcache();
		self::assertSame( $inode, fileinode( $bucket ) );
		// An earlier row claims the name in the replay. Within one build ordinals only grow, so
		// the claim of ordinal 7 is a leftover of the dead request: the earlier row takes it over.
		$replay = new DiskFilePlan( $this->directory );
		self::assertSame( 4, $replay->claim( 'created', '/site/new', 4 ) );
		self::assertSame( 4, $replay->claim( 'created', '/site/new', 7 ) );
		$replay->flush();
		self::assertSame( 4, ( new DiskFilePlan( $this->directory ) )->lookup( 'created', '/site/new' ) );
	}

	public function test_a_builder_holds_at_most_sixteen_registry_buckets_in_memory(): void {
		// Names whose claims fall into seventeen different buckets of the registry.
		$names   = [];
		$buckets = [];
		$found   = 0;
		for ( $i = 0; $found < 17; ++$i ) {
			$name   = '/site/name-' . $i;
			$bucket = substr( hash( 'sha256', "remove\0" . $name ), 0, 3 );
			if ( ! isset( $buckets[ $bucket ] ) ) {
				$buckets[ $bucket ] = true;
				$names[]            = $name;
				++$found;
			}
		}
		$plan = new DiskFilePlan( $this->directory );
		foreach ( array_slice( $names, 0, 16 ) as $ordinal => $name ) {
			$plan->claim( 'remove', $name, $ordinal );
		}
		self::assertSame( [], $this->files() );
		// The seventeenth bucket writes the sixteen before it.
		$plan->claim( 'remove', $names[16], 16 );
		self::assertCount( 16, $this->files() );
		$plan->flush();
		self::assertCount( 17, $this->files() );
		$read = new DiskFilePlan( $this->directory );
		foreach ( $names as $ordinal => $name ) {
			self::assertSame( $ordinal, $read->lookup( 'remove', $name ) );
		}
	}

	/**
	 * Damaged buckets of the registry.
	 *
	 * @return iterable<string, array{0: string, 1: string}>
	 */
	public static function damaged_registries(): iterable {
		$key = str_repeat( 'a', 64 );
		yield 'no JSON' => [ '{', 'A file plan registry is invalid.' ];
		yield 'a key that is a number' => [ '{"123":1}', 'A file plan registry entry is invalid.' ];
		yield 'a key of another length' => [ '{"' . substr( $key, 1 ) . '":1}', 'A file plan registry entry is invalid.' ];
		yield 'an ordinal as text' => [ '{"' . $key . '":"1"}', 'A file plan registry entry is invalid.' ];
		yield 'a negative ordinal' => [ '{"' . $key . '":-1}', 'A file plan registry entry is invalid.' ];
		yield 'the ordinal after the last' => [ '{"' . $key . '":' . DiskFilePlan::MAX_ENTRIES . '}', 'A file plan registry entry is invalid.' ];
	}

	#[DataProvider( 'damaged_registries' )]
	public function test_a_damaged_registry_is_refused( string $content, string $refusal ): void {
		$bucket = substr( hash( 'sha256', "remove\0/site/file" ), 0, 3 );
		file_put_contents( $this->directory . '/key-' . $bucket, $content );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( $refusal );
		( new DiskFilePlan( $this->directory ) )->lookup( 'remove', '/site/file' );
	}

	public function test_a_page_is_stored_up_to_two_mebibytes(): void {
		// A page of one record whose text is exactly as long as a page may be.
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'rows', 0, [ 'x' => str_repeat( 'a', 2097152 - 10 ) ] );
		$plan->flush();
		self::assertSame( 2097152, filesize( $this->directory . '/rows-0' ) );
		$plan->put( 'rows', 0, [ 'x' => str_repeat( 'a', 2097152 - 9 ) ] );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A private file plan page exceeds its storage limit.' );
		$plan->flush();
	}

	public function test_an_index_that_cannot_be_opened_stops_the_flush(): void {
		mkdir( $this->directory . '/rows.idx' );
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A private file plan index could not be opened.' );
		// The refused fopen() also warns.
		@$plan->flush();
	}

	public function test_a_seal_indexes_each_stream_that_holds_records_after_an_empty_one(): void {
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		// An empty reference stream sorts before the rows.
		$digest = $plan->seal(
			'apply',
			'restore',
			false,
			false,
			[
				'rows' => 1,
				'd000' => 0,
			],
			0,
			0
		);
		$read   = new DiskFilePlan( $this->directory );
		$header = $read->open( $digest );
		self::assertSame( [ 'rows' ], array_keys( $header['indexes'] ) );
		self::assertSame( [ self::row( 0 ) ], $read->page( 0 ) );
	}

	public function test_a_seal_counts_no_rows_where_the_plan_has_none(): void {
		$plan   = new DiskFilePlan( $this->directory );
		$digest = $plan->seal( 'apply', 'restore', false, false, [ 'd000' => 0 ], 0, 0 );
		$read   = new DiskFilePlan( $this->directory );
		self::assertSame( 0, $read->open( $digest )['entries'] );
		self::assertSame( [], $read->page( 0 ) );
	}

	public function test_a_seal_with_more_records_than_its_index_holds_is_refused(): void {
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A private file plan index is incomplete.' );
		$plan->seal( 'apply', 'restore', false, false, [ 'rows' => DiskFilePlan::PAGE + 1 ], 0, 0 );
	}

	/**
	 * Pages on disk that a builder reads before it adds a record.
	 *
	 * @return iterable<string, array{0: string, 1: string}>
	 */
	public static function damaged_pages(): iterable {
		yield 'no list' => [ '5', 'A file plan page is invalid.' ];
		yield 'an object' => [ '{"a":{"path":"x"}}', 'A file plan page is invalid.' ];
		yield 'more records than a page holds' => [ (string) json_encode( array_fill( 0, DiskFilePlan::PAGE + 1, [ 'row' => 0 ] ) ), 'A file plan page is invalid.' ];
		yield 'a record that is no object' => [ '[5]', 'A file plan record is invalid.' ];
		yield 'a field that is a number' => [ '[{"0":"x"}]', 'A file plan record has an invalid field.' ];
	}

	#[DataProvider( 'damaged_pages' )]
	public function test_a_damaged_page_is_refused_when_a_builder_reads_it( string $content, string $refusal ): void {
		file_put_contents( $this->directory . '/rows-0', $content );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( $refusal );
		( new DiskFilePlan( $this->directory ) )->put( 'rows', 1, self::row( 1 ) );
	}

	public function test_a_row_that_the_build_put_is_read_back_before_the_plan_is_sealed(): void {
		$plan = new DiskFilePlan( $this->directory );
		for ( $number = 0; $number < 150; ++$number ) {
			$plan->put( 'rows', $number, self::row( $number ) );
		}
		// From the pages that it holds in memory, and from their files once it wrote them.
		self::assertSame( self::row( 7 ), $plan->built( 7 ) );
		self::assertSame( self::row( 120 ), $plan->built( 120 ) );
		$plan->flush();
		self::assertSame( self::row( 0 ), $plan->built( 0 ) );
		self::assertSame( self::row( 149 ), $plan->built( 149 ) );
		// The builder of the next tick reads them from the files.
		self::assertSame( self::row( 99 ), ( new DiskFilePlan( $this->directory ) )->built( 99 ) );
		self::assertSame( self::row( 100 ), ( new DiskFilePlan( $this->directory ) )->built( 100 ) );
	}

	public function test_a_built_row_that_is_missing_or_whose_page_changed_stops_the_review(): void {
		$plan = new DiskFilePlan( $this->directory );
		for ( $number = 0; $number < 3; ++$number ) {
			$plan->put( 'rows', $number, self::row( $number ) );
		}
		$refusals = [];
		foreach ( [ 3, -1 ] as $index ) {
			try {
				$plan->built( $index );
			} catch ( StorageFailed $refused ) {
				$refusals[] = $refused->getMessage();
			}
		}
		$plan->flush();
		// A page that the build has not written, and one that changed since it wrote it.
		file_put_contents( $this->directory . '/rows-0', (string) json_encode( [ self::row( 9 ), self::row( 1 ), self::row( 2 ) ], JSON_UNESCAPED_SLASHES ) );
		foreach ( [ 100, 1 ] as $index ) {
			try {
				( new DiskFilePlan( $this->directory ) )->built( $index );
			} catch ( StorageFailed $refused ) {
				$refusals[] = $refused->getMessage();
			}
		}
		self::assertSame(
			[
				'A row of a file plan that is being built is missing.',
				'A file plan cursor is outside its supported range.',
				'A bounded private file plan component is unreadable.',
				'A page of a file plan changed while the plan was built.',
			],
			$refusals
		);
	}
}
