<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ChunkDigest;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The block digest of a large file (ADR 0041): its format, which a sealed review and the apply
 * compare across requests and versions, the cursor that carries it from one tick to the next,
 * and the files it verifies.
 */
final class ChunkDigestCursorTest extends TestCase {

	/**
	 * The block of the documented format, written out: a sealed review of another version holds
	 * digests over blocks of this size, so a changed ChunkDigest::BLOCK must fail these tests.
	 */
	private const int MEBIBYTE = 1048576;

	private string $directory;
	private string $path;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'chunk-cursor' );
		$this->path      = $this->directory . '/file';
		file_put_contents( $this->path, str_repeat( 'a', self::MEBIBYTE ) . str_repeat( 'b', self::MEBIBYTE ) . 'end' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/** The documented digest: a chain over the length and the SHA-256 of each block of 1 MiB. */
	private static function documented( string $content ): string {
		$chain = hash( 'sha256', "backups-for-restic file v1\0" . strlen( $content ) );
		foreach ( str_split( $content, self::MEBIBYTE ) as $block ) {
			$chain = hash( 'sha256', $chain . pack( 'N', strlen( $block ) ) . hash( 'sha256', $block, true ) );
		}
		return 'c1:' . $chain;
	}

	public function test_the_digest_is_the_documented_chain_over_blocks_of_one_mebibyte(): void {
		$cursor = [];
		self::assertSame( self::documented( (string) file_get_contents( $this->path ) ), ChunkDigest::advance( $this->path, INF, $cursor ) );
		self::assertSame( 2 * self::MEBIBYTE + 3, $cursor['offset'] );
	}

	public function test_a_file_that_grew_in_place_after_its_verification_is_read_to_its_new_end(): void {
		$cursor = [];
		$before = ChunkDigest::advance( $this->path, INF, $cursor );
		// Another process appends to the file in place: the same inode, which PHP's cache of the
		// last file's status in this process still describes as it was.
		$process = proc_open( [ PHP_BINARY, '-n', '-r', 'file_put_contents( $argv[1], "more", FILE_APPEND ) || exit( 1 );', $this->path ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ) );
		$cursor = [];
		$after  = ChunkDigest::advance( $this->path, INF, $cursor );
		self::assertNotSame( $before, $after );
		self::assertSame( self::documented( (string) file_get_contents( $this->path ) ), $after );
	}

	/**
	 * Cursors that no tick of this file left: another file's, a place that is no block boundary
	 * or beyond the end, and a chain that is no digest.
	 *
	 * @return iterable<string, array{0: array<string, mixed>}>
	 */
	public static function foreign_cursors(): iterable {
		yield 'another identity' => [ [ 'identity' => 'another file' ] ];
		yield 'an offset as text' => [ [ 'offset' => (string) ChunkDigest::BLOCK ] ];
		yield 'a negative offset' => [ [ 'offset' => -ChunkDigest::BLOCK ] ];
		yield 'an offset beyond the end' => [ [ 'offset' => 3 * ChunkDigest::BLOCK ] ];
		yield 'an offset inside a block' => [ [ 'offset' => 5 ] ];
		yield 'a chain that is no digest' => [ [ 'chain' => 'abc' ] ];
		yield 'a chain that is a number' => [ [ 'chain' => 5 ] ];
	}

	/**
	 * @param array<string, mixed> $changes Fields of the cursor of a first block that differ.
	 */
	#[DataProvider( 'foreign_cursors' )]
	public function test_a_cursor_that_no_tick_of_this_file_left_is_refused( array $changes ): void {
		$cursor = [];
		self::assertNull( ChunkDigest::advance( $this->path, 0.0, $cursor ) );
		$cursor = array_merge( $cursor, $changes, [ 'stable' => true ] );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A file changed during its incremental verification.' );
		ChunkDigest::advance( $this->path, INF, $cursor );
	}

	public function test_a_complete_cursor_gives_the_digest_without_reading_on(): void {
		$cursor           = [];
		$digest           = ChunkDigest::advance( $this->path, INF, $cursor );
		$cursor['stable'] = true;
		self::assertSame( $digest, ChunkDigest::advance( $this->path, 0.0, $cursor ) );
		self::assertSame( 2 * ChunkDigest::BLOCK + 3, $cursor['offset'] );
	}

	public function test_a_file_with_a_second_link_or_behind_a_link_or_of_another_type_is_not_verified(): void {
		$cases = [];
		link( $this->path, $this->directory . '/second' );
		$cases['a second link'] = $this->path;
		mkdir( $this->directory . '/real' );
		file_put_contents( $this->directory . '/real/file', 'content' );
		symlink( $this->directory . '/real', $this->directory . '/linked' );
		$cases['a file behind a linked folder'] = $this->directory . '/linked/file';
		// A socket with one link, as a file has. It is made with a relative name, as a socket's
		// path is limited to about a hundred bytes.
		$directory = (string) getcwd();
		chdir( $this->directory );
		try {
			$socket = stream_socket_server( 'unix://socket' );
		} finally {
			chdir( $directory );
		}
		self::assertNotFalse( $socket );
		$cases['a socket'] = $this->directory . '/socket';
		try {
			foreach ( $cases as $case => $path ) {
				$cursor = [];
				try {
					ChunkDigest::advance( $path, INF, $cursor );
					self::fail( 'The file must not be verified: ' . $case );
				} catch ( StorageFailed $refused ) {
					self::assertSame( 'A file selected for verification is no longer regular.', $refused->getMessage(), $case );
				}
			}
		} finally {
			fclose( $socket );
			unlink( $this->directory . '/socket' );
		}
		// The file and its second link both, as the caller expects them.
		$cursor = [];
		self::assertNotNull( ChunkDigest::advance( $this->path, INF, $cursor, 2 ) );
	}

	public function test_a_file_that_cannot_be_read_stops_its_verification(): void {
		chmod( $this->path, 0 );
		try {
			if ( is_readable( $this->path ) ) {
				self::markTestSkipped( 'This user bypasses file permissions.' );
			}
			$cursor = [];
			// The refused fopen() also warns.
			@ChunkDigest::advance( $this->path, INF, $cursor );
			self::fail( 'An unreadable file must not be verified.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file could not be opened for verification.', $refused->getMessage() );
		} finally {
			chmod( $this->path, 0600 );
		}
	}
}
