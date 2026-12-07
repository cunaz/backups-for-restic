<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\Restore\RestoreRun;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Support\GoQuote;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Staging into a folder that takes several spellings for one name as ext4 and f2fs with
 * casefold do. A snapshot made where both spellings were apart can hold two names that such a
 * folder takes for one; neither entry is written over the other, and the restore stops at the
 * second with a reason of its own that names both. EquatingStagingTest runs these tests on a
 * real file system, EquatingHostStagingTest on any with the rule in PHP (EquatingHost).
 */
abstract class EquatingStagingTestCase extends TestCase {

	private Repository $repository;
	private BlobStore $store;
	protected string $target;
	private string $work;

	/**
	 * Makes the folder that takes several spellings for one name and one beside it that keeps
	 * them apart.
	 *
	 * @return array{string, string} The equating folder, and the other.
	 */
	abstract protected function folders(): array;

	/** Removes what folders() made. */
	abstract protected function remove_folders(): void;

	protected function setUp(): void {
		[ $equating, $apart ] = $this->folders();
		$this->target         = $equating . '/target';
		$this->work           = $apart . '/work';
		mkdir( $this->target, 0700 );
		mkdir( $this->work, 0700 );
		$this->repository = Repository::initialize( new InMemoryBackend(), 'test password', new Identity( 'example.test' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$this->store      = new BlobStore( $this->repository, new IndexSet() );
	}

	protected function tearDown(): void {
		// A test without an equating folder was skipped before it had folders.
		if ( isset( $this->work ) ) {
			$this->remove_folders();
		}
	}

	/**
	 * Two names of one folder, in the order of the snapshot's tree, that the folder takes for one.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function equated(): array {
		return [
			'case'                    => [ 'Photo.jpg', 'photo.jpg' ],
			'sharp s'                 => [ 'strasse.jpg', 'straße.jpg' ],
			'composed and decomposed' => [ "cafe\u{301}.jpg", "caf\u{e9}.jpg" ],
		];
	}

	#[DataProvider( 'equated' )]
	public function test_the_second_of_two_files_that_the_folder_takes_for_one_stops_the_restore_and_names_both( string $first, string $second ): void {
		// A file before both, which tmpfs lists after them: the folder's other entries are not
		// the one named.
		$snapshot = $this->snapshot( [ $this->directory( 'album', [ $this->file( '0.jpg', 'zero' ), $this->file( $first, 'first' ), $this->file( $second, 'second' ) ] ) ] );
		$this->refused( $snapshot, '/album/' . $first, '/album/' . $second );
		// Nothing was written over the first file.
		self::assertSame( [ '0.jpg', $first ], array_values( array_diff( (array) scandir( $this->target . '/album' ), [ '.', '..' ] ) ) );
		self::assertSame( 'first', file_get_contents( $this->target . '/album/' . $first ) );
	}

	public function test_the_second_of_two_folders_that_the_folder_takes_for_one_stops_the_restore_and_names_both(): void {
		$snapshot = $this->snapshot(
			[
				$this->directory( 'Photos', [ $this->file( 'one.jpg', 'first' ) ] ),
				$this->directory( 'photos', [ $this->file( 'two.jpg', 'second' ) ] ),
			]
		);
		$this->refused( $snapshot, '/Photos', '/photos' );
		self::assertSame( [ 'Photos' ], array_values( array_diff( (array) scandir( $this->target ), [ '.', '..' ] ) ) );
		self::assertSame( [ 'one.jpg' ], array_values( array_diff( (array) scandir( $this->target . '/Photos' ), [ '.', '..' ] ) ) );
	}

	public function test_names_that_the_folder_keeps_apart_are_restored(): void {
		// Simple case folding takes both for one, ext4's casefolding does not: a dotless i.
		$snapshot = $this->snapshot( [ $this->directory( 'album', [ $this->file( "\u{131}.jpg", 'first' ), $this->file( 'i.jpg', 'second' ) ] ) ] );
		$this->finish( $this->start( $snapshot ) );
		self::assertSame( 'first', file_get_contents( $this->target . "/album/\u{131}.jpg" ) );
		self::assertSame( 'second', file_get_contents( $this->target . '/album/i.jpg' ) );
	}

	/** Starts the restore of a whole snapshot into the equating folder. */
	protected function start( Id $snapshot ): RestoreRun {
		return RestoreRun::start( $this->repository, $snapshot, $this->target, $this->work, [ '/' ], new Identity( 'example.test' ), new FrozenClock() );
	}

	/** Runs the restore of a snapshot and checks that it stops at the second of two names. */
	private function refused( Id $snapshot, string $first, string $second ): void {
		$run = $this->start( $snapshot );
		try {
			$this->finish( $run );
			self::fail( 'The restore staged ' . json_encode( $first ) . ' and ' . json_encode( $second ) . ' in one folder that takes both for one.' );
		} catch ( \Throwable $refused ) {
			self::assertInstanceOf( StorageFailed::class, $refused, 'The restore stopped with: ' . $refused->getMessage() );
			self::assertSame( 'staging_names_equated', $refused->context()['code'] ?? null );
			self::assertSame( 'staging_names_equated', JobError::from_throwable( $refused, JobType::Restore )->code );
			self::assertSame(
				'The file system of the staging directory takes the snapshot paths "' . self::spelled( $first ) . '" and "' . self::spelled( $second ) . '" for one name.',
				$refused->getMessage()
			);
		}
	}

	/** A snapshot path as the refusal names it: every character outside ASCII escaped. */
	private static function spelled( string $path ): string {
		return GoQuote::quote( $path, GoQuote::OUTSIDE_ASCII );
	}

	protected function finish( RestoreRun $run ): void {
		for ( $steps = 0; $steps < 1000; ++$steps ) {
			if ( $run->advance( INF ) ) {
				return;
			}
		}
		self::fail( 'The restore did not make bounded forward progress.' );
	}

	protected function file( string $name, string $body ): Node {
		$blob = $this->store->save( BlobType::Data, $body );
		return new Node( $name, NodeType::File, 0644, '2026-01-01T00:00:00Z', size: strlen( $body ), content: [ $blob ] );
	}

	/** @param list<Node> $nodes */
	protected function directory( string $name, array $nodes ): Node {
		usort( $nodes, static fn ( Node $a, Node $b ): int => strcmp( $a->name, $b->name ) );
		return new Node( $name, NodeType::Dir, 0755, '2026-01-01T00:00:00Z', subtree: $this->store->save( BlobType::Tree, TreeCodec::encode( $nodes ) ) );
	}

	/** @param list<Node> $nodes */
	protected function snapshot( array $nodes ): Id {
		$root = $this->directory( 'root', $nodes );
		self::assertNotNull( $root->subtree );
		$this->store->flush();
		$this->store->write_index();
		return $this->repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-01-01T00:00:00Z', $root->subtree, [ '/' ] ) )->to_json() );
	}
}
