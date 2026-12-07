<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\SiteLayout;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The inline apply manifest: what it reads from the restore's report, which limits send a
 * selection to a background review, what each row binds (permissions, digests, identities) and
 * refuses, the order of its rows, and the identities that an apply compares later.
 */
final class ApplyManifestTest extends TestCase {

	private string $root;
	private string $site;
	private string $files;

	protected function setUp(): void {
		$this->root  = TempDir::create( 'apply-manifest' );
		$this->site  = $this->root . '/site';
		$this->files = $this->root . '/files';
		mkdir( $this->site, 0700 );
		mkdir( $this->files . $this->site, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/** A line of a report. */
	private static function line( string $path, string $type = 'file', int $mode = 0644 ): string {
		return (string) json_encode(
			[
				'path' => $path,
				'type' => $type,
				'mode' => $mode,
			],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
		);
	}

	/** A line of a report of the given length, its line feed included. */
	private static function padded( string $path, int $length ): string {
		$json = self::line( $path, 'symlink', 0777 );
		return substr( $json, 0, -1 ) . str_repeat( ' ', $length - strlen( $json ) - 1 ) . "}\n";
	}

	/**
	 * The report of the staged tree, as a restore writes it.
	 *
	 * @param array<string, string> $types Types that the report gives instead of the staged ones, by path.
	 * @param array<string, int>    $modes Permissions that the report gives, by path.
	 * @return list<string>
	 */
	private function staged( array $types = [], array $modes = [] ): array {
		$lines    = [];
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->files, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $iterator as $item ) {
			$path    = substr( $item->getPathname(), strlen( $this->files ) );
			$lines[] = self::line( $path, $types[ $path ] ?? ( $item->isDir() ? 'dir' : 'file' ), $modes[ $path ] ?? ( $item->isDir() ? 0755 : 0644 ) );
		}
		sort( $lines, SORT_STRING );
		return $lines;
	}

	/**
	 * Builds the manifest from a report.
	 *
	 * @param string         $report Text of the report.
	 * @param ApplyPlan|null $plan Site policy, by default one of the live site.
	 * @param int|null       $limit Bytes that the request may read, by default the most.
	 * @param int|null       $device Device of the journal, by default that of the test's files.
	 * @return list<array<string, mixed>>
	 */
	private function build( string $report, ?ApplyPlan $plan = null, ?int $limit = null, ?int $device = null ): array {
		file_put_contents( $this->root . '/entries.jsonl', $report );
		$handle = fopen( $this->root . '/entries.jsonl', 'rb' );
		self::assertIsResource( $handle );
		try {
			return ApplyManifest::build( $plan ?? new ApplyPlan( [ $this->site ], [] ), $this->files, $handle, $device ?? stat( $this->root )['dev'], $limit ?? ApplyManifest::MAX_BYTES );
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Rows by their snapshot path.
	 *
	 * @param list<array<string, mixed>> $rows Rows.
	 * @return array<string, array<string, mixed>>
	 */
	private static function by_path( array $rows ): array {
		$found = [];
		foreach ( $rows as $row ) {
			$found[ Bytes::base64url_decode( $row['path'] ) ] = $row;
		}
		return $found;
	}

	/** Leaves the staging empty, for a report of entries that the restore skipped. */
	private function bare(): void {
		TempDir::remove( $this->files );
		mkdir( $this->files );
	}

	/** Requires the refusal of the build. */
	private function refused( \Closure $build, string $type, string $message, ?string $code = null ): void {
		try {
			$build();
			self::fail( 'The manifest must be refused: ' . $message );
		} catch ( InvalidArgument | StorageFailed $refused ) {
			self::assertInstanceOf( $type, $refused );
			self::assertSame( $message, $refused->getMessage() );
			self::assertSame( $code, $refused->context()['code'] ?? null );
		}
	}

	public function test_a_report_holds_paths_of_up_to_4095_bytes_and_1000_distinct_entries(): void {
		$this->bare();
		// Nineteen names of 200 bytes and one of 275, each after a slash.
		$long = str_repeat( '/' . str_repeat( 'p', 200 ), 19 ) . '/' . str_repeat( 'q', 275 );
		self::assertSame( 4095, strlen( $long ) );
		$rows = $this->build( self::line( $long, 'symlink', 0777 ) . "\n" );
		self::assertSame( [ [ 'skip', 'unstaged_special_entry' ] ], array_map( static fn ( array $row ): array => [ $row['action'], $row['reason'] ], $rows ) );
		$large = 'This selection needs a background file preview.';
		$this->refused( fn () => $this->build( self::line( $long . 'q', 'symlink', 0777 ) . "\n" ), InvalidArgument::class, $large, 'file_plan_large' );
		// A thousand entries, and one more.
		$entries = array_map( static fn ( int $i ): string => self::line( '/link-' . $i, 'symlink', 0777 ), range( 1, ApplyManifest::MAX_ENTRIES ) );
		self::assertCount( ApplyManifest::MAX_ENTRIES, $this->build( implode( "\n", $entries ) . "\n" ) );
		$this->refused( fn () => $this->build( implode( "\n", [ ...$entries, self::line( '/link-0', 'symlink', 0777 ) ] ) . "\n" ), InvalidArgument::class, $large, 'file_plan_large' );
		// One path twice.
		$this->refused( fn () => $this->build( implode( "\n", [ self::line( '/link', 'symlink', 0777 ), self::line( '/link', 'symlink', 0777 ) ] ) . "\n" ), InvalidArgument::class, $large, 'file_plan_large' );
	}

	public function test_report_lines_are_read_up_to_128_kib_each_and_end_with_a_line_feed(): void {
		$this->bare();
		self::assertCount( 2, $this->build( self::padded( '/first', 131072 ) . self::padded( '/second', 131072 ) ) );
		$oversized = 'The restore report has an invalid or oversized entry.';
		$this->refused( fn () => $this->build( self::padded( '/first', 131073 ) . self::padded( '/second', 131072 ) ), InvalidArgument::class, $oversized );
		$this->refused( fn () => $this->build( self::padded( '/first', 131072 ) . self::padded( '/second', 131073 ) ), InvalidArgument::class, $oversized );
		$this->refused( fn () => $this->build( self::padded( '/first', 131072 ) . rtrim( self::padded( '/second', 131072 ) ) ), InvalidArgument::class, $oversized );
	}

	/**
	 * Report lines that no restore writes.
	 *
	 * @return iterable<string, array{0: string, 1: string}>
	 */
	public static function invalid_lines(): iterable {
		$invalid = 'The restore report has an invalid or oversized entry.';
		yield 'no JSON' => [ '{', $invalid ];
		yield 'a path that is no text' => [ '{"path":5,"type":"file","mode":420}', $invalid ];
		yield 'a type that is no text' => [ '{"path":"/site/a","type":5,"mode":420}', $invalid ];
		yield 'permissions as text' => [ '{"path":"/site/a","type":"file","mode":"420"}', $invalid ];
		yield 'a path that ends in a slash' => [ '{"path":"/site/folder/","type":"dir","mode":493}', 'An entry in the restore report has an invalid path.' ];
	}

	#[DataProvider( 'invalid_lines' )]
	public function test_an_invalid_report_line_is_refused( string $line, string $refusal ): void {
		$this->refused( fn () => $this->build( $line . "\n" ), InvalidArgument::class, $refusal );
	}

	public function test_a_report_whose_reading_fails_before_its_end_is_refused(): void {
		$this->bare();
		// A stream whose read fails after the first line, before its end: a socket that times out.
		$pair = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP );
		self::assertIsArray( $pair );
		[ $report, $writer ] = $pair;
		fwrite( $writer, self::line( '/link', 'symlink', 0777 ) . "\n" );
		stream_set_timeout( $report, 0, 20000 );
		try {
			ApplyManifest::build( new ApplyPlan( [ $this->site ], [] ), $this->files, $report, stat( $this->root )['dev'] );
			self::fail( 'A report that cannot be read must be refused.' );
		} catch ( InvalidArgument $refused ) {
			self::assertSame( 'The restore report could not be read completely.', $refused->getMessage() );
		} finally {
			fclose( $report );
			fclose( $writer );
		}
	}

	public function test_an_entry_whose_type_changed_after_staging_is_refused(): void {
		file_put_contents( $this->files . $this->site . '/a.txt', 'a' );
		$this->refused( fn () => $this->build( implode( "\n", $this->staged( [ $this->site . '/a.txt' => 'dir' ] ) ) . "\n" ), InvalidArgument::class, 'An entry changed type after staging.' );
	}

	public function test_a_row_keeps_the_permission_bits_of_the_report(): void {
		file_put_contents( $this->files . $this->site . '/tool', 'tool' );
		file_put_contents( $this->files . $this->site . '/setuid', 'setuid' );
		$rows = self::by_path(
			$this->build(
				implode(
					"\n",
					$this->staged(
						[],
						[
							$this->site . '/tool'   => 0755,
							$this->site . '/setuid' => 04755,
						]
					)
				) . "\n"
			)
		);
		self::assertSame( [ 'create', 0755 ], [ $rows[ $this->site . '/tool' ]['action'], $rows[ $this->site . '/tool' ]['mode'] ] );
		self::assertSame( [ 'create', 0755 ], [ $rows[ $this->site . '/setuid' ]['action'], $rows[ $this->site . '/setuid' ]['mode'] ] );
	}

	public function test_rows_whose_parent_is_on_another_file_system_than_the_journal_are_each_refused(): void {
		file_put_contents( $this->files . $this->site . '/a.txt', 'a' );
		file_put_contents( $this->files . $this->site . '/b.txt', 'b' );
		$rows = self::by_path( $this->build( implode( "\n", $this->staged() ) . "\n", null, null, stat( $this->root )['dev'] + 1 ) );
		foreach ( [ 'a.txt', 'b.txt' ] as $name ) {
			$row = $rows[ $this->site . '/' . $name ];
			self::assertSame( [ 'refuse', 'different_filesystem', $this->site . '/' . $name ], [ $row['action'], $row['reason'], Bytes::base64url_decode( (string) $row['destination'] ) ], $name );
		}
	}

	public function test_an_entry_of_the_report_that_is_not_staged_is_refused(): void {
		$lines = [ ...$this->staged(), self::line( $this->site . '/gone.txt' ) ];
		$this->refused( fn () => $this->build( implode( "\n", $lines ) . "\n" ), InvalidArgument::class, 'An entry in the restore report is missing from staging.' );
	}

	public function test_two_destinations_of_one_spelling_are_both_refused_with_their_own_destinations(): void {
		file_put_contents( $this->files . $this->site . '/Readme.txt', 'upper' );
		file_put_contents( $this->files . $this->site . '/readme.txt', 'lower' );
		// The report also holds a link, which the restore skipped and which comes first.
		$lines = [ self::line( '/link', 'symlink', 0777 ), ...$this->staged() ];
		$rows  = self::by_path( $this->build( implode( "\n", $lines ) . "\n" ) );
		foreach ( [ 'Readme.txt', 'readme.txt' ] as $name ) {
			$row = $rows[ $this->site . '/' . $name ];
			self::assertSame( [ 'refuse', 'overlapping_destinations', $this->site . '/' . $name ], [ $row['action'], $row['reason'], Bytes::base64url_decode( (string) $row['destination'] ) ], $name );
		}
	}

	/**
	 * Two new names of one folder that a file system may take for one, which simple case
	 * folding keeps apart, with and without the intl extension.
	 *
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function equatable(): iterable {
		foreach ( [
			'with intl'    => true,
			'without intl' => false,
		] as $label => $normalizer ) {
			yield 'sharp s, ' . $label => [ 'straße.txt', 'STRASSE.txt', $normalizer ];
			yield 'composed and decomposed, ' . $label => [ "caf\u{e9}.txt", "cafe\u{301}.txt", $normalizer ];
			yield 'a soft hyphen, ' . $label => [ 'readme.txt', "read\u{ad}me.txt", $normalizer ];
			yield 'a new folder, ' . $label => [ 'Straße/photo.jpg', 'strasse/photo.jpg', $normalizer ];
		}
	}

	#[DataProvider( 'equatable' )]
	public function test_two_new_names_that_a_file_system_may_take_for_one_are_both_refused_and_name_each_other( string $one, string $other, bool $normalizer ): void {
		if ( $normalizer && ! class_exists( \Normalizer::class ) ) {
			self::markTestSkipped( 'The comparison with intl needs the intl extension.' );
		}
		foreach ( [ $one, $other ] as $name ) {
			if ( ! is_dir( dirname( $this->files . $this->site . '/' . $name ) ) ) {
				mkdir( dirname( $this->files . $this->site . '/' . $name ) );
			}
			file_put_contents( $this->files . $this->site . '/' . $name, $name );
		}
		// A new name beside a live one that this folder keeps apart: the folder was asked.
		file_put_contents( $this->site . '/strasse-live.txt', 'live' );
		file_put_contents( $this->files . $this->site . '/strasse-live.txt', 'staged' );
		file_put_contents( $this->files . $this->site . '/straße-live.txt', 'staged' );
		$rows = self::by_path( $this->build( implode( "\n", $this->staged() ) . "\n", new ApplyPlan( [ $this->site ], [], [], false, null, [], null, $normalizer ) ) );
		self::assertSame( [ 'replace', 'create' ], [ $rows[ $this->site . '/strasse-live.txt' ]['action'], $rows[ $this->site . '/straße-live.txt' ]['action'] ] );
		foreach ( [ [ $one, $other ], [ $other, $one ] ] as [ $name, $equated ] ) {
			$row = $rows[ $this->site . '/' . $name ];
			self::assertSame(
				[ 'refuse', 'equatable_destinations', $this->site . '/' . $equated ],
				[ $row['action'], $row['reason'], null === ( $row['spelling'] ?? null ) ? null : Bytes::base64url_decode( (string) $row['spelling'] ) ],
				'The review planned to create both ' . json_encode( $one ) . ' and ' . json_encode( $other ) . '.'
			);
		}
	}

	public function test_rows_are_ordered_by_destination_and_not_by_snapshot_path(): void {
		// A fresh site maps the snapshot's content tree and its uploads, which lie in two other
		// trees, into folders whose order is the other way round. The rows are two links that
		// the restore skipped, in the order of the report, so that nothing but the sort decides.
		$snapshot  = str_repeat( 'b', 64 );
		$job       = new Job( '20270115T030000Z-abcdef', JobType::Restore, 'manual', 1800000000 );
		$job->data = [
			'fresh_install' => true,
			'snapshot'      => $snapshot,
			'site_layout'   => SiteLayout::bind(
				$snapshot,
				[
					'database' => true,
					'content'  => '/z/content',
					'uploads'  => '/a/uploads',
				],
				'/z/private/spool/manifest.json'
			),
		];
		$layout    = SiteLayout::from_job( $job, $this->site . '/a-content', $this->site . '/b-uploads' );
		self::assertNotNull( $layout );
		$this->bare();
		$plan   = new ApplyPlan( [ $this->site ], [], [], false, $layout );
		$report = self::line( '/z/content/theme', 'symlink', 0777 ) . "\n" . self::line( '/a/uploads/photo', 'symlink', 0777 ) . "\n";
		self::assertSame(
			[ $this->site . '/a-content/theme', $this->site . '/b-uploads/photo' ],
			array_map( static fn ( array $row ): string => Bytes::base64url_decode( (string) $row['destination'] ), $this->build( $report, $plan ) )
		);
	}

	public function test_a_review_that_is_not_inline_reads_a_wide_live_folder(): void {
		mkdir( $this->site . '/uploads' );
		for ( $i = 0; $i < 2100; ++$i ) {
			touch( $this->site . '/uploads/existing-' . $i );
		}
		mkdir( $this->files . $this->site . '/uploads', 0700 );
		file_put_contents( $this->files . $this->site . '/uploads/new.txt', 'new' );
		$report = implode( "\n", $this->staged() ) . "\n";
		$rows   = self::by_path( $this->build( $report ) );
		self::assertSame( 'create', $rows[ $this->site . '/uploads/new.txt' ]['action'] );
		// The inline preview of a request defers such a folder to a background review.
		$handle = fopen( $this->root . '/entries.jsonl', 'rb' );
		self::assertIsResource( $handle );
		try {
			ApplyManifest::build( new ApplyPlan( [ $this->site ], [] ), $this->files, $handle, stat( $this->root )['dev'], ApplyManifest::MAX_BYTES, true );
			self::fail( 'An inline preview must defer a wide folder.' );
		} catch ( InvalidArgument $refused ) {
			self::assertSame( 'file_plan_large', $refused->context()['code'] ?? null );
		} finally {
			fclose( $handle );
		}
	}

	public function test_an_identical_file_is_kept_with_the_digests_that_bind_it(): void {
		file_put_contents( $this->site . '/same.txt', 'same' );
		file_put_contents( $this->files . $this->site . '/same.txt', 'same' );
		$row = self::by_path( $this->build( implode( "\n", $this->staged() ) . "\n" ) )[ $this->site . '/same.txt' ];
		self::assertSame( [ 'keep', 'identical_contents', 0644 ], [ $row['action'], $row['reason'], $row['mode'] ] );
		self::assertSame( [ hash( 'sha256', 'same' ), hash( 'sha256', 'same' ) ], [ $row['source'], $row['original'] ] );
		self::assertSame( ApplyManifest::identity( $this->files . $this->site . '/same.txt' ) . '/' . ApplyManifest::identity( $this->site . '/same.txt' ), $row['identity'] );
	}

	/**
	 * Selections and the bytes that a request may read for them: sizes of the staged files,
	 * whether they replace live files of the same size, the limit, and whether it is refused.
	 *
	 * @return iterable<string, array{0: list<int>, 1: bool, 2: int, 3: bool}>
	 */
	public static function budgets(): iterable {
		yield 'a file of the limit' => [ [ 10 ], false, 10, false ];
		yield 'a file of a byte more' => [ [ 11 ], false, 10, true ];
		yield 'two files that fill the limit' => [ [ 5, 5 ], false, 10, false ];
		yield 'two files beyond it' => [ [ 6, 6 ], false, 10, true ];
		yield 'three files beyond it' => [ [ 4, 4, 4 ], false, 10, true ];
		yield 'a replacement that reads both files' => [ [ 4 ], true, 7, true ];
	}

	/**
	 * @param list<int> $sizes Sizes of the staged files.
	 * @param bool      $replace Whether each replaces a live file of its size.
	 * @param int       $limit Bytes that the request may read.
	 * @param bool      $refused Whether the selection needs a background review.
	 */
	#[DataProvider( 'budgets' )]
	public function test_the_bytes_that_a_preview_reads_are_counted_over_all_files( array $sizes, bool $replace, int $limit, bool $refused ): void {
		foreach ( $sizes as $number => $size ) {
			file_put_contents( $this->files . $this->site . '/file-' . $number, str_repeat( 'n', $size ) );
			if ( $replace ) {
				file_put_contents( $this->site . '/file-' . $number, str_repeat( 'o', $size ) );
			}
		}
		$report = implode( "\n", $this->staged() ) . "\n";
		if ( $refused ) {
			$this->refused( fn () => $this->build( $report, null, $limit ), InvalidArgument::class, 'This selection needs a background file preview.', 'file_plan_large' );
			return;
		}
		self::assertCount( count( $sizes ), array_filter( $this->build( $report, null, $limit ), ApplyManifest::mutates( ... ) ) );
	}

	public function test_a_file_that_cannot_be_read_stops_the_preview(): void {
		file_put_contents( $this->files . $this->site . '/secret', 'secret' );
		chmod( $this->files . $this->site . '/secret', 0 );
		try {
			if ( is_readable( $this->files . $this->site . '/secret' ) ) {
				self::markTestSkipped( 'This user bypasses file permissions.' );
			}
			$report = implode( "\n", $this->staged() ) . "\n";
			// The refused fopen() also warns.
			$this->refused( fn () => @$this->build( $report ), StorageFailed::class, 'A file in the apply preview cannot be opened.' );
		} finally {
			chmod( $this->files . $this->site . '/secret', 0600 );
		}
	}

	/**
	 * Rows read back from private storage with a field missing or of another type.
	 *
	 * @return iterable<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalid_rows(): iterable {
		$record   = 'The confirmed file plan has an invalid record.';
		$metadata = 'The confirmed file plan has invalid metadata.';
		$row      = ApplyManifest::row( 'cGF0aA', '/site/path', 'create', 'missing_destination' );
		foreach ( [ 'path', 'action', 'reason', 'parent', 'identity' ] as $field ) {
			yield 'no ' . $field => [ array_diff_key( $row, [ $field => true ] ), $record ];
			yield 'a number as ' . $field => [ array_merge( $row, [ $field => 5 ] ), $record ];
		}
		yield 'a destination that is a number' => [ array_merge( $row, [ 'destination' => 5 ] ), $metadata ];
		yield 'permissions as text' => [ array_merge( $row, [ 'mode' => '420' ] ), $metadata ];
		yield 'a source that is a number' => [ array_merge( $row, [ 'source' => 5 ] ), $metadata ];
		yield 'an original that is a number' => [ array_merge( $row, [ 'original' => 5 ] ), $metadata ];
		yield 'a spelling that is a number' => [ array_merge( $row, [ 'spelling' => 5 ] ), $metadata ];
	}

	/**
	 * @param array<string, mixed> $row Row.
	 * @param string               $refusal The refusal.
	 */
	#[DataProvider( 'invalid_rows' )]
	public function test_a_row_read_back_is_checked_field_by_field( array $row, string $refusal ): void {
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( $refusal );
		ApplyManifest::checked( $row );
	}

	public function test_a_row_of_an_earlier_inline_manifest_reads_its_path_as_its_destination(): void {
		$row = ApplyManifest::row( 'cGF0aA', '/site/path', 'create', 'missing_destination' );
		unset( $row['destination'] );
		self::assertSame( 'cGF0aA', ApplyManifest::checked( $row )['destination'] );
		self::assertNull( ApplyManifest::checked( ApplyManifest::row( 'cGF0aA', null, 'skip', 'outside_roots' ) )['destination'] );
		$this->expectException( StorageFailed::class );
		ApplyManifest::checked( 'row' );
	}

	public function test_a_row_that_names_another_spelling_keeps_it_and_shows_both_with_everything_outside_ascii_escaped(): void {
		$row = ApplyManifest::row( 'cGF0aA', "/site/Stra\u{df}e/cafe\u{301}.jpg", 'refuse', 'equated_destination', '/site/strasse' );
		self::assertSame( Bytes::base64url_encode( '/site/strasse' ), $row['spelling'] );
		self::assertSame( $row, ApplyManifest::checked( $row ) );
		self::assertSame(
			[
				'action'      => 'refuse',
				'path'        => "/site/Stra\u{df}e/cafe\u{301}.jpg",
				'source'      => 'path',
				'destination' => "/site/Stra\u{df}e/cafe\u{301}.jpg",
				'reason'      => 'equated_destination',
				// The other spelling, and the destination's own as far as that spelling goes.
				'spelling'    => '/site/strasse',
				'spelled'     => '/site/Stra\\u00dfe',
			],
			ApplyManifest::display( $row )
		);
		$file = ApplyManifest::row( 'cGF0aA', "/site/caf\u{e9}.jpg", 'refuse', 'equatable_destinations', "/site/cafe\u{301}.jpg" );
		self::assertSame( [ '/site/cafe\\u0301.jpg', '/site/caf\\u00e9.jpg' ], [ ApplyManifest::display( $file )['spelling'], ApplyManifest::display( $file )['spelled'] ] );
		// A row without another spelling shows none, nor one without a destination.
		$plain = ApplyManifest::row( 'cGF0aA', '/site/path', 'create', 'missing_destination' );
		self::assertArrayNotHasKey( 'spelling', $plain );
		self::assertArrayNotHasKey( 'spelling', ApplyManifest::checked( $plain ) );
		self::assertArrayNotHasKey( 'spelling', ApplyManifest::display( $plain ) );
		self::assertSame( [ 'action', 'path', 'source', 'destination', 'reason' ], array_keys( ApplyManifest::display( [ 'destination' => null ] + $row ) ) );
	}

	public function test_an_identity_is_read_again_after_another_process_wrote_the_file_in_place(): void {
		$file = $this->root . '/file';
		file_put_contents( $file, 'short' );
		$before = ApplyManifest::identity( $file );
		// Another process writes the file in place: PHP's cache of the last file's status in this
		// process still describes it as it was.
		$process = proc_open( [ PHP_BINARY, '-n', '-r', 'file_put_contents( $argv[1], "a longer content" ) || exit( 1 );', $file ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ) );
		self::assertNotSame( $before, ApplyManifest::identity( $file ) );
		self::assertSame( '16', explode( ':', ApplyManifest::identity( $file ) )[5] );
	}

	public function test_the_parent_of_a_destination_is_a_canonical_folder(): void {
		mkdir( $this->root . '/real/sub', 0700, true );
		symlink( $this->root . '/real', $this->site . '/linked' );
		file_put_contents( $this->site . '/file', 'file' );
		foreach ( [
			'below a link' => $this->site . '/linked/sub/new.txt',
			'below a file' => $this->site . '/file/new.txt',
		] as $case => $destination ) {
			try {
				ApplyManifest::parent_identity( $destination );
				self::fail( 'The parent must be refused: ' . $case );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'A live destination parent is unavailable.', $refused->getMessage(), $case );
			}
		}
		// A folder that is missing binds the nearest one that exists.
		self::assertStringStartsWith( Bytes::base64url_encode( $this->site ) . ':', ApplyManifest::parent_identity( $this->site . '/new/deeper/file' ) );
	}

	public function test_the_identity_of_a_parent_is_read_again_after_another_process_changed_it(): void {
		$destination = $this->site . '/new.txt';
		$before      = ApplyManifest::parent_identity( $destination );
		$process     = proc_open( [ PHP_BINARY, '-n', '-r', 'chmod( $argv[1], 0750 ) || exit( 1 );', $this->site ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ) );
		self::assertNotSame( $before, ApplyManifest::parent_identity( $destination ) );
	}
}
