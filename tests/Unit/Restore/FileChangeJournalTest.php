<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\FileChange;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The journal record of one entry: a record that is damaged, belongs to another entry or is no
 * plain file stops the review, the undo and a retried apply instead of being acted on (ADR
 * 0041: only a damaged record, a failed write of the plugin's own records and an unforeseen
 * refusal of the file system stop an undo), and every record that the apply can write reads
 * back.
 */
final class FileChangeJournalTest extends TestCase {

	private string $root;
	private string $site;
	private string $staging;
	private string $journal;
	private string $path;

	protected function setUp(): void {
		$this->root    = TempDir::create( 'file-change-journal' );
		$this->site    = $this->root . '/site';
		$this->path    = $this->site . '/selected.php';
		$this->staging = $this->root . '/files';
		$this->journal = $this->root . '/journal';
		mkdir( $this->site, 0700 );
		mkdir( $this->staging . $this->site, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/** A worker of the entry's journal, as each tick makes one. */
	private function change( string $scope = 'legacy', ?string $journal = null ): FileChange {
		return new FileChange( new ApplyPlan( [ $this->site ], [ $this->journal ] ), $this->staging, $journal ?? $this->journal, null, $scope );
	}

	/**
	 * Applies a created file and returns the record that the apply left.
	 *
	 * @return array<string, mixed>
	 */
	private function created(): array {
		file_put_contents( $this->staging . $this->path, 'new' );
		self::assertTrue( $this->change()->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF ) );
		self::assertSame( 'remove', $this->change()->undo_action( $this->path, 'create' ) );
		return $this->record();
	}

	/**
	 * The entry's record as it is on disk.
	 *
	 * @return array<string, mixed>
	 */
	private function record(): array {
		return json_decode( (string) file_get_contents( $this->journal . '/entry.json' ), true, flags: JSON_THROW_ON_ERROR );
	}

	/**
	 * Damaged records: the changes to a created file's record, the keys taken out of it and
	 * the start of the refusal.
	 *
	 * @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2: string}>
	 */
	public static function damaged(): iterable {
		$another = hash( 'sha256', '/another/file.php' . "\0" . '/another/file.php' );
		yield 'the record of another entry' => [ [ 'path' => $another ], [], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'the record of another action' => [ [ 'action' => 'mkdir' ], [], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'an unknown phase' => [ [ 'phase' => 'applied' ], [], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'no phase' => [ [], [ 'phase' ], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'permissions as text' => [ [ 'mode' => '420' ], [], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'no permissions' => [ [], [ 'mode' ], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'negative permissions' => [ [ 'mode' => -1 ], [], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'permissions beyond the nine bits' => [ [ 'mode' => 01000 ], [], 'The file change journal is damaged or belongs to another entry.' ];
		yield 'a parent that is no identity' => [ [ 'parent' => 'site' ], [], 'The file change journal has an invalid identity.' ];
		yield 'a parent device as text' => [
			[
				'parent' => [
					'dev' => '1',
					'ino' => 2,
				],
			],
			[],
			'The file change journal has an invalid identity.',
		];
		yield 'a parent inode as text' => [
			[
				'parent' => [
					'dev' => 1,
					'ino' => '2',
				],
			],
			[],
			'The file change journal has an invalid identity.',
		];
		yield 'a candidate without an inode' => [ [ 'candidate' => [ 'dev' => 1 ] ], [], 'The file change journal has an invalid identity.' ];
		yield 'no identity of the file before' => [ [], [ 'previous' ], 'The file change journal has an invalid identity.' ];
		yield 'no parent' => [ [ 'parent' => null ], [], 'The file change journal has no parent identity.' ];
		yield 'an owner as text' => [ [ 'uid' => '1000' ], [], 'The file change journal has invalid file metadata.' ];
		yield 'no group' => [ [], [ 'gid' ], 'The file change journal has invalid file metadata.' ];
		yield 'a fraction of a second' => [ [ 'mtime' => 1.5 ], [], 'The file change journal has invalid file metadata.' ];
		yield 'a source that is no digest' => [ [ 'source' => 'new' ], [], 'The file change journal has an invalid digest.' ];
		yield 'a source as a number' => [ [ 'source' => 7 ], [], 'The file change journal has an invalid digest.' ];
		yield 'a digest of another protocol' => [ [ 'original' => 'c2:' . str_repeat( 'a', 64 ) ], [], 'The file change journal has an invalid digest.' ];
		yield 'no installed attributes' => [ [], [ 'installed' ], 'The file change journal has an invalid digest.' ];
	}

	/**
	 * A damaged record stops the review, the undo and a retried apply of its entry, which
	 * leave the live file as it is.
	 *
	 * @param array<string, mixed> $changes Fields that the damage changes.
	 * @param list<string>         $missing Fields that it removes.
	 * @param string               $refusal The refusal.
	 */
	#[DataProvider( 'damaged' )]
	public function test_a_damaged_record_stops_the_review_the_undo_and_a_retry( array $changes, array $missing, string $refusal ): void {
		$record = array_merge( $this->created(), $changes );
		foreach ( $missing as $key ) {
			unset( $record[ $key ] );
		}
		file_put_contents( $this->journal . '/entry.json', json_encode( $record, JSON_THROW_ON_ERROR ) );
		$calls = [
			'review' => fn () => $this->change()->undo_review( $this->path, 'create' ),
			'undo'   => fn () => $this->change( 'undo' )->undo( $this->path, 'create', INF, 'remove' ),
			'retry'  => fn () => $this->change()->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF ),
			'count'  => fn () => $this->change()->started( $this->path, 'create' ),
		];
		foreach ( $calls as $name => $call ) {
			try {
				$call();
				self::fail( 'The ' . $name . ' must not read a damaged record.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( $refusal, $refused->getMessage(), $name );
			}
		}
		self::assertSame( 'new', file_get_contents( $this->path ) );
	}

	public function test_a_record_longer_than_four_kibibytes_is_refused_and_one_of_exactly_that_length_is_read(): void {
		$record = $this->created();
		$text   = json_encode( $record, JSON_THROW_ON_ERROR );
		// JSON allows white space after the value: the same record at the largest length read,
		// and one byte longer.
		file_put_contents( $this->journal . '/entry.json', str_pad( $text, 4096 ) );
		self::assertSame( 'remove', $this->change()->undo_action( $this->path, 'create' ) );
		file_put_contents( $this->journal . '/entry.json', str_pad( $text, 4097 ) );
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'The file change journal is damaged or belongs to another entry.' );
		$this->change()->undo_review( $this->path, 'create' );
	}

	public function test_every_permission_that_a_replaced_file_can_have_is_recorded_and_put_back(): void {
		// A file that every user may change, and one that none may: both are permissions that a
		// live file can have, and the record of either reads back.
		file_put_contents( $this->path, 'old' );
		chmod( $this->path, 0777 );
		file_put_contents( $this->staging . $this->path, 'new' );
		self::assertTrue( $this->change()->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		self::assertSame( 0777, $this->record()['mode'] );
		clearstatcache();
		self::assertSame( 0777, fileperms( $this->path ) & 07777 );
		self::assertSame(
			[
				'outcome' => 'restored',
				'reason'  => 'undo_journal',
			],
			$this->change( 'undo' )->undo( $this->path, 'replace', INF, 'restore' )
		);
		clearstatcache();
		self::assertSame( 'old', file_get_contents( $this->path ) );
		self::assertSame( 0777, fileperms( $this->path ) & 07777 );

		// No permission at all, which only root can read and therefore replace: the record that
		// such an apply writes reads back too.
		$this->journal = $this->root . '/journal-none';
		chmod( $this->path, 0644 );
		self::assertTrue( $this->change()->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		$record         = $this->record();
		$record['mode'] = 0;
		file_put_contents( $this->journal . '/entry.json', json_encode( $record, JSON_THROW_ON_ERROR ) );
		self::assertSame( 'restore', $this->change()->undo_action( $this->path, 'replace' ) );
	}

	public function test_a_record_names_the_installed_attributes_as_earlier_versions_wrote_them(): void {
		// An apply that a later version undoes, or an undo of an earlier version's apply, compares
		// these digests: a directory's leaves out its time, which its later children change, a
		// file's includes it.
		$record = $this->created();
		clearstatcache();
		$stat = lstat( $this->path );
		self::assertSame( hash( 'sha256', implode( '|', [ $stat['mode'], $stat['uid'], $stat['gid'], $stat['mtime'] ] ) ), $record['installed'] );
		$folder = $this->site . '/folder';
		mkdir( $this->staging . $folder, 0700 );
		self::assertTrue( $this->change( 'legacy', $this->root . '/journal-folder' )->apply( $folder, 'mkdir', null, null, INF ) );
		$made = json_decode( (string) file_get_contents( $this->root . '/journal-folder/entry.json' ), true, flags: JSON_THROW_ON_ERROR );
		clearstatcache();
		$stat = lstat( $folder );
		self::assertSame( hash( 'sha256', implode( '|', [ $stat['mode'], $stat['uid'], $stat['gid'], 0 ] ) ), $made['installed'] );
	}

	public function test_a_record_with_a_second_name_or_behind_a_link_is_not_read(): void {
		$record = $this->created();
		// A second link to the record: whatever changes the other name changes the record.
		link( $this->journal . '/entry.json', $this->root . '/second-name' );
		try {
			$this->change()->undo_review( $this->path, 'create' );
			self::fail( 'A record with a second link must not be read.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file change requires a canonical regular file.', $refused->getMessage() );
		}
		unlink( $this->root . '/second-name' );
		self::assertSame( 'remove', $this->change()->undo_action( $this->path, 'create' ) );
		// A link at the record's name, to a copy of it.
		file_put_contents( $this->root . '/copy.json', json_encode( $record, JSON_THROW_ON_ERROR ) );
		unlink( $this->journal . '/entry.json' );
		symlink( $this->root . '/copy.json', $this->journal . '/entry.json' );
		try {
			$this->change( 'undo' )->undo( $this->path, 'create', INF, 'remove' );
			self::fail( 'A link at the record must not be read.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file change requires a canonical regular file.', $refused->getMessage() );
		}
		self::assertSame( 'new', file_get_contents( $this->path ) );
	}

	public function test_a_record_that_is_no_regular_file_is_not_read(): void {
		$this->created();
		// A socket at the record's name, with one link as a file has. It is made with a relative
		// name, as a socket's path is limited to about a hundred bytes.
		unlink( $this->journal . '/entry.json' );
		$directory = (string) getcwd();
		chdir( $this->journal );
		try {
			$socket = stream_socket_server( 'unix://entry.json' );
		} finally {
			chdir( $directory );
		}
		self::assertNotFalse( $socket );
		try {
			$this->change()->undo_review( $this->path, 'create' );
			self::fail( 'A record that is no regular file must not be read.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file change requires a canonical regular file.', $refused->getMessage() );
		} finally {
			fclose( $socket );
			unlink( $this->journal . '/entry.json' );
		}
		self::assertSame( 'new', file_get_contents( $this->path ) );
	}

	public function test_a_file_in_place_of_the_journal_is_a_record_that_cannot_be_read(): void {
		$this->created();
		// Something put a file, one that may even be searched like a folder, in place of the
		// entry's journal: its record cannot be looked up, which is not a missing record. A
		// missing one would mean that nothing was attempted, and the undo would leave the file.
		TempDir::remove( $this->journal );
		file_put_contents( $this->journal, 'not a journal' );
		chmod( $this->journal, 0700 );
		try {
			$this->change()->undo_review( $this->path, 'create' );
			self::fail( 'A journal that cannot be read must not count as missing.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The file change journal cannot be read.', $refused->getMessage() );
		}
		self::assertSame( 'new', file_get_contents( $this->path ) );
	}

	public function test_an_entry_whose_journal_folder_is_gone_or_closed_is_refused_before_its_first_record(): void {
		file_put_contents( $this->staging . $this->path, 'new' );
		// The apply's folder of journals is gone: nothing is created in its place.
		$workspace = $this->root . '/workspace';
		try {
			$this->change( 'apply', $workspace . '/item-0' )->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF );
			self::fail( 'An entry without its journal folder must not be applied.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file change directory is no longer a canonical directory.', $refused->getMessage() );
		}
		self::assertFileDoesNotExist( $workspace );
		self::assertFileDoesNotExist( $this->path );
		// The folder lets the worker search it, but not add a name.
		mkdir( $workspace, 0500 );
		try {
			if ( is_writable( $workspace ) ) {
				self::markTestSkipped( 'This user bypasses directory write permissions.' );
			}
			// The refused mkdir() also warns.
			@$this->change( 'apply', $workspace . '/item-0' )->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF );
			self::fail( 'An entry whose journal cannot be created must not be applied.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The file apply journal could not be created.', $refused->getMessage() );
		} finally {
			chmod( $workspace, 0700 );
		}
		self::assertSame( [ '.', '..' ], scandir( $workspace ) );
		self::assertFileDoesNotExist( $this->path );
	}

	/**
	 * Records that name this undo without completing the entry: one in which the apply's
	 * record carries the name, and a restore record of a file that the apply created.
	 *
	 * @return iterable<string, array{0: string}>
	 */
	public static function named_without_completion(): iterable {
		yield 'the apply\'s record' => [ 'done' ];
		yield 'a restore record' => [ 'restore' ];
	}

	/**
	 * A retry counts a removal as its own only from the record that completes it: a record of
	 * another phase that names this undo proves nothing, and the file that someone else
	 * removed counts as unchanged, with its record left as it is.
	 *
	 * @param string $phase Phase of the record.
	 */
	#[DataProvider( 'named_without_completion' )]
	public function test_a_record_that_names_the_undo_counts_a_removal_only_once_it_completes_the_entry( string $phase ): void {
		$record          = $this->created();
		$record['phase'] = $phase;
		$record['undo']  = 'undo';
		$text            = json_encode( $record, JSON_THROW_ON_ERROR );
		file_put_contents( $this->journal . '/entry.json', $text );
		unlink( $this->path );
		self::assertSame(
			[
				'outcome' => 'unchanged',
				'reason'  => 'removed_since_apply',
			],
			$this->change( 'undo' )->undo( $this->path, 'create', INF, 'remove' )
		);
		self::assertSame( $text, file_get_contents( $this->journal . '/entry.json' ) );
		self::assertNull( $this->change( 'undo' )->reverted( $this->path, 'create' ) );
	}

	public function test_an_entry_whose_record_names_no_staged_digest_is_kept(): void {
		// Nothing proves that the live file is what the apply staged: the entry is kept, and the
		// undo goes on.
		$record           = $this->created();
		$record['source'] = null;
		file_put_contents( $this->journal . '/entry.json', json_encode( $record, JSON_THROW_ON_ERROR ) );
		self::assertSame(
			[
				'action' => 'keep',
				'reason' => 'changed_since_apply',
			],
			$this->change()->undo_review( $this->path, 'create' )
		);
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'changed_since_apply',
			],
			$this->change( 'undo' )->undo( $this->path, 'create', INF, 'remove' )
		);
		self::assertSame( 'new', file_get_contents( $this->path ) );
	}
}
