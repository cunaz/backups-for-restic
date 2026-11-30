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
 * A directory that an apply creates: it is prepared in the entry's private item directory,
 * recorded, and renamed into place (ADR 0041). What the worker refuses to prepare or to rename,
 * what it checks right after the rename, and what an undo keeps.
 */
final class FileChangeDirectoryTest extends TestCase {

	private string $root;
	private string $site;
	private string $staging;
	private string $journal;
	private string $folder;
	private string $path;

	protected function setUp(): void {
		$this->root    = TempDir::create( 'file-change-directory' );
		$this->site    = $this->root . '/site';
		$this->folder  = $this->site . '/folder';
		$this->path    = $this->folder . '/album';
		$this->staging = $this->root . '/files';
		$this->journal = $this->root . '/journal';
		mkdir( $this->folder, 0700, true );
		mkdir( $this->staging . $this->path, 0700, true );
	}

	protected function tearDown(): void {
		foreach ( [ $this->journal, $this->journal . '/directory' ] as $directory ) {
			if ( is_dir( $directory ) && ! is_link( $directory ) ) {
				chmod( $directory, 0700 );
			}
		}
		TempDir::remove( $this->root );
	}

	/** A worker of the entry, as each tick makes one, with an observer of its steps. */
	private function change( ?\Closure $observer = null, string $scope = 'apply' ): FileChange {
		return new FileChange( new ApplyPlan( [ $this->site ], [ $this->journal ] ), $this->staging, $this->journal, null, $scope, $observer );
	}

	/** An observer that runs a change of the test once, right after the given step. */
	private static function at( string $operation, string $subject, \Closure $then ): \Closure {
		$done = false;
		return static function ( string $step, string $on ) use ( $operation, $subject, $then, &$done ): void {
			if ( ! $done && $step === $operation && $on === $subject ) {
				$done = true;
				$then();
			}
		};
	}

	/** Phase of the entry's record. */
	private function phase(): string {
		return json_decode( (string) file_get_contents( $this->journal . '/entry.json' ), true, flags: JSON_THROW_ON_ERROR )['phase'];
	}

	/**
	 * Applies the entry and requires a refusal.
	 *
	 * @param string|null $code The refusal's code, null for none.
	 */
	private function refused( FileChange $change, string $message, ?string $code = 'file_changed_after_review' ): void {
		try {
			$change->apply( $this->path, 'mkdir', null, null, INF );
			self::fail( 'The apply must refuse: ' . $message );
		} catch ( StorageFailed $refused ) {
			self::assertSame( $message, $refused->getMessage() );
			self::assertSame( $code, $refused->context()['code'] ?? null, $message );
		}
	}

	/** Stops a worker right after its first record, before it prepares the directory. */
	private function stopped_after_the_intent(): void {
		$kill = self::at(
			'journal',
			'copy',
			static function (): void {
				throw new \DomainException( 'The worker was killed.' );
			}
		);
		try {
			$this->change( $kill )->apply( $this->path, 'mkdir', null, null, INF );
			self::fail( 'The worker must stop.' );
		} catch ( \DomainException $stopped ) {
			self::assertSame( 'The worker was killed.', $stopped->getMessage() );
		}
		self::assertFileDoesNotExist( $this->journal . '/directory' );
	}

	/**
	 * Changes of the prepared directory after its ready record: its permissions, a name put
	 * into it, or another directory in its place.
	 *
	 * @return iterable<string, array{0: string}>
	 */
	public static function changed_preparations(): iterable {
		yield 'permissions' => [ 'chmod' ];
		yield 'a name in it' => [ 'child' ];
		yield 'another directory' => [ 'swap' ];
	}

	/**
	 * A prepared directory that changed after its record is not renamed into place.
	 *
	 * @param string $kind Kind of change.
	 */
	#[DataProvider( 'changed_preparations' )]
	public function test_a_prepared_directory_that_changed_after_its_record_is_not_renamed_into_place( string $kind ): void {
		$prepared = $this->journal . '/directory';
		$change   = static function () use ( $kind, $prepared ): void {
			match ( $kind ) {
				'chmod' => chmod( $prepared, 0750 ),
				'child' => file_put_contents( $prepared . '/planted.php', 'planted' ),
				'swap'  => rename( $prepared, $prepared . '.aside' ) && mkdir( $prepared, 0700 ),
			};
		};
		$this->refused( $this->change( self::at( 'journal', 'ready', $change ) ), 'The prepared directory changed before publication.', null );
		self::assertFileDoesNotExist( $this->path );
		self::assertSame( 'ready', $this->phase() );
	}

	public function test_a_destination_that_appeared_after_the_review_is_neither_prepared_for_nor_replaced(): void {
		// Another process makes the folder after the worker recorded its intent: nothing is
		// prepared for the entry.
		$make = function (): void {
			mkdir( $this->path );
		};
		$this->refused( $this->change( self::at( 'journal', 'copy', $make ) ), 'The live file plan changed since it was reviewed.' );
		self::assertFileDoesNotExist( $this->journal . '/directory' );
		self::assertSame( 'copy', $this->phase() );
		rmdir( $this->path );
		// Or after it prepared its directory: the rename would replace the empty folder that the
		// other process made, which keeps its inode.
		$this->journal = $this->root . '/journal-ready';
		$theirs        = null;
		$make          = function () use ( &$theirs ): void {
			mkdir( $this->path );
			$theirs = fileinode( $this->path );
		};
		$this->refused( $this->change( self::at( 'journal', 'ready', $make ) ), 'The live file plan changed since it was reviewed.' );
		clearstatcache();
		self::assertSame( $theirs, fileinode( $this->path ) );
		self::assertDirectoryExists( $this->journal . '/directory' );
		self::assertSame( 'ready', $this->phase() );
	}

	public function test_a_folder_put_in_place_of_the_parent_before_the_rename_receives_nothing(): void {
		// After the worker prepared its directory, the parent is moved aside and a new folder
		// takes its name: the reviewed parent is the one moved aside.
		$swap = function (): void {
			rename( $this->folder, $this->folder . '.aside' );
			mkdir( $this->folder );
		};
		$this->refused( $this->change( self::at( 'journal', 'ready', $swap ) ), 'The parent of the reviewed file changed.' );
		self::assertSame( [ '.', '..' ], scandir( $this->folder ) );
		self::assertSame( [ '.', '..' ], scandir( $this->folder . '.aside' ) );
	}

	public function test_a_change_right_after_the_rename_stops_the_record_that_completes_the_directory(): void {
		// Another spelling of the name appears right after the rename: the site policy refuses
		// the name, and the record stays ready.
		$spelling = function (): void {
			mkdir( $this->folder . '/ALBUM' );
		};
		$this->refused( $this->change( self::at( 'rename', $this->path, $spelling ) ), 'The live file plan changed since it was reviewed.' );
		self::assertSame( 'ready', $this->phase() );
		rmdir( $this->folder . '/ALBUM' );
		rmdir( $this->path );
		// The published directory's permissions change in that moment.
		$this->journal = $this->root . '/journal-chmod';
		$chmod         = function (): void {
			chmod( $this->path, 0750 );
		};
		$this->refused( $this->change( self::at( 'rename', $this->path, $chmod ) ), 'The published directory has changed.' );
		self::assertSame( 'ready', $this->phase() );
	}

	public function test_a_created_directory_gets_the_set_group_id_bit_only_below_a_parent_that_has_it(): void {
		// A parent that others may search, without the set-group-ID bit.
		chmod( $this->folder, 0755 );
		$umask = umask( 022 );
		try {
			self::assertTrue( $this->change()->apply( $this->path, 'mkdir', null, null, INF, 0755 ) );
		} finally {
			umask( $umask );
		}
		clearstatcache();
		self::assertSame( 0755, fileperms( $this->path ) & 07777 );
		self::assertSame( 'remove', $this->change()->undo_action( $this->path, 'mkdir' ) );
	}

	/**
	 * What a stopped worker can find at the name of its private directory besides the empty
	 * directory it made itself: a file, a directory with a name in it, and a link that leads
	 * nowhere.
	 *
	 * @return iterable<string, array{0: string}>
	 */
	public static function occupied_preparations(): iterable {
		yield 'a file' => [ 'file' ];
		yield 'a directory with a name in it' => [ 'filled' ];
		yield 'a dangling link' => [ 'link' ];
	}

	/**
	 * The retry does not take it for its own: it stops before it records anything more.
	 *
	 * @param string $kind What is at the name.
	 */
	#[DataProvider( 'occupied_preparations' )]
	public function test_a_retry_does_not_reuse_anything_but_an_empty_private_directory( string $kind ): void {
		$this->stopped_after_the_intent();
		$prepared = $this->journal . '/directory';
		match ( $kind ) {
			'file'   => file_put_contents( $prepared, 'file' ),
			'filled' => mkdir( $prepared, 0700 ) && file_put_contents( $prepared . '/planted.php', 'planted' ),
			'link'   => symlink( $this->root . '/nowhere', $prepared ),
		};
		$this->refused( $this->change(), 'The private copy of a reviewed directory is not an empty directory.', null );
		self::assertFileDoesNotExist( $this->path );
		self::assertSame( 'copy', $this->phase() );
	}

	public function test_a_private_directory_that_cannot_be_made_stops_the_entry(): void {
		$this->stopped_after_the_intent();
		chmod( $this->journal, 0500 );
		if ( is_writable( $this->journal ) ) {
			self::markTestSkipped( 'This user bypasses directory write permissions.' );
		}
		try {
			// The refused mkdir() also warns.
			@$this->change()->apply( $this->path, 'mkdir', null, null, INF );
			self::fail( 'A directory that cannot be prepared must stop the entry.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The reviewed directory could not be prepared.', $refused->getMessage() );
		} finally {
			chmod( $this->journal, 0700 );
		}
		self::assertFileDoesNotExist( $this->path );
		self::assertSame( 'copy', $this->phase() );
	}

	public function test_a_created_directory_whose_name_the_site_now_refuses_is_kept(): void {
		self::assertTrue( $this->change()->apply( $this->path, 'mkdir', null, null, INF ) );
		self::assertSame( 'remove', $this->change()->undo_action( $this->path, 'mkdir' ) );
		// Another spelling of its name appears: the site policy no longer lets the undo remove it.
		mkdir( $this->folder . '/ALBUM' );
		self::assertSame(
			[
				'action' => 'keep',
				'reason' => 'ambiguous_destination',
			],
			$this->change()->undo_review( $this->path, 'mkdir' )
		);
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'ambiguous_destination',
			],
			$this->change( null, 'undo' )->undo( $this->path, 'mkdir', INF, 'remove' )
		);
		self::assertDirectoryExists( $this->path );
		self::assertSame( 'done', $this->phase() );
	}
}
