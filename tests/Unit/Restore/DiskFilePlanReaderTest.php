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
 * What a reader of a sealed plan accepts: the summary whose digest the job holds, with fields of
 * the types it writes, counts and streams that a plan can have, and only the records that the
 * summary counts, from pages whose digests the indexes hold. A reader keeps a bounded number of
 * verified pages and verifies a page again once it left them.
 */
final class DiskFilePlanReaderTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'disk-plan-reader' );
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

	/** Seals a plan of the given number of rows and returns its digest. */
	private function sealed( int $rows ): string {
		$plan = new DiskFilePlan( $this->directory );
		for ( $i = 0; $i < $rows; ++$i ) {
			$plan->put( 'rows', $i, self::row( $i ) );
		}
		return $plan->seal( 'apply', 'restore', false, false, [ 'rows' => $rows ], 0, 0, 12 );
	}

	/**
	 * The sealed summary as it is on disk.
	 *
	 * @return array<string, mixed>
	 */
	private function summary(): array {
		return json_decode( (string) file_get_contents( $this->directory . '/sealed.json' ), true, flags: JSON_THROW_ON_ERROR );
	}

	/**
	 * Writes a summary and returns the digest that a job would hold for it.
	 *
	 * @param mixed $summary Summary.
	 */
	private function rewrite( mixed $summary ): string {
		$text = (string) json_encode( $summary, JSON_UNESCAPED_SLASHES );
		file_put_contents( $this->directory . '/sealed.json', $text );
		return hash( 'sha256', $text );
	}

	/** Opens the plan and requires the refusal. */
	private function refused( string $digest, string $refusal ): void {
		try {
			( new DiskFilePlan( $this->directory ) )->open( $digest );
			self::fail( 'The summary must be refused: ' . $refusal );
		} catch ( StorageFailed $refused ) {
			self::assertSame( $refusal, $refused->getMessage() );
		}
	}

	public function test_a_summary_is_read_up_to_128_kib(): void {
		$this->sealed( 1 );
		$text = (string) file_get_contents( $this->directory . '/sealed.json' );
		// JSON allows white space after the value: the same summary at the largest length read.
		$long = str_pad( $text, 131072 );
		file_put_contents( $this->directory . '/sealed.json', $long );
		self::assertSame( 1, ( new DiskFilePlan( $this->directory ) )->open( hash( 'sha256', $long ) )['entries'] );
		$longer = str_pad( $text, 131073 );
		file_put_contents( $this->directory . '/sealed.json', $longer );
		$this->refused( hash( 'sha256', $longer ), 'A bounded private file plan component is unreadable.' );
	}

	/**
	 * Summaries with one field of another type, or that are no summary.
	 *
	 * @return iterable<string, array{0: string, 1: mixed}>
	 */
	public static function summaries_of_another_type(): iterable {
		yield 'a version that no plan has' => [ 'version', 3 ];
		yield 'a subject that is no text' => [ 'subject', 5 ];
		yield 'a restore that is no text' => [ 'restore', null ];
		yield 'an undo flag that is text' => [ 'undo', 'yes' ];
		yield 'a configuration flag that is a number' => [ 'config', 1 ];
		yield 'entries as text' => [ 'entries', '1' ];
		yield 'no count of changes' => [ 'changes', null ];
		yield 'refused entries as a fraction' => [ 'refused', 1.5 ];
		yield 'counts that are text' => [ 'counts', 'rows' ];
		yield 'indexes that are text' => [ 'indexes', 'rows' ];
	}

	#[DataProvider( 'summaries_of_another_type' )]
	public function test_a_summary_with_a_field_of_another_type_is_refused( string $field, mixed $value ): void {
		$this->sealed( 1 );
		$summary           = $this->summary();
		$summary[ $field ] = $value;
		$this->refused( $this->rewrite( $summary ), 'The sealed private file plan cannot be verified.' );
	}

	public function test_a_summary_that_is_no_object_or_not_the_one_the_job_holds_is_refused(): void {
		$digest = $this->sealed( 1 );
		$this->refused( hash( 'sha256', 'another summary' ), 'The sealed private file plan cannot be verified.' );
		self::assertSame( 1, ( new DiskFilePlan( $this->directory ) )->open( $digest )['entries'] );
		$this->refused( $this->rewrite( 5 ), 'The sealed private file plan cannot be verified.' );
	}

	/**
	 * Counts and index digests of the streams that a summary can name, and whether they open.
	 *
	 * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string|null}>
	 */
	public static function counts(): iterable {
		$digest = str_repeat( 'a', 64 );
		yield 'an empty stream without an index' => [
			[
				'd000' => 0,
				'rows' => 1,
			],
			[],
			null,
		];
		yield 'a stream of the most records' => [ [ 'rows' => DiskFilePlan::MAX_ENTRIES ], [ 'rows' => $digest ], null ];
		yield 'a stream of more records' => [ [ 'rows' => DiskFilePlan::MAX_ENTRIES + 1 ], [ 'rows' => $digest ], 'The sealed file plan contains an invalid stream.' ];
		yield 'a negative count' => [ [ 'rows' => -1 ], [], 'The sealed file plan contains an invalid stream.' ];
		yield 'a count as text' => [ [ 'rows' => '1' ], [ 'rows' => $digest ], 'The sealed file plan contains an invalid stream.' ];
		yield 'a stream named by a number' => [ [ '7' => 1 ], [ '7' => $digest ], 'The sealed file plan contains an invalid stream.' ];
		yield 'a stream that no plan writes' => [ [ 'names' => 1 ], [ 'names' => $digest ], 'A file plan cursor is outside its supported range.' ];
		yield 'an index digest that is no digest' => [ [ 'rows' => 1 ], [ 'rows' => 'abc' ], 'The private file plan lacks an index digest.' ];
		yield 'an index digest that is a number' => [ [ 'rows' => 1 ], [ 'rows' => 5 ], 'The private file plan lacks an index digest.' ];
	}

	/**
	 * @param array<string, mixed> $counts Counts of the summary.
	 * @param array<string, mixed> $indexes Index digests of the summary, in place of or beside that of the rows.
	 * @param string|null          $refusal The refusal, null where the summary opens.
	 */
	#[DataProvider( 'counts' )]
	public function test_a_summary_names_only_streams_that_a_plan_can_have( array $counts, array $indexes, ?string $refusal ): void {
		$this->sealed( 1 );
		$summary            = $this->summary();
		$summary['counts']  = $counts;
		$summary['indexes'] = $indexes + [ 'rows' => $summary['indexes']['rows'] ];
		$digest             = $this->rewrite( $summary );
		if ( null !== $refusal ) {
			$this->refused( $digest, $refusal );
			return;
		}
		$header = ( new DiskFilePlan( $this->directory ) )->open( $digest );
		self::assertSame( $counts, $header['counts'] );
	}

	/**
	 * Estimates of the file data that an apply needs.
	 *
	 * @return iterable<string, array{0: mixed, 1: bool}>
	 */
	public static function estimates(): iterable {
		yield 'none, as before estimates existed' => [ null, true ];
		yield 'nothing' => [ 0, true ];
		yield 'as text' => [ '12', false ];
		yield 'negative' => [ -1, false ];
	}

	#[DataProvider( 'estimates' )]
	public function test_a_summary_holds_a_whole_estimate_of_the_file_data_or_none( mixed $estimate, bool $opens ): void {
		$this->sealed( 1 );
		$summary = $this->summary();
		if ( null === $estimate ) {
			unset( $summary['required_bytes'] );
		} else {
			$summary['required_bytes'] = $estimate;
		}
		$digest = $this->rewrite( $summary );
		if ( ! $opens ) {
			$this->refused( $digest, 'The sealed plan contains an invalid file-space estimate.' );
			return;
		}
		self::assertSame( $estimate, ( new DiskFilePlan( $this->directory ) )->open( $digest )['required_bytes'] );
	}

	public function test_a_plan_that_was_not_opened_shows_nothing(): void {
		$this->sealed( 1 );
		$plan = new DiskFilePlan( $this->directory );
		self::assertSame( [], $plan->page( 0 ) );
		try {
			$plan->header();
			self::fail( 'A plan that was not opened has no header.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The file plan is not sealed.', $refused->getMessage() );
		}
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A file plan record is outside the verified index.' );
		$plan->row( 0 );
	}

	public function test_rows_that_a_builder_wrote_beyond_the_sealed_count_are_not_read(): void {
		// A tick wrote three rows and stopped before its checkpoint counted the third; the plan
		// was sealed with the two that it counted.
		$plan = new DiskFilePlan( $this->directory );
		foreach ( [ 0, 1, 2 ] as $index ) {
			$plan->put( 'rows', $index, self::row( $index ) );
		}
		$digest = $plan->seal( 'apply', 'restore', false, false, [ 'rows' => 2 ], 0, 0 );
		$read   = new DiskFilePlan( $this->directory );
		$read->open( $digest );
		self::assertSame( [ self::row( 0 ), self::row( 1 ) ], $read->page( 0 ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A file plan record is outside the verified index.' );
		$read->row( 2 );
	}

	public function test_an_index_that_changed_after_the_seal_is_refused(): void {
		$digest = $this->sealed( 1 );
		file_put_contents( $this->directory . '/rows.idx', hash( 'sha256', 'another page' ) );
		$plan = new DiskFilePlan( $this->directory );
		$plan->open( $digest );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A sealed file plan index changed.' );
		$plan->row( 0 );
	}

	public function test_a_reader_keeps_at_most_four_verified_pages(): void {
		$digest = $this->sealed( 5 * DiskFilePlan::PAGE );
		$plan   = new DiskFilePlan( $this->directory );
		$plan->open( $digest );
		for ( $page = 0; $page < 4; ++$page ) {
			self::assertCount( DiskFilePlan::PAGE, $plan->page( $page * DiskFilePlan::PAGE ) );
		}
		// The first page changes on disk: the reader still holds it as it verified it.
		file_put_contents( $this->directory . '/rows-0', (string) json_encode( [ self::row( 7 ) ] ) );
		self::assertSame( self::row( 0 ), $plan->row( 0 ) );
		// A fifth page makes the reader let go of the first, which it then reads again.
		self::assertSame( self::row( 4 * DiskFilePlan::PAGE ), $plan->row( 4 * DiskFilePlan::PAGE ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A sealed file plan page changed.' );
		$plan->row( 0 );
	}

	public function test_a_mutation_reference_outside_the_plan_or_without_its_row_is_refused(): void {
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		$plan->put( 'rows', 1, self::row( 1 ) );
		// The first reference names no row; the stream after it holds one that would match the
		// same ordinal.
		$plan->put( 'd000', 0, [ 'row' => 'first' ] );
		$plan->put( 'd001', 0, [ 'row' => 1 ] );
		$digest = $plan->seal(
			'apply',
			'restore',
			false,
			false,
			[
				'rows' => 2,
				'd000' => 1,
				'd001' => 1,
			],
			2,
			0
		);
		$read   = new DiskFilePlan( $this->directory );
		$read->open( $digest );
		self::assertSame(
			[
				'index' => 1,
				'row'   => self::row( 1 ),
			],
			$read->mutation( 1 )
		);
		foreach ( [ 0, 2 ] as $ordinal ) {
			try {
				$read->mutation( $ordinal );
				self::fail( 'Mutation ' . $ordinal . ' must be refused.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'A file mutation ordinal is outside the approved plan.', $refused->getMessage() );
			}
		}
	}

	public function test_a_reference_page_that_holds_fewer_records_than_counted_is_refused(): void {
		$plan = new DiskFilePlan( $this->directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		$plan->put( 'd000', 0, [ 'row' => 0 ] );
		$digest = $plan->seal(
			'apply',
			'restore',
			false,
			false,
			[
				'rows' => 1,
				'd000' => 2,
			],
			2,
			0
		);
		$read   = new DiskFilePlan( $this->directory );
		$read->open( $digest );
		self::assertSame( 0, $read->mutation( 0 )['index'] );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A sealed file plan row is missing.' );
		$read->mutation( 1 );
	}

	public function test_a_summary_that_is_no_file_is_not_read(): void {
		$digest = $this->sealed( 1 );
		rename( $this->directory . '/sealed.json', $this->directory . '/sealed.copy' );
		mkdir( $this->directory . '/sealed.json' );
		try {
			$this->refused( $digest, 'A bounded private file plan component is unreadable.' );
		} finally {
			rmdir( $this->directory . '/sealed.json' );
		}
	}

	public function test_a_summary_put_behind_a_link_after_it_was_read_is_not_read_through_the_link(): void {
		$digest = $this->sealed( 1 );
		self::assertSame( 1, ( new DiskFilePlan( $this->directory ) )->open( $digest )['entries'] );
		// Another process moves the summary aside and puts a link to it at its name: the same
		// bytes, which this process read a moment ago, now come through a link.
		$summary = $this->directory . '/sealed.json';
		$moved   = $this->directory . '/sealed.moved';
		$process = proc_open( [ PHP_BINARY, '-n', '-r', 'rename( $argv[1], $argv[2] ) && symlink( $argv[2], $argv[1] ) || exit( 1 );', $summary, $moved ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ) );
		$this->refused( $digest, 'A bounded private file plan component is unreadable.' );
	}
}
