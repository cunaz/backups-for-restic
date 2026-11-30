<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\FileChange;
use BackupsForRestic\Restore\LiveSpellings;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The worker's own changes in a folder of more than LiveSpellings::WIDE names. The rechecks of
 * one request share an index of the folder's names, which learns each change that the worker
 * makes instead of listing the folder again (ADR 0041): a name that it created, a directory
 * that it renamed into place, a file that it replaced, and a name that it removed. Another
 * spelling of a name that the worker just created is refused, one of a name that it just
 * removed is not, and the folder is not listed again after each change.
 */
final class FileChangeWideFolderTest extends TestCase {

	private string $root;
	private string $site;
	private string $wide;
	private int $entries = 0;

	protected function setUp(): void {
		$this->root = TempDir::create( 'file-change-wide' );
		$this->site = $this->root . '/site';
		$this->wide = $this->site . '/uploads';
		mkdir( $this->wide, 0700, true );
		for ( $i = 0; $i < LiveSpellings::WIDE + 52; ++$i ) {
			touch( $this->wide . '/existing-' . $i );
		}
		mkdir( $this->root . '/journals' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/** Waits until the folders set up so far have settled, as a kept listing needs. */
	private static function settle(): void {
		$ready = time() + 1 + LiveSpellings::CLOCK_MARGIN;
		while ( microtime( true ) < $ready ) {
			usleep( 10000 );
		}
	}

	/**
	 * A worker of one entry of the wide folder, with a staging and a journal of its own, so
	 * that two spellings of one name can be staged.
	 */
	private function entry( ApplyPlan $plan, string $name, string $action ): FileChange {
		$number  = ++$this->entries;
		$staging = $this->root . '/staging-' . $number;
		if ( 'mkdir' === $action ) {
			mkdir( $staging . $this->wide . '/' . $name, 0700, true );
		} else {
			mkdir( $staging . $this->wide, 0700, true );
			file_put_contents( $staging . $this->wide . '/' . $name, $name );
		}
		return new FileChange( $plan, $staging, $this->root . '/journals/item-' . $number );
	}

	/** Applies one entry. */
	private function apply( ApplyPlan $plan, string $name, string $action ): FileChange {
		$change = $this->entry( $plan, $name, $action );
		self::assertTrue( $change->apply( $this->wide . '/' . $name, $action, 'mkdir' === $action ? null : hash( 'sha256', $name ), 'replace' === $action ? hash( 'sha256', '' ) : null, INF ), $name );
		return $change;
	}

	/** Requires the refusal of a created file, which another spelling of its name refuses. */
	private function refused( ApplyPlan $plan, string $name ): void {
		try {
			$this->entry( $plan, $name, 'create' )->apply( $this->wide . '/' . $name, 'create', hash( 'sha256', $name ), null, INF );
			self::fail( 'Another spelling of a name in the folder must refuse ' . $name . '.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The live file plan changed since it was reviewed.', $refused->getMessage() );
		}
		self::assertFileDoesNotExist( $this->wide . '/' . $name );
	}

	public function test_the_rechecks_learn_each_change_that_the_worker_makes_in_a_wide_folder(): void {
		self::settle();
		$plan    = new ApplyPlan( [ $this->site ], [ $this->root . '/journals' ] );
		$started = time();
		// Directories renamed into place, files renamed over others and directories removed:
		// none of them makes the next recheck list the folder again.
		$made = [];
		for ( $i = 0; $i < 8; ++$i ) {
			$made[ $i ] = $this->apply( $plan, 'made-' . $i, 'mkdir' );
		}
		for ( $i = 0; $i < 8; ++$i ) {
			$this->apply( $plan, 'existing-' . $i, 'replace' );
		}
		for ( $i = 0; $i < 8; ++$i ) {
			self::assertSame(
				[
					'outcome' => 'removed',
					'reason'  => 'undo_journal',
				],
				$made[ $i ]->undo( $this->wide . '/made-' . $i, 'mkdir', INF )
			);
		}
		// The folder was listed once and again at most once for each second in which it changed.
		self::assertLessThanOrEqual( 2 + time() - $started, $plan->listings( $this->wide ) );

		// Each kind of change is known to the next recheck: another spelling of a file that the
		// worker created, of a directory that it renamed into place, and of a file that it
		// replaced is refused.
		$created = $this->apply( $plan, 'created', 'create' );
		$this->refused( $plan, 'CREATED' );
		$folder = $this->apply( $plan, 'folder', 'mkdir' );
		$this->refused( $plan, 'FOLDER' );
		$this->apply( $plan, 'existing-9', 'replace' );
		$this->refused( $plan, 'EXISTING-9' );
		// A name that the worker removed, file or directory, is free for another spelling.
		self::assertSame(
			[
				'outcome' => 'removed',
				'reason'  => 'undo_journal',
			],
			$created->undo( $this->wide . '/created', 'create', INF )
		);
		$this->apply( $plan, 'CREATED', 'create' );
		self::assertSame(
			[
				'outcome' => 'removed',
				'reason'  => 'undo_journal',
			],
			$folder->undo( $this->wide . '/folder', 'mkdir', INF )
		);
		$this->apply( $plan, 'FOLDER', 'create' );
		self::assertSame( 'CREATED', file_get_contents( $this->wide . '/CREATED' ) );
		self::assertSame( 'FOLDER', file_get_contents( $this->wide . '/FOLDER' ) );
		self::assertFileDoesNotExist( $this->wide . '/created' );
		self::assertFileDoesNotExist( $this->wide . '/folder' );
	}
}
