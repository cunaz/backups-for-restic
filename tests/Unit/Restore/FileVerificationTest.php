<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ChunkDigest;
use BackupsForRestic\Restore\FileVerification;
use BackupsForRestic\Restore\FileWorkPending;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What counts as a verified file: a plain file at its canonical path with the expected links
 * and digest, read again after a change that this process made in place, and, for a large one,
 * the private checkpoint that carries its verification from one tick to the next, read up to
 * its bound and refused when it is damaged.
 */
final class FileVerificationTest extends TestCase {

	private string $directory;
	private string $path;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'file-verification' );
		$this->path      = $this->directory . '/file';
		mkdir( $this->directory . '/item' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	private function verifier(): FileVerification {
		return new FileVerification( $this->directory . '/item', 'job' );
	}

	/** The checkpoint of a large file's verification. */
	private function checkpoint( string $expected ): string {
		return $this->directory . '/item/verify-' . hash( 'sha256', 'job' . "\0" . $this->path . "\0" . $expected . "\0" . '1' ) . '.json';
	}

	/**
	 * Writes a large file, verifies its first block and returns its digest.
	 *
	 * @param bool $stable Whether to wait until the second of the file's last change has passed,
	 *                     so that the next tick may go on from the block it read.
	 */
	private function started( bool $stable = false ): string {
		file_put_contents( $this->path, str_repeat( 'a', 2 * ChunkDigest::BLOCK + 1 ) );
		clearstatcache();
		while ( $stable && time() <= filectime( $this->path ) ) {
			usleep( 10000 );
		}
		$cursor             = [];
		$expected           = (string) ChunkDigest::advance( $this->path, INF, $cursor );
		$verifier           = $this->verifier();
		$verifier->deadline = 0.0;
		try {
			$verifier->matches( $this->path, $expected, 1 );
			self::fail( 'The verification of a large file must take another tick.' );
		} catch ( FileWorkPending ) {
			self::assertFileExists( $this->checkpoint( $expected ) );
		}
		return $expected;
	}

	public function test_a_second_link_made_after_a_verification_in_this_process_is_seen(): void {
		file_put_contents( $this->path, 'content' );
		self::assertTrue( $this->verifier()->matches( $this->path, hash( 'sha256', 'content' ), 1 ) );
		// A link made by this process, which PHP's cache of the last file's status does not see.
		link( $this->path, $this->directory . '/second' );
		self::assertFalse( $this->verifier()->matches( $this->path, hash( 'sha256', 'content' ), 1 ) );
		self::assertTrue( $this->verifier()->matches( $this->path, hash( 'sha256', 'content' ), 2 ) );
	}

	public function test_a_file_behind_a_link_or_of_another_type_does_not_match(): void {
		mkdir( $this->directory . '/real' );
		file_put_contents( $this->directory . '/real/file', 'content' );
		symlink( $this->directory . '/real', $this->directory . '/linked' );
		self::assertFalse( $this->verifier()->matches( $this->directory . '/linked/file', hash( 'sha256', 'content' ), 1 ) );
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
		try {
			self::assertFalse( $this->verifier()->matches( $this->directory . '/socket', 'c1:' . str_repeat( 'a', 64 ), 1 ) );
		} finally {
			fclose( $socket );
			unlink( $this->directory . '/socket' );
		}
	}

	public function test_a_checkpoint_is_read_up_to_four_kibibytes(): void {
		$expected = $this->started( true );
		$file     = $this->checkpoint( $expected );
		$cursor   = (string) file_get_contents( $file );
		// White space inside the object, so that a cut anywhere leaves no JSON.
		$long = substr( $cursor, 0, -1 ) . str_repeat( ' ', 4096 - strlen( $cursor ) ) . '}';
		self::assertSame( 4096, strlen( $long ) );
		file_put_contents( $file, $long );
		self::assertTrue( $this->verifier()->matches( $this->path, $expected, 1 ) );
		// One byte longer, it is not read whole.
		file_put_contents( $file, substr( $cursor, 0, -1 ) . str_repeat( ' ', 4097 - strlen( $cursor ) ) . '}' );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A private incremental file verification checkpoint is invalid.' );
		$this->verifier()->matches( $this->path, $expected, 1 );
	}

	/**
	 * Damaged checkpoints.
	 *
	 * @return iterable<string, array{0: array<string, mixed>|string}>
	 */
	public static function damaged_checkpoints(): iterable {
		yield 'no object' => [ '5' ];
		yield 'no identity' => [ [ 'identity' => null ] ];
		yield 'an offset as text' => [ [ 'offset' => (string) ChunkDigest::BLOCK ] ];
		yield 'no chain' => [ [ 'chain' => null ] ];
	}

	/**
	 * @param array<string, mixed>|string $damage Fields that the damage changes, or what it puts in place.
	 */
	#[DataProvider( 'damaged_checkpoints' )]
	public function test_a_damaged_checkpoint_is_refused( array|string $damage ): void {
		$expected = $this->started();
		$file     = $this->checkpoint( $expected );
		if ( is_string( $damage ) ) {
			file_put_contents( $file, $damage );
		} else {
			$cursor = json_decode( (string) file_get_contents( $file ), true, flags: JSON_THROW_ON_ERROR );
			foreach ( $damage as $key => $value ) {
				if ( null === $value ) {
					unset( $cursor[ $key ] );
				} else {
					$cursor[ $key ] = $value;
				}
			}
			file_put_contents( $file, (string) json_encode( $cursor ) );
		}
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'A private incremental file verification checkpoint is invalid.' );
		$this->verifier()->matches( $this->path, $expected, 1 );
	}
}
