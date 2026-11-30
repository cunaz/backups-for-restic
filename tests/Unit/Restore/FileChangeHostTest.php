<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\FileChange;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The guarded file change on hosts that the test machine is not: one with an opcode cache, in
 * which a script that the apply installs or the undo reverts must not keep running from the cache,
 * one without, and one that disables link(), with which a new file cannot be published without
 * the risk of replacing a name that appeared in the meantime.
 *
 * Each test runs in a process of its own, which stands in for those functions as FileChange calls
 * them (tests/Fixtures/restore-file-host.php). The command line runs without an opcode cache, so
 * nothing else can show what the worker asks of one.
 */
final class FileChangeHostTest extends TestCase {

	private string $root;
	private string $site;
	private string $staging;

	protected function setUp(): void {
		$this->root    = TempDir::create( 'file-change-host' );
		$this->site    = $this->root . '/site';
		$this->staging = $this->root . '/files';
		mkdir( $this->site, 0700 );
		mkdir( $this->staging . $this->site, 0700, true );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/**
	 * Stands in for the host's functions in this process.
	 *
	 * @param array<string, mixed> $host Host description, see the fixture.
	 */
	private static function host( array $host ): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/restore-file-host.php';
		// Infection ends a mutant's PHPUnit process at its timeout, but not this process of the
		// test's own: a loop that a mutant makes endless ends here after 10 s of CPU time.
		set_time_limit( 10 );
		$GLOBALS['backups_for_restic_file_host'] = $host + [ 'steps' => [] ];
	}

	/**
	 * The steps since the last call: the worker's and the host's, in order.
	 *
	 * @return list<string>
	 */
	private static function steps(): array {
		$steps = $GLOBALS['backups_for_restic_file_host']['steps'];
		$GLOBALS['backups_for_restic_file_host']['steps'] = [];
		return $steps;
	}

	/** A worker that notes its steps beside the host's. */
	private function change( string $journal, string $scope = 'apply' ): FileChange {
		$note = static function ( string $operation, string $subject ): void {
			$GLOBALS['backups_for_restic_file_host']['steps'][] = $operation . ' ' . $subject;
		};
		return new FileChange( new ApplyPlan( [ $this->site ], [ $this->root . '/journals' ] ), $this->staging, $this->root . '/journals/' . $journal, null, $scope, $note );
	}

	#[RunInSeparateProcess]
	public function test_the_opcode_cache_forgets_each_file_that_the_apply_installs_or_the_undo_reverts(): void {
		self::host( [ 'opcache' => true ] );
		mkdir( $this->root . '/journals' );
		$replaced = $this->site . '/settings.php';
		$created  = $this->site . '/created.php';
		$folder   = $this->site . '/plugin';
		file_put_contents( $replaced, 'old' );
		file_put_contents( $this->staging . $replaced, 'new' );
		file_put_contents( $this->staging . $created, 'created' );
		mkdir( $this->staging . $folder, 0700 );
		// Each published file is forgotten, whatever its time, after the folder is synchronised
		// and before the record that completes the entry; a directory holds no script.
		self::assertTrue( $this->change( 'replaced' )->apply( $replaced, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		self::assertSame( [ 'rename ' . $replaced, 'sync ' . $this->site, 'invalidate ' . $replaced, 'journal done' ], array_slice( self::steps(), -4 ) );
		self::assertTrue( $this->change( 'created' )->apply( $created, 'create', hash( 'sha256', 'created' ), null, INF ) );
		self::assertSame( [ 'sync ' . $this->site, 'invalidate ' . $created, 'journal done' ], array_slice( self::steps(), -3 ) );
		self::assertTrue( $this->change( 'folder' )->apply( $folder, 'mkdir', null, null, INF ) );
		self::assertNotContains( 'invalidate ' . $folder, self::steps() );
		// So is each file that the undo puts back or removes.
		self::assertSame(
			[
				'outcome' => 'restored',
				'reason'  => 'undo_journal',
			],
			$this->change( 'replaced', 'undo' )->undo( $replaced, 'replace', INF, 'restore' )
		);
		self::assertSame( [ 'rename ' . $replaced, 'sync ' . $this->site, 'invalidate ' . $replaced, 'journal undone' ], array_slice( self::steps(), -4 ) );
		self::assertSame(
			[
				'outcome' => 'removed',
				'reason'  => 'undo_journal',
			],
			$this->change( 'created', 'undo' )->undo( $created, 'create', INF, 'remove' )
		);
		self::assertSame( [ 'unlink ' . $created, 'sync ' . $this->site, 'invalidate ' . $created, 'journal undone' ], array_slice( self::steps(), -4 ) );
		self::assertSame(
			[
				'outcome' => 'removed',
				'reason'  => 'undo_journal',
			],
			$this->change( 'folder', 'undo' )->undo( $folder, 'mkdir', INF, 'remove' )
		);
		self::assertSame( [ 'rmdir ' . $folder, 'sync ' . $this->site, 'journal undone' ], array_slice( self::steps(), -3 ) );
		self::assertSame( 'old', file_get_contents( $replaced ) );
	}

	#[RunInSeparateProcess]
	public function test_a_host_without_an_opcode_cache_is_asked_nothing(): void {
		self::host( [ 'opcache' => false ] );
		mkdir( $this->root . '/journals' );
		$replaced = $this->site . '/settings.php';
		file_put_contents( $replaced, 'old' );
		file_put_contents( $this->staging . $replaced, 'new' );
		self::assertTrue( $this->change( 'replaced' )->apply( $replaced, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		self::assertSame(
			[
				'outcome' => 'restored',
				'reason'  => 'undo_journal',
			],
			$this->change( 'replaced', 'undo' )->undo( $replaced, 'replace', INF, 'restore' )
		);
		self::assertSame( [], preg_grep( '/^invalidate /', self::steps() ) );
		self::assertSame( 'old', file_get_contents( $replaced ) );
	}

	#[RunInSeparateProcess]
	public function test_a_host_without_link_cannot_publish_a_new_file_but_can_replace_one(): void {
		self::host( [ 'disabled' => [ 'link' ] ] );
		mkdir( $this->root . '/journals' );
		$created = $this->site . '/created.php';
		file_put_contents( $this->staging . $created, 'created' );
		// A rename would replace a name that appeared after the last check: the new file stays
		// private, and its record ready, until a host with link() completes it.
		try {
			$this->change( 'created' )->apply( $created, 'create', hash( 'sha256', 'created' ), null, INF );
			self::fail( 'A new file must not be published without link().' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The new file could not be published without replacing an existing entry.', $refused->getMessage() );
		}
		self::assertFileDoesNotExist( $created );
		self::assertSame( 'created', file_get_contents( $this->root . '/journals/created/candidate' ) );
		self::assertSame( 'ready', json_decode( (string) file_get_contents( $this->root . '/journals/created/entry.json' ), true, flags: JSON_THROW_ON_ERROR )['phase'] );
		// A replacement renames its copy over the reviewed file and needs no link.
		$replaced = $this->site . '/settings.php';
		file_put_contents( $replaced, 'old' );
		file_put_contents( $this->staging . $replaced, 'new' );
		self::assertTrue( $this->change( 'replaced' )->apply( $replaced, 'replace', hash( 'sha256', 'new' ), hash( 'sha256', 'old' ), INF ) );
		self::assertSame( 'new', file_get_contents( $replaced ) );
	}
}
