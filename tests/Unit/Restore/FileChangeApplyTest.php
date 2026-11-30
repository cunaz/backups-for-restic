<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\ChunkDigest;
use BackupsForRestic\Restore\FileChange;
use BackupsForRestic\Restore\FileSpace;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The apply of one entry: what it refuses before its first record, what it checks again at
 * each step until the record that completes the entry, and what a retry after a stop between
 * two steps does. Each test changes the live site, the staging or the private copies at one
 * step, through the worker's observer, and asserts what the live folder and the journal show.
 */
final class FileChangeApplyTest extends TestCase {

	private string $root;
	private string $site;
	private string $staging;
	private string $journal;
	private string $path;

	protected function setUp(): void {
		$this->root    = TempDir::create( 'file-change-apply' );
		$this->site    = $this->root . '/site';
		$this->path    = $this->site . '/selected.php';
		$this->staging = $this->root . '/files';
		$this->journal = $this->root . '/journal';
		mkdir( $this->site, 0700 );
		mkdir( $this->staging . $this->site, 0700, true );
	}

	protected function tearDown(): void {
		foreach ( [ $this->journal, $this->site ] as $directory ) {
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

	/** An observer that stops the worker right after the given step, as a killed process. */
	private static function kill( string $operation, string $subject ): \Closure {
		return self::at(
			$operation,
			$subject,
			static function (): void {
				throw new \DomainException( 'The worker was killed.' );
			}
		);
	}

	/** Runs a worker that the observer stops. */
	private function stopped( FileChange $change, string $action, ?string $source, ?string $original, ?int $mode = null ): void {
		try {
			$change->apply( $this->path, $action, $source, $original, INF, $mode );
			self::fail( 'The worker must stop.' );
		} catch ( \DomainException $stopped ) {
			self::assertSame( 'The worker was killed.', $stopped->getMessage() );
		}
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
	private function refused( FileChange $change, string $action, ?string $source, ?string $original, string $message, ?string $code = 'file_changed_after_review' ): void {
		try {
			$change->apply( $this->path, $action, $source, $original, INF );
			self::fail( 'The apply must refuse: ' . $message );
		} catch ( StorageFailed $refused ) {
			self::assertSame( $message, $refused->getMessage() );
			self::assertSame( $code, $refused->context()['code'] ?? null, $message );
		}
	}

	/** Puts the old and the new content of a replacement in place. */
	private function replacement( string $live = 'old', string $staged = 'new' ): void {
		file_put_contents( $this->path, $live );
		file_put_contents( $this->staging . $this->path, $staged );
	}

	/**
	 * Entries that no confirmed manifest holds: an unknown action, a digest where the action
	 * has none or none where it needs one, and a digest that is no digest.
	 *
	 * @return iterable<string, array{0: string, 1: string|null, 2: string|null}>
	 */
	public static function invalid_entries(): iterable {
		$digest = hash( 'sha256', 'new' );
		yield 'an unknown action' => [ 'delete', $digest, null ];
		yield 'a directory with a source' => [ 'mkdir', $digest, null ];
		yield 'a created file without a source' => [ 'create', null, null ];
		yield 'a created file whose source is no digest' => [ 'create', 'new', null ];
		yield 'a created file with an original' => [ 'create', $digest, $digest ];
		yield 'a replacement without an original' => [ 'replace', $digest, null ];
		yield 'a replacement whose original is no digest' => [ 'replace', $digest, 'c1:old' ];
	}

	/**
	 * Refused before the entry's journal exists, and the live file stays.
	 *
	 * @param string      $action Action.
	 * @param string|null $source Source digest.
	 * @param string|null $original Original digest.
	 */
	#[DataProvider( 'invalid_entries' )]
	public function test_an_entry_that_no_manifest_holds_is_refused_before_its_journal( string $action, ?string $source, ?string $original ): void {
		$this->replacement();
		$this->refused( $this->change(), $action, $source, $original, 'Invalid file apply manifest entry.', null );
		self::assertFileDoesNotExist( $this->journal );
		self::assertSame( 'old', file_get_contents( $this->path ) );
	}

	public function test_an_executable_file_is_replaced_and_restored_with_its_permissions(): void {
		$this->replacement();
		chmod( $this->path, 0755 );
		self::assertTrue( $this->change()->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		clearstatcache();
		self::assertSame( 'new', file_get_contents( $this->path ) );
		self::assertSame( 0755, fileperms( $this->path ) & 07777 );
		self::assertSame(
			[
				'outcome' => 'restored',
				'reason'  => 'undo_journal',
			],
			$this->change( null, 'undo' )->undo( $this->path, 'replace', INF, 'restore' )
		);
		clearstatcache();
		self::assertSame( 'old', file_get_contents( $this->path ) );
		self::assertSame( 0755, fileperms( $this->path ) & 07777 );
	}

	public function test_the_installed_file_has_the_time_of_the_apply_and_the_undo_puts_back_the_old_time(): void {
		// The staged copy has the snapshot's time and the live file its own: the apply installs
		// a copy that it wrote, with the time of the apply, which is what an undo compares a
		// later file with.
		$this->replacement();
		touch( $this->path, 1710000000 );
		touch( $this->staging . $this->path, 1600000000 );
		$started = time();
		self::assertTrue( $this->change()->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		clearstatcache();
		self::assertGreaterThanOrEqual( $started, filemtime( $this->path ) );
		self::assertSame(
			[
				'outcome' => 'restored',
				'reason'  => 'undo_journal',
			],
			$this->change( null, 'undo' )->undo( $this->path, 'replace', INF, 'restore' )
		);
		clearstatcache();
		self::assertSame( 1710000000, filemtime( $this->path ) );
	}

	public function test_a_retry_under_another_manifest_is_refused(): void {
		// The worker recorded its intent for one source and was stopped; the staged file and the
		// manifest that a retry brings name another one.
		file_put_contents( $this->staging . $this->path, 'new' );
		$this->stopped( $this->change( self::kill( 'journal', 'copy' ) ), 'create', hash( 'sha256', 'new' ), null );
		file_put_contents( $this->staging . $this->path, 'other' );
		$this->refused( $this->change(), 'create', hash( 'sha256', 'other' ), null, 'The file manifest changed since apply started.', null );
		self::assertFileDoesNotExist( $this->path );
		// The same for the original of a replacement, with the same source.
		$this->journal = $this->root . '/journal-replace';
		$this->replacement();
		$this->stopped( $this->change( self::kill( 'journal', 'copy' ) ), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ) );
		file_put_contents( $this->path, 'edited' );
		$this->refused( $this->change(), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'edited' ), 'The file manifest changed since apply started.', null );
		self::assertSame( 'edited', file_get_contents( $this->path ) );
	}

	public function test_an_entry_that_an_undo_reverted_is_not_applied_again(): void {
		file_put_contents( $this->staging . $this->path, 'new' );
		self::assertTrue( $this->change()->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF ) );
		self::assertSame(
			[
				'outcome' => 'removed',
				'reason'  => 'undo_journal',
			],
			$this->change( null, 'undo' )->undo( $this->path, 'create', INF, 'remove' )
		);
		$this->refused( $this->change(), 'create', hash( 'sha256', 'new' ), null, 'An undone entry cannot be applied a second time.', null );
		self::assertFileDoesNotExist( $this->path );
		self::assertSame( 'undone', $this->phase() );
	}

	public function test_a_live_file_that_became_a_folder_is_refused_by_the_policy_at_every_step(): void {
		// Before the first record: nothing is written for the entry.
		$this->replacement();
		unlink( $this->path );
		mkdir( $this->path );
		$this->refused( $this->change(), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), 'The live file plan changed since it was reviewed.' );
		self::assertFileDoesNotExist( $this->journal );
		rmdir( $this->path );
		// After the first record, before the copy of the original.
		file_put_contents( $this->path, 'old' );
		$folder = fn () => unlink( $this->path ) && mkdir( $this->path );
		$this->refused( $this->change( self::at( 'journal', 'copy', $folder ) ), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), 'The live file plan changed since it was reviewed.' );
		self::assertSame( 'copy', $this->phase() );
		self::assertFileDoesNotExist( $this->journal . '/original' );
		rmdir( $this->path );
		// After the copies, before the publication.
		$this->journal = $this->root . '/journal-ready';
		file_put_contents( $this->path, 'old' );
		$this->refused( $this->change( self::at( 'journal', 'ready', $folder ) ), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), 'The live file plan changed since it was reviewed.' );
		self::assertSame( 'ready', $this->phase() );
		self::assertDirectoryExists( $this->path );
	}

	/**
	 * Changes of the live original after the review that keep its bytes: its permissions, its
	 * time, its group, or another file with all of them in its place.
	 *
	 * @return iterable<string, array{0: string}>
	 */
	public static function changed_originals(): iterable {
		yield 'permissions' => [ 'chmod' ];
		yield 'modification time' => [ 'touch' ];
		yield 'group' => [ 'chgrp' ];
		yield 'another inode' => [ 'copy' ];
	}

	/**
	 * The live original is checked against the record before its copy is made and again
	 * right before the rename: each change keeps the live file as it is now.
	 *
	 * @param string $kind Kind of change.
	 */
	#[DataProvider( 'changed_originals' )]
	public function test_a_live_original_that_changed_after_the_review_is_neither_copied_nor_replaced( string $kind ): void {
		$this->replacement();
		chmod( $this->path, 0644 );
		touch( $this->path, 1710000000 );
		clearstatcache();
		// Another group of this user than the file has.
		$groups = function_exists( 'posix_getgroups' ) ? (array) posix_getgroups() : [];
		$other  = function () use ( $groups ): ?int {
			clearstatcache();
			$others = array_values( array_diff( $groups, [ filegroup( $this->path ) ] ) );
			return $others[0] ?? null;
		};
		if ( 'chgrp' === $kind && null === $other() ) {
			// A user of one group cannot give a file another one.
			self::assertSame( [], array_diff( $groups, [ filegroup( $this->path ) ] ) );
			return;
		}
		$change = function () use ( $kind, $other ): void {
			match ( $kind ) {
				'chmod' => chmod( $this->path, 0640 ),
				'touch' => touch( $this->path, 1710000001 ),
				'chgrp' => chgrp( $this->path, (int) $other() ),
				'copy'  => copy( $this->path, $this->path . '.copy' ) && chmod( $this->path . '.copy', 0644 ) && touch( $this->path . '.copy', 1710000000 ) && rename( $this->path . '.copy', $this->path ),
			};
			clearstatcache();
		};
		// The worker recorded its intent, and the file changes before it copies the original.
		$this->refused( $this->change( self::at( 'journal', 'copy', $change ) ), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), 'The live file no longer matches the reviewed original.' );
		self::assertFileDoesNotExist( $this->journal . '/original' );
		self::assertSame( 'old', file_get_contents( $this->path ) );
		// Or after it prepared both copies, before the rename.
		$this->journal = $this->root . '/journal-ready';
		$this->replacement();
		chmod( $this->path, 0644 );
		touch( $this->path, 1710000000 );
		$this->refused( $this->change( self::at( 'journal', 'ready', $change ) ), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), 'The live file no longer matches the reviewed original.' );
		self::assertSame( 'old', file_get_contents( $this->path ) );
		self::assertSame( 'ready', $this->phase() );
	}

	public function test_an_edit_of_the_live_original_before_the_rename_is_kept(): void {
		$this->replacement( 'old content', 'new content' );
		// Someone saves the file while the worker prepares its copies: same size, other bytes.
		$edit = function (): void {
			file_put_contents( $this->path, 'OLD CONTENT' );
		};
		$this->refused( $this->change( self::at( 'journal', 'ready', $edit ) ), 'replace', hash( 'sha256', 'new content' ), hash( 'sha256', 'old content' ), 'The live file no longer matches the reviewed original.' );
		self::assertSame( 'OLD CONTENT', file_get_contents( $this->path ) );
		self::assertSame( 'old content', file_get_contents( $this->journal . '/original' ) );
	}

	public function test_a_folder_put_in_place_of_the_parent_before_the_link_receives_nothing(): void {
		$folder     = $this->site . '/folder';
		$this->path = $folder . '/created.txt';
		mkdir( $folder );
		mkdir( $this->staging . $folder, 0700 );
		file_put_contents( $this->staging . $this->path, 'created' );
		// After the worker prepared its copy, the folder is moved aside and a new one takes its
		// name: the reviewed folder is the one moved aside.
		$swap = static function () use ( $folder ): void {
			rename( $folder, $folder . '.aside' );
			mkdir( $folder );
		};
		$this->refused( $this->change( self::at( 'journal', 'ready', $swap ) ), 'create', hash( 'sha256', 'created' ), null, 'The parent of the reviewed file changed.' );
		self::assertSame( [ '.', '..' ], scandir( $folder ) );
		self::assertSame( [ '.', '..' ], scandir( $folder . '.aside' ) );
	}

	/**
	 * Changes of the prepared candidate after its ready record: its permissions, its bytes
	 * with its time kept, or another file with its bytes and attributes in its place.
	 *
	 * @return iterable<string, array{0: string, 1: string}>
	 */
	public static function changed_candidates(): iterable {
		foreach ( [ 'create', 'replace' ] as $action ) {
			yield $action . ', permissions' => [ $action, 'chmod' ];
			yield $action . ', bytes' => [ $action, 'bytes' ];
			yield $action . ', another inode' => [ $action, 'copy' ];
		}
	}

	/**
	 * A candidate that changed after its ready record is not published: the live path keeps
	 * what it had, and the journal its ready record.
	 *
	 * @param string $action create or replace.
	 * @param string $kind Kind of change.
	 */
	#[DataProvider( 'changed_candidates' )]
	public function test_a_candidate_that_changed_after_its_record_is_not_published( string $action, string $kind ): void {
		$this->replacement( 'old', 'new content' );
		if ( 'create' === $action ) {
			unlink( $this->path );
		}
		$candidate = $this->journal . '/candidate';
		$change    = static function () use ( $kind, $candidate ): void {
			clearstatcache();
			$mtime = (int) filemtime( $candidate );
			$mode  = fileperms( $candidate ) & 07777;
			match ( $kind ) {
				'chmod' => chmod( $candidate, $mode ^ 0020 ),
				'bytes' => file_put_contents( $candidate, 'NEW CONTENT' ) && touch( $candidate, $mtime ),
				'copy'  => copy( $candidate, $candidate . '.copy' ) && chmod( $candidate . '.copy', $mode ) && touch( $candidate . '.copy', $mtime ) && rename( $candidate . '.copy', $candidate ),
			};
			clearstatcache();
		};
		$this->refused( $this->change( self::at( 'journal', 'ready', $change ) ), $action, hash( 'sha256', 'new content' ), 'create' === $action ? null : hash( 'sha256', 'old' ), 'The prepared replacement changed before publication.', null );
		if ( 'create' === $action ) {
			self::assertFileDoesNotExist( $this->path );
		} else {
			self::assertSame( 'old', file_get_contents( $this->path ) );
		}
		self::assertSame( 'ready', $this->phase() );
	}

	public function test_a_change_right_after_the_rename_stops_the_record_that_completes_the_entry(): void {
		// Another spelling of the name appears right after the rename, before the record that
		// completes the entry: the site policy refuses the name, and the record stays ready.
		$this->replacement();
		$spelling = function (): void {
			file_put_contents( $this->site . '/SELECTED.php', 'other' );
		};
		$this->refused( $this->change( self::at( 'sync', $this->site, $spelling ) ), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), 'The live file plan changed since it was reviewed.' );
		self::assertSame( 'ready', $this->phase() );
		unlink( $this->site . '/SELECTED.php' );
		// The published file's permissions change in that moment.
		$this->journal = $this->root . '/journal-chmod';
		$this->replacement();
		$chmod = function (): void {
			// Another mode than the file has, whatever the umask gave it.
			clearstatcache( true, $this->path );
			chmod( $this->path, ( fileperms( $this->path ) & 07777 ) ^ 0020 );
			clearstatcache( true, $this->path );
		};
		$this->refused( $this->change( self::at( 'sync', $this->site, $chmod ) ), 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), 'The published file has changed.' );
		self::assertSame( 'ready', $this->phase() );
	}

	/**
	 * Stops of a create between its no-clobber link and the record that completes it: after
	 * the link, while the private name still holds the candidate, and after the unlink of the
	 * private name.
	 *
	 * @return iterable<string, array{0: string}>
	 */
	public static function interrupted_creates(): iterable {
		yield 'after the link' => [ 'link' ];
		yield 'after the private name was released' => [ 'unlink' ];
	}

	/**
	 * The retry completes the entry, with one link to the published file.
	 *
	 * @param string $step Step after which the worker stopped.
	 */
	#[DataProvider( 'interrupted_creates' )]
	public function test_a_create_stopped_after_its_link_is_completed_by_the_retry( string $step ): void {
		file_put_contents( $this->staging . $this->path, 'new' );
		$this->stopped( $this->change( self::kill( $step, 'link' === $step ? $this->path : $this->journal . '/candidate' ) ), 'create', hash( 'sha256', 'new' ), null );
		self::assertSame( 'ready', $this->phase() );
		self::assertTrue( $this->change()->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF ) );
		clearstatcache();
		self::assertSame( 'new', file_get_contents( $this->path ) );
		self::assertSame( 1, stat( $this->path )['nlink'] );
		self::assertFileDoesNotExist( $this->journal . '/candidate' );
		self::assertSame( 'done', $this->phase() );
		self::assertSame( 'remove', $this->change()->undo_action( $this->path, 'create' ) );
	}

	public function test_a_create_whose_private_name_cannot_be_released_waits_for_the_folder(): void {
		file_put_contents( $this->staging . $this->path, 'new' );
		$this->stopped( $this->change( self::kill( 'link', $this->path ) ), 'create', hash( 'sha256', 'new' ), null );
		// The journal's folder no longer lets the worker remove the private name, which is a
		// second link to the published file: the retry stops instead of completing the entry.
		chmod( $this->journal, 0500 );
		if ( is_writable( $this->journal ) ) {
			self::markTestSkipped( 'This user bypasses directory write permissions.' );
		}
		try {
			// The refused unlink() also warns.
			@$this->change()->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF );
			self::fail( 'A private name that cannot be removed must stop the retry.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file change could not remove its file.', $refused->getMessage() );
		} finally {
			chmod( $this->journal, 0700 );
		}
		clearstatcache();
		self::assertSame( 2, stat( $this->path )['nlink'] );
		self::assertSame( 'ready', $this->phase() );
		// Once it may, the next retry completes the entry.
		self::assertTrue( $this->change()->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF ) );
		clearstatcache();
		self::assertSame( 1, stat( $this->path )['nlink'] );
		self::assertSame( 'done', $this->phase() );
	}

	public function test_a_resumed_copy_is_published_with_the_reviewed_permissions_whatever_its_private_copy_has(): void {
		$size = 2 * ChunkDigest::BLOCK + 1;
		file_put_contents( $this->staging . $this->path, str_repeat( 'n', $size ) );
		$source = hash( 'sha256', str_repeat( 'n', $size ) );
		self::assertFalse( $this->change()->apply( $this->path, 'create', $source, null, 0.0, 0644 ) );
		// Between two ticks, the private copy gets an execute bit that the review did not show.
		chmod( $this->journal . '/candidate', 0645 );
		self::assertTrue( $this->change()->apply( $this->path, 'create', $source, null, INF, 0644 ) );
		clearstatcache();
		self::assertSame( 0644, fileperms( $this->path ) & 07777 );
		self::assertSame( 'remove', $this->change()->undo_action( $this->path, 'create' ) );
	}

	public function test_remaining_charges_only_what_is_still_to_be_written(): void {
		$space   = new FileSpace( $this->root );
		$size    = 2 * ChunkDigest::BLOCK + 1;
		$payload = $space->allocation( $size );
		file_put_contents( $this->staging . $this->path, str_repeat( 'n', $size ) );
		$source = hash( 'sha256', str_repeat( 'n', $size ) );
		// An entry without payload costs nothing, whatever its journal holds.
		self::assertSame( 0, $this->change()->remaining( $this->path, 'create', 0, $space ) );
		// A copy stopped at its deadline after the first block: the rest is still to be written.
		self::assertFalse( $this->change()->apply( $this->path, 'create', $source, null, 0.0 ) );
		$copied = (int) filesize( $this->journal . '/candidate' );
		self::assertGreaterThan( 0, $copied );
		self::assertLessThan( $size, $copied );
		self::assertSame( $payload - $space->allocation( $copied ), $this->change()->remaining( $this->path, 'create', $payload, $space ) );
		self::assertSame( 0, $this->change()->remaining( $this->path, 'create', 0, $space ) );
		// What is on disk is never charged as a credit: a payload that the copy exceeds leaves
		// nothing, not less.
		self::assertSame( 0, $this->change()->remaining( $this->path, 'create', 1, $space ) );
		// The copy is complete and synchronised, and the worker stopped before its ready record.
		$this->journal = $this->root . '/journal-complete';
		$this->stopped( $this->change( self::kill( 'sync', $this->journal . '/candidate' ) ), 'create', $source, null );
		self::assertSame( 'copy', $this->phase() );
		self::assertSame( 0, $this->change()->remaining( $this->path, 'create', $payload, $space ) );
		// A damaged record of an entry without payload is not read for it.
		file_put_contents( $this->journal . '/entry.json', '{' );
		self::assertSame( 0, $this->change()->remaining( $this->path, 'create', 0, $space ) );
	}

	public function test_the_worker_leaves_the_umask_as_it_found_it_and_its_copies_private(): void {
		$umask = umask( 0 );
		try {
			$this->replacement();
			$modes = [];
			$note  = function ( string $step, string $on ) use ( &$modes ): void {
				if ( 'journal' === $step && 'ready' === $on ) {
					clearstatcache();
					$modes['journal']  = fileperms( $this->journal ) & 0777;
					$modes['original'] = fileperms( $this->journal . '/original' ) & 0777;
				}
			};
			self::assertTrue( $this->change( $note )->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
			self::assertSame( 0, umask() );
			// The folder and the retained original, which keeps the old bytes until an undo, are
			// the owner's alone, whatever the umask.
			self::assertSame(
				[
					'journal'  => 0700,
					'original' => 0600,
				],
				$modes
			);
			// And the copy of a directory, from the moment it exists.
			$folder        = $this->site . '/folder';
			$this->journal = $this->root . '/journal-folder';
			mkdir( $this->staging . $folder, 0700 );
			$made  = null;
			$watch = function ( string $step, string $on ) use ( &$made ): void {
				if ( 'mkdir' === $step ) {
					clearstatcache();
					$made = fileperms( $on ) & 0777;
				}
			};
			$plan  = new ApplyPlan( [ $this->site ], [ $this->journal ] );
			self::assertTrue( ( new FileChange( $plan, $this->staging, $this->journal, null, 'apply', $watch ) )->apply( $folder, 'mkdir', null, null, INF ) );
			self::assertSame( 0700, $made );
			self::assertSame( 0, umask() );
		} finally {
			umask( $umask );
		}
	}

	public function test_a_partial_copy_longer_than_its_source_is_not_resumed(): void {
		$size = 2 * ChunkDigest::BLOCK + 1;
		file_put_contents( $this->staging . $this->path, str_repeat( 'n', $size ) );
		$source = hash( 'sha256', str_repeat( 'n', $size ) );
		self::assertFalse( $this->change()->apply( $this->path, 'create', $source, null, 0.0 ) );
		// Something appends to the private copy until it is longer than the source.
		file_put_contents( $this->journal . '/candidate', str_repeat( 'x', 2 * ChunkDigest::BLOCK ), FILE_APPEND );
		$this->refused( $this->change(), 'create', $source, null, 'A private copy could not be resumed.', null );
		self::assertFileDoesNotExist( $this->path );
		self::assertSame( 'copy', $this->phase() );
	}

	public function test_a_complete_copy_with_other_bytes_is_not_taken_for_the_reviewed_one(): void {
		file_put_contents( $this->staging . $this->path, 'new content' );
		// The copy is complete and synchronised, and the worker stopped before its ready record.
		$this->stopped( $this->change( self::kill( 'sync', $this->journal . '/candidate' ) ), 'create', hash( 'sha256', 'new content' ), null );
		file_put_contents( $this->journal . '/candidate', 'NEW CONTENT' );
		$this->refused( $this->change(), 'create', hash( 'sha256', 'new content' ), null, 'A private file copy differs from its reviewed digest.' );
		self::assertFileDoesNotExist( $this->path );
		self::assertSame( 'copy', $this->phase() );
	}

	public function test_a_source_or_a_private_copy_that_cannot_be_opened_stops_the_copy(): void {
		file_put_contents( $this->staging . $this->path, 'new' );
		chmod( $this->staging . $this->path, 0 );
		try {
			if ( is_readable( $this->staging . $this->path ) ) {
				self::markTestSkipped( 'This user bypasses file permissions.' );
			}
			try {
				// The refused fopen() also warns.
				@$this->change()->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF );
				self::fail( 'An unreadable source must stop the copy.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'The source of a file change could not be opened.', $refused->getMessage() );
			}
		} finally {
			chmod( $this->staging . $this->path, 0600 );
		}
		self::assertFileDoesNotExist( $this->journal . '/candidate' );
		// The journal's folder does not let the worker add its copy.
		$this->journal = $this->root . '/journal-closed';
		$close         = function (): void {
			chmod( $this->journal, 0500 );
		};
		try {
			@$this->change( self::at( 'journal', 'copy', $close ) )->apply( $this->path, 'create', hash( 'sha256', 'new' ), null, INF );
			self::fail( 'A copy that cannot be opened must stop the apply.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A private copy could not be opened for writing.', $refused->getMessage() );
		}
		self::assertFileDoesNotExist( $this->path );
	}

	public function test_a_journal_on_another_file_system_than_the_live_folder_is_refused_before_its_first_record(): void {
		// A rename across file systems is a copy and an unlink, which a stop can leave half
		// done: the private copies must be on the live folder's file system. This test needs a
		// writable folder on another one, which /dev/shm, /tmp and /var/tmp give on Linux.
		$device = stat( $this->site )['dev'];
		$other  = null;
		foreach ( [ '/dev/shm', '/tmp', '/var/tmp' ] as $candidate ) {
			$stat = is_dir( $candidate ) && is_writable( $candidate ) ? stat( $candidate ) : false;
			if ( false !== $stat && $device !== $stat['dev'] ) {
				$other = $candidate . '/bfr-file-change-device-' . bin2hex( random_bytes( 6 ) );
				break;
			}
		}
		if ( null === $other ) {
			self::markTestSkipped( 'No folder on another file system is writable.' );
		}
		mkdir( $other, 0700 );
		try {
			$this->replacement();
			$change = new FileChange( new ApplyPlan( [ $this->site ], [ $other ] ), $this->staging, $other . '/item' );
			try {
				$change->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF );
				self::fail( 'A journal on another file system must not be used.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'Atomic file apply requires private storage on the destination filesystem.', $refused->getMessage() );
			}
			self::assertSame( 'old', file_get_contents( $this->path ) );
			self::assertFileDoesNotExist( $other . '/item/entry.json' );
		} finally {
			TempDir::remove( $other );
		}
	}

	public function test_an_undo_that_cannot_give_the_original_its_owner_or_group_stops_before_the_rename(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Root can give a file any owner and group.' );
		}
		foreach ( [
			'uid' => 'File apply cannot preserve this file owner.',
			'gid' => 'File apply could not preserve file metadata.',
		] as $key => $message ) {
			$this->journal = $this->root . '/journal-' . $key;
			$this->replacement();
			self::assertTrue( $this->change()->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
			// The record names an owner or a group that this user cannot give the saved original.
			$record         = json_decode( (string) file_get_contents( $this->journal . '/entry.json' ), true, flags: JSON_THROW_ON_ERROR );
			$record[ $key ] = 2147483646;
			file_put_contents( $this->journal . '/entry.json', json_encode( $record, JSON_THROW_ON_ERROR ) );
			try {
				// A refused chgrp() also warns.
				@$this->change( null, 'undo' )->undo( $this->path, 'replace', INF, 'restore' );
				self::fail( 'The undo must stop: ' . $message );
			} catch ( StorageFailed $refused ) {
				self::assertSame( $message, $refused->getMessage() );
			}
			self::assertSame( 'new', file_get_contents( $this->path ) );
			self::assertSame( 'done', $this->phase() );
		}
	}
}
