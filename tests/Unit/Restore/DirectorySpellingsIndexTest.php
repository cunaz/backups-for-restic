<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\FileWorkPending;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The private index of a wide folder's names as the next worker reads it back (DirectorySpellings):
 * a checkpoint of the documented layout, the magic, the folder's identity, a salt of 16 bytes, the
 * count of records, the flag of a complete reading and 65,536 bucket heads, each the last record of
 * the names whose keyed digest begins with the bucket's 16 bits, followed by records of the folded
 * digest, the exact digest and the record before in the bucket. A lookup follows at most 512 records,
 * and one that meets a record that is not as a worker writes it fails closed.
 */
final class DirectorySpellingsIndexTest extends TestCase {

	/** Bytes of the magic, the identity, the salt, the count and the flag. */
	private const int HEADER = 10 + 32 + 16 + 4 + 1;

	/** Bytes of the bucket heads. */
	private const int HEADS = 262144;

	/** Bytes of a record. */
	private const int RECORD = 68;

	private string $root;
	private string $folder;
	private string $workspace;

	protected function setUp(): void {
		$this->root      = TempDir::create( 'directory-spellings-index' );
		$this->folder    = $this->root . '/names';
		$this->workspace = $this->root . '/private';
		mkdir( $this->folder, 0700 );
		mkdir( $this->workspace, 0700 );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/** Waits until the last change of the folders lies in an earlier second, as a reading needs. */
	private static function stable( string ...$folders ): void {
		foreach ( $folders as $folder ) {
			clearstatcache( true, $folder );
			while ( time() <= filectime( $folder ) ) {
				usleep( 10000 );
			}
		}
	}

	/** The checkpoint of a folder's index, found by the folder's identity in its header. */
	private function checkpoint( string $folder ): string {
		$identity = hash( 'sha256', ApplyManifest::identity( $folder ), true );
		foreach ( (array) glob( $this->workspace . '/spell-*.head' ) as $head ) {
			if ( substr( (string) file_get_contents( (string) $head ), 10, 32 ) === $identity ) {
				return (string) $head;
			}
		}
		self::fail( 'The folder has no checkpoint.' );
	}

	/**
	 * The checkpoint of an index of the folder with one name that a worker without time began, in
	 * the second of the folder's last change or just after it, and its records rewritten as those of
	 * a complete reading of the one name, so that no test waits for that second to pass.
	 */
	private function indexed(): string {
		touch( $this->folder . '/original' );
		try {
			// Just after that second the reading completes at once.
			self::assertTrue( ( new DirectorySpellings( $this->workspace, 0 ) )->unique( $this->folder, 'original' ) );
		} catch ( FileWorkPending ) {
			// Begun: the reading waits for the second of the folder's last change to pass.
			self::assertTrue( ( new DirectorySpellings( $this->workspace, 0 ) )->known( $this->folder ) );
		}
		$checkpoint = $this->checkpoint( $this->folder );
		self::rewrite( $checkpoint, [ self::entry( $checkpoint, 'original', 0 ) ], [ self::bucket( self::digest( $checkpoint, 'original' ) ) => 1 ] );
		return $checkpoint;
	}

	/** The record of a name of the folder, after the given one in its bucket. */
	private static function entry( string $checkpoint, string $name, int $previous ): string {
		return self::digest( $checkpoint, $name ) . hash( 'sha256', $name, true ) . pack( 'V', $previous );
	}

	/** The keyed digest of a name's folded spelling under the salt of a checkpoint. */
	private static function digest( string $checkpoint, string $name ): string {
		return hash_hmac( 'sha256', ApplyPlan::fold( $name ), substr( (string) file_get_contents( $checkpoint ), 10 + 32, 16 ), true );
	}

	/**
	 * A name whose keyed digest's first three bytes are all different and the first is not zero,
	 * so that its bucket is told apart from any other two of those bytes.
	 */
	private static function distinct_name( string $checkpoint ): string {
		for ( $number = 0; ; ++$number ) {
			$digest = self::digest( $checkpoint, 'sought-' . $number );
			if ( "\0" !== $digest[0] && $digest[0] !== $digest[1] && $digest[1] !== $digest[2] && $digest[0] !== $digest[2] ) {
				return 'sought-' . $number;
			}
		}
	}

	/**
	 * Writes the checkpoint of a complete reading with the given records and heads, as a worker
	 * that read the folder leaves it.
	 *
	 * @param list<string>     $records Records in order, the first one numbered 1.
	 * @param array<int, int>  $heads   Last record by bucket.
	 */
	private static function rewrite( string $checkpoint, array $records, array $heads ): void {
		$body  = (string) file_get_contents( $checkpoint );
		$table = str_repeat( "\0", self::HEADS );
		foreach ( $heads as $bucket => $record ) {
			$table = substr_replace( $table, pack( 'V', $record ), $bucket * 4, 4 );
		}
		file_put_contents( $checkpoint, substr( $body, 0, 10 + 32 + 16 ) . pack( 'V', count( $records ) ) . "\1" . $table . "\0" );
		file_put_contents( substr( $checkpoint, 0, -strlen( '.head' ) ) . '.names', implode( '', $records ) );
	}

	/** The bucket of a keyed digest: its first 16 bits. */
	private static function bucket( string $digest ): int {
		return ord( $digest[0] ) * 256 + ord( $digest[1] );
	}

	/** A record of another name in the same bucket, after the given one. */
	private static function record( int $previous ): string {
		return str_repeat( "\1", 32 ) . str_repeat( "\2", 32 ) . pack( 'V', $previous );
	}

	public function test_a_name_whose_keyed_digest_begins_with_a_zero_byte_is_looked_up_in_its_own_bucket(): void {
		$checkpoint = $this->indexed();
		// The salt is new for every reading, so only about one name in 257 of a review has a digest
		// that begins with a zero byte and goes on with another; a bucket counted from the end of
		// the heads for those fails their lookup, which a review of a wide folder met in most runs.
		$found = [];
		for ( $number = 0, $wanted = 3; $wanted > 0; ++$number ) {
			$digest = self::digest( $checkpoint, 'name-' . $number );
			if ( "\0" === $digest[0] && "\0" !== $digest[1] ) {
				$found[] = 'name-' . $number;
				--$wanted;
			}
		}
		$spellings = new DirectorySpellings( $this->workspace, INF );
		foreach ( $found as $name ) {
			self::assertTrue( $spellings->unique( $this->folder, $name ), $name );
			self::assertTrue( $spellings->unique( $this->folder, strtoupper( $name ) ), $name );
		}
		self::assertFalse( $spellings->unique( $this->folder, 'ORIGINAL' ) );
	}

	public function test_a_lookup_follows_512_records_of_a_bucket_and_refuses_a_513th(): void {
		$checkpoint = $this->indexed();
		$name       = self::distinct_name( $checkpoint );
		$bucket     = self::bucket( self::digest( $checkpoint, $name ) );
		$lengths    = [
			512 => true,
			513 => false,
		];
		foreach ( $lengths as $length => $read ) {
			$records = [];
			for ( $number = 1; $number <= $length; ++$number ) {
				$records[] = self::record( $number - 1 );
			}
			self::rewrite( $checkpoint, $records, [ $bucket => $length ] );
			try {
				self::assertTrue( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, $name ) );
				self::assertTrue( $read, 'A bucket of 513 records was followed to its end.' );
			} catch ( StorageFailed $refused ) {
				self::assertFalse( $read, $refused->getMessage() );
				self::assertSame( 'A directory spelling lookup exceeds its bounded search.', $refused->getMessage() );
			}
		}
	}

	public function test_a_record_that_follows_itself_or_a_later_one_fails_closed(): void {
		$checkpoint = $this->indexed();
		$name       = self::distinct_name( $checkpoint );
		$bucket     = self::bucket( self::digest( $checkpoint, $name ) );
		$damaged    = [
			'itself'      => [ [ self::record( 1 ) ], 1 ],
			'a later one' => [ [ self::record( 2 ), self::record( 0 ) ], 1 ],
		];
		foreach ( $damaged as $what => [ $records, $head ] ) {
			self::rewrite( $checkpoint, $records, [ $bucket => $head ] );
			try {
				( new DirectorySpellings( $this->workspace, INF, true ) )->unique( $this->folder, $name );
				self::fail( 'A record that follows ' . $what . ' was taken for a chain.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'A directory spelling record has an invalid predecessor.', $refused->getMessage(), $what );
			}
		}
	}

	public function test_a_bucket_that_names_a_record_beyond_the_count_fails_closed(): void {
		$checkpoint = $this->indexed();
		$name       = self::distinct_name( $checkpoint );
		self::rewrite( $checkpoint, [ self::record( 0 ), self::record( 1 ) ], [ self::bucket( self::digest( $checkpoint, $name ) ) => 3 ] );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A directory spelling lookup points outside its records.' );
		( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, $name );
	}

	public function test_records_cut_short_after_the_index_was_opened_fail_closed(): void {
		$checkpoint = $this->indexed();
		$spellings  = new DirectorySpellings( $this->workspace, INF );
		self::assertTrue( $spellings->unique( $this->folder, 'original' ) );
		// The open index's records lose their bytes; the next lookup of a name in a bucket with a
		// record reads less than a record.
		file_put_contents( substr( $checkpoint, 0, -strlen( '.head' ) ) . '.names', '' );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A directory spelling record is incomplete.' );
		$spellings->unique( $this->folder, 'original' );
	}

	public function test_a_worker_keeps_four_indexes_open_and_reads_a_fifth_folder_s_back_from_its_checkpoint(): void {
		$folders = [];
		foreach ( [ 'a', 'b', 'c', 'd', 'e' ] as $name ) {
			$folders[ $name ] = $this->root . '/' . $name;
			mkdir( $folders[ $name ], 0700 );
			touch( $folders[ $name ] . '/' . $name );
		}
		self::stable( ...array_values( $folders ) );
		$spellings = new DirectorySpellings( $this->workspace, INF );
		foreach ( [ 'a', 'b', 'c', 'd' ] as $name ) {
			self::assertTrue( $spellings->unique( $folders[ $name ], $name ) );
		}
		// The checkpoint of the first folder is damaged on disk: while its index is open, the
		// worker answers from it.
		file_put_contents( $this->checkpoint( $folders['a'] ), 'damaged' );
		self::assertFalse( $spellings->unique( $folders['a'], 'A' ) );
		// A fifth folder takes the place of the first, which the worker then reads back.
		self::assertTrue( $spellings->unique( $folders['e'], 'e' ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'The checkpoint of a directory spelling index is invalid.' );
		$spellings->unique( $folders['a'], 'A' );
	}

	public function test_an_index_file_that_is_a_link_or_a_folder_is_refused(): void {
		$checkpoint = $this->indexed();
		$records    = substr( $checkpoint, 0, -strlen( '.head' ) ) . '.names';
		$copies     = $this->root . '/copies';
		mkdir( $copies, 0700 );
		$replacements = [
			'checkpoint as a link' => [ $checkpoint, 'link' ],
			'records as a link'    => [ $records, 'link' ],
			'checkpoint as folder' => [ $checkpoint, 'folder' ],
			'records as folder'    => [ $records, 'folder' ],
		];
		foreach ( $replacements as $what => [ $file, $kind ] ) {
			$copy = $copies . '/' . basename( $file );
			copy( $file, $copy );
			unlink( $file );
			if ( 'link' === $kind ) {
				symlink( $copy, $file );
			} else {
				mkdir( $file, 0700 );
			}
			try {
				( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'original' );
				self::fail( 'The index was read through its ' . $what . '.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'A directory spelling index is no longer a private regular file.', $refused->getMessage(), $what );
			}
			is_link( $file ) ? unlink( $file ) : rmdir( $file );
			rename( $copy, $file );
			self::assertTrue( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'original' ), $what );
		}
	}

	public function test_a_new_reading_keeps_no_record_of_the_one_before(): void {
		for ( $number = 0; $number < 200; ++$number ) {
			touch( $this->folder . '/photo-' . $number );
		}
		self::stable( $this->folder );
		self::assertTrue( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'photo-1' ) );
		$records = substr( $this->checkpoint( $this->folder ), 0, -strlen( '.head' ) ) . '.names';
		clearstatcache();
		self::assertSame( 202 * self::RECORD, filesize( $records ) );
		// The folder loses most of its names: the next reading holds the 50 that are left and the
		// two dot entries, and nothing of the reading before.
		for ( $number = 50; $number < 200; ++$number ) {
			unlink( $this->folder . '/photo-' . $number );
		}
		self::stable( $this->folder );
		self::assertFalse( ( new DirectorySpellings( $this->workspace, INF ) )->unique( $this->folder, 'PHOTO-1' ) );
		clearstatcache();
		self::assertSame( 52 * self::RECORD, filesize( $records ) );
	}

	public function test_a_workspace_that_is_no_canonical_folder_is_refused(): void {
		file_put_contents( $this->root . '/file', '' );
		symlink( $this->workspace, $this->root . '/link' );
		foreach ( [ $this->root . '/file', $this->root . '/link', $this->root . '/./private', $this->root . '/absent' ] as $workspace ) {
			try {
				new DirectorySpellings( $workspace, INF );
				self::fail( 'The name index was given the workspace ' . $workspace . '.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'The file preview name-index directory is unavailable.', $refused->getMessage() );
			}
		}
		self::assertFalse( ( new DirectorySpellings( $this->workspace, INF ) )->known( $this->folder ) );
	}
}
