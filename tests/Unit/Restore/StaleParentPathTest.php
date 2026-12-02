<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\ChunkDigest;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\DiskFilePlan;
use BackupsForRestic\Restore\FileVerification;
use BackupsForRestic\Restore\KeptList;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The checks of the restore code that read a file only at its canonical path, with
 * realpath( $file ) === $file, after clearing PHP's caches for that file. PHP keeps the real
 * path of every folder that it resolved for two minutes (realpath_cache_ttl), and clearing the
 * cache for one path leaves the real paths of its parents. A parent that another process
 * replaced with a link after this process resolved the file must make the check fail: the
 * file may then be anywhere. Only another process can make that change here, as PHP's own
 * rename() and symlink() clear the cache of the process that calls them.
 */
final class StaleParentPathTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'stale-parent' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * Runs PHP code in another process, which writes to this test's own output, not to a pipe:
	 * reading a pipe would make this process forget the status of the last path it looked at.
	 */
	private static function elsewhere( string $code ): void {
		$process = proc_open( [ PHP_BINARY, '-n', '-r', $code ], [], $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ), 'The other process could not change the folder.' );
	}

	/**
	 * Moves a folder aside and links its name to it, in another process.
	 */
	private static function replace_with_link( string $folder ): void {
		$quoted = var_export( $folder, true );
		self::elsewhere( 'exit( rename( ' . $quoted . ', ' . $quoted . ' . ".moved" ) && symlink( ' . $quoted . ' . ".moved", ' . $quoted . ' ) ? 0 : 1 );' );
		clearstatcache();
		self::assertTrue( is_link( $folder ), 'The parent is a link now.' );
	}

	/**
	 * A kept entry, as an undo writes one.
	 *
	 * @return array<string, mixed>
	 */
	private static function row( int $number ): array {
		return ApplyManifest::row( Bytes::base64url_encode( '/site/file-' . $number ), '/site/file-' . $number, 'keep', 'changed_since_apply' );
	}

	/**
	 * The live file of a verification, which this process has read once.
	 *
	 * @return array{string, string} The file and the SHA-256 of its content.
	 */
	private function live_file(): array {
		$folder = $this->directory . '/site/wp-content';
		mkdir( $folder, 0700, true );
		$file = $folder . '/page.html';
		file_put_contents( $file, str_repeat( 'live content ', 100 ) );
		return [ $file, hash( 'sha256', (string) file_get_contents( $file ) ) ];
	}

	public function test_an_incremental_verification_refuses_a_file_below_a_parent_that_became_a_link(): void {
		[ $file ] = $this->live_file();
		$cursor   = [];
		self::assertTrue( ChunkDigest::valid( (string) ChunkDigest::advance( $file, microtime( true ) + 30, $cursor ) ) );
		self::replace_with_link( $this->directory . '/site' );

		$cursor = [];
		try {
			ChunkDigest::advance( $file, microtime( true ) + 30, $cursor );
			self::fail( 'A file below a link may be anywhere.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file selected for verification is no longer regular.', $refused->getMessage() );
		}
	}

	public function test_a_verification_does_not_match_a_file_below_a_parent_that_became_a_link(): void {
		[ $file, $digest ] = $this->live_file();
		mkdir( $this->directory . '/private', 0700 );
		$verification = new FileVerification( $this->directory . '/private', 'job' );
		self::assertTrue( $verification->matches( $file, $digest, 1 ) );
		self::replace_with_link( $this->directory . '/site' );

		self::assertFalse( $verification->matches( $file, $digest, 1 ), 'A file below a link may be anywhere.' );
	}

	public function test_the_kept_entries_refuse_a_page_below_a_parent_that_became_a_link(): void {
		$kept = $this->directory . '/apply/kept';
		mkdir( $kept, 0700, true );
		$list   = new KeptList( $kept );
		$digest = $list->append( 0, null, self::row( 0 ) );
		// The second entry reads the counted page: this process resolves it, its parents with it.
		$digest = $list->append( 1, $digest, self::row( 1 ) );
		self::replace_with_link( $this->directory . '/apply' );

		try {
			$list->append( 2, $digest, self::row( 2 ) );
			self::fail( 'A page below a link may be anywhere.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file of the kept entries is missing or unreadable.', $refused->getMessage() );
		}
	}

	public function test_a_file_plan_refuses_its_sealed_header_below_a_parent_that_became_a_link(): void {
		$directory = $this->directory . '/apply/plan';
		mkdir( $directory, 0700, true );
		$plan = new DiskFilePlan( $directory );
		$plan->put( 'rows', 0, self::row( 0 ) );
		$digest = $plan->seal( 'apply', 'restore', true, false, [ 'rows' => 1 ], 1, 0, 0 );
		self::assertSame( 1, ( new DiskFilePlan( $directory ) )->open( $digest )['entries'] );
		self::replace_with_link( $this->directory . '/apply' );

		try {
			( new DiskFilePlan( $directory ) )->open( $digest );
			self::fail( 'A sealed header below a link may be anywhere.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A bounded private file plan component is unreadable.', $refused->getMessage() );
		}
	}

	public function test_a_spelling_index_below_a_parent_that_became_a_link_is_refused(): void {
		$folder = $this->directory . '/site/uploads';
		mkdir( $folder, 0700, true );
		touch( $folder . '/a.txt' );
		touch( $folder . '/b.txt' );
		$workspace = $this->directory . '/apply/spelling';
		mkdir( $workspace, 0700, true );
		// The first worker reads the folder's names once the second of its last change is over;
		// the second one opens the index that the first left: this process resolves its files.
		self::assertTrue( ( new DirectorySpellings( $workspace, microtime( true ) + 30 ) )->unique( $folder, 'c.txt' ) );
		self::assertTrue( ( new DirectorySpellings( $workspace, microtime( true ) + 30 ) )->unique( $folder, 'c.txt' ) );
		self::replace_with_link( $this->directory . '/apply' );

		try {
			( new DirectorySpellings( $workspace, microtime( true ) + 30 ) )->unique( $folder, 'c.txt' );
			self::fail( 'An index below a link may be anywhere.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A directory spelling index is no longer a private regular file.', $refused->getMessage() );
		}
	}
}
