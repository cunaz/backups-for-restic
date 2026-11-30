<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\ChunkDigest;
use BackupsForRestic\Restore\FileChange;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The undo of one entry after its decision: the worker checks the entry once more right before
 * its rename or unlink and keeps it with the reason of what changed (ADR 0041), and what cannot
 * be established about a large file keeps it too.
 */
final class FileChangeUndoTest extends TestCase {

	private string $root;
	private string $site;
	private string $staging;
	private string $journal;
	private string $folder;
	private string $path;

	protected function setUp(): void {
		$this->root    = TempDir::create( 'file-change-undo' );
		$this->site    = $this->root . '/site';
		$this->folder  = $this->site . '/folder';
		$this->path    = $this->folder . '/settings.php';
		$this->staging = $this->root . '/files';
		$this->journal = $this->root . '/journal';
		mkdir( $this->folder, 0700, true );
		mkdir( $this->staging . $this->folder, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/** A worker of the entry, as each tick makes one, with an observer of its steps. */
	private function change( string $scope = 'undo', ?\Closure $observer = null ): FileChange {
		return new FileChange( new ApplyPlan( [ $this->site ], [ $this->journal ] ), $this->staging, $this->journal, null, $scope, $observer );
	}

	/** An observer that runs a change of the test once, right after the record before the rename. */
	private static function before_the_rename( \Closure $then ): \Closure {
		$done = false;
		return static function ( string $step, string $on ) use ( $then, &$done ): void {
			if ( ! $done && 'journal' === $step && 'restore' === $on ) {
				$done = true;
				$then();
			}
		};
	}

	/** Replaces the file and returns the reviewed undo action. */
	private function replaced(): string {
		file_put_contents( $this->path, 'old' );
		file_put_contents( $this->staging . $this->path, 'new' );
		self::assertTrue( $this->change( 'apply' )->apply( $this->path, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		return $this->change()->undo_action( $this->path, 'replace' );
	}

	public function test_a_folder_put_in_place_of_the_parent_before_the_rename_keeps_the_entry(): void {
		self::assertSame( 'restore', $this->replaced() );
		// The folder is moved aside right before the rename, and a link to it takes its name:
		// the path still leads to the installed file, but its folder is not the recorded one.
		$swap = function (): void {
			rename( $this->folder, $this->folder . '.aside' );
			symlink( $this->folder . '.aside', $this->folder );
		};
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'parent_changed',
			],
			$this->change( 'undo', self::before_the_rename( $swap ) )->undo( $this->path, 'replace', INF, 'restore' )
		);
		self::assertSame( 'new', file_get_contents( $this->folder . '.aside/settings.php' ) );
		self::assertSame( 'old', file_get_contents( $this->journal . '/original' ) );
	}

	public function test_another_spelling_that_appears_before_the_rename_keeps_the_entry(): void {
		self::assertSame( 'restore', $this->replaced() );
		// Right before the rename, another spelling of the name appears: the site policy no
		// longer lets the undo write the name, and the entry stays as the apply left it.
		$spelling = function (): void {
			file_put_contents( $this->folder . '/SETTINGS.php', 'other' );
		};
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'ambiguous_destination',
			],
			$this->change( 'undo', self::before_the_rename( $spelling ) )->undo( $this->path, 'replace', INF, 'restore' )
		);
		self::assertSame( 'new', file_get_contents( $this->path ) );
		self::assertSame( 'other', file_get_contents( $this->folder . '/SETTINGS.php' ) );
	}

	/**
	 * Applies a large created file, digested in blocks, as a background review records it.
	 *
	 * @return string Digest of the staged file.
	 */
	private function created_large(): string {
		file_put_contents( $this->staging . $this->path, str_repeat( 'n', 2 * ChunkDigest::BLOCK + 1 ) );
		$cursor = [];
		$source = ChunkDigest::advance( $this->staging . $this->path, INF, $cursor );
		self::assertNotNull( $source );
		self::assertTrue( $this->change( 'apply' )->apply( $this->path, 'create', $source, null, INF ) );
		return $source;
	}

	public function test_a_large_file_whose_checkpoint_was_damaged_between_ticks_is_kept(): void {
		$this->created_large();
		// The undo verifies the file in blocks across ticks and keeps its place in a private
		// checkpoint. Its first tick reads a block and yields.
		self::assertNull( $this->change()->undo( $this->path, 'create', 0.0, 'remove' ) );
		$checkpoints = glob( $this->journal . '/verify-*.json' );
		self::assertNotFalse( $checkpoints );
		$found = 0;
		foreach ( $checkpoints as $checkpoint ) {
			$cursor = json_decode( (string) file_get_contents( $checkpoint ), true, flags: JSON_THROW_ON_ERROR );
			if ( ChunkDigest::BLOCK === ( $cursor['offset'] ?? null ) ) {
				// Something damages the undo's checkpoint before the next tick.
				file_put_contents( $checkpoint, '{"offset":"damaged"}' );
				++$found;
			}
		}
		self::assertSame( 1, $found );
		// What cannot be established keeps the entry, and the undo goes on with the next one.
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'changed_since_apply',
			],
			$this->change()->undo( $this->path, 'create', INF, 'remove' )
		);
		self::assertSame( 2 * ChunkDigest::BLOCK + 1, filesize( $this->path ) );
	}

	public function test_a_file_of_another_size_is_kept_without_reading_it(): void {
		$this->created_large();
		// The installed inode grows by a byte, and its time is put back: the size alone tells
		// that it changed, so the review needs no tick to read it.
		clearstatcache();
		$mtime = (int) filemtime( $this->path );
		file_put_contents( $this->path, 'n', FILE_APPEND );
		touch( $this->path, $mtime );
		self::assertSame(
			[
				'action' => 'keep',
				'reason' => 'changed_since_apply',
			],
			$this->change()->undo_review( $this->path, 'create', 0.0 )
		);
		self::assertSame(
			[
				'outcome' => 'kept',
				'reason'  => 'changed_since_apply',
			],
			$this->change()->undo( $this->path, 'create', 0.0, 'remove' )
		);
	}
}
