<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Forget\RetentionPolicy;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\Snapshot\Manifest;
use BackupsForRestic\Engine\Snapshot\Reader;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\SnapshotSummary;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Restore\SnapshotBrowser;
use BackupsForRestic\Support\GoJson;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use PHPUnit\Framework\TestCase;

/**
 * What the snapshot browser answers for the REST routes and the command line (docs/02 §13.2): the
 * checks of a request that need no repository, a snapshot whose manifest cannot be told among
 * several, the counts of a snapshot, a page of a directory, the ID that a command line names, and
 * the preview of the next forget over the site's snapshots whatever paths they hold.
 */
final class SnapshotBrowserAnswerTest extends TestCase {

	private const array SITE_TAGS = [ 'backups-for-restic', 'site:0123456789ab' ];

	private InMemoryBackend $backend;
	private Repository $repository;
	private BlobStore $store;
	private FrozenClock $clock;

	protected function setUp(): void {
		$this->backend    = new InMemoryBackend();
		$this->repository = Repository::initialize( $this->backend, 'test password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$this->store      = new BlobStore( $this->repository, new IndexSet() );
		$this->clock      = new FrozenClock();
	}

	private function reader(): Reader {
		return new Reader( $this->repository, new Identity( 'example.com' ), $this->clock );
	}

	private function browser( ?RetentionPolicy $policy = null ): SnapshotBrowser {
		return new SnapshotBrowser( $this->reader(), 'example.com', self::SITE_TAGS, $policy, $this->clock );
	}

	/** @param list<Node> $nodes */
	private function tree( array $nodes ): Id {
		usort( $nodes, static fn ( Node $a, Node $b ): int => strcmp( $a->name, $b->name ) );
		return $this->store->save( BlobType::Tree, TreeCodec::encode( $nodes ) );
	}

	/** @param list<string> $paths */
	private function snapshot( Id $tree, string $time = '2026-01-01T00:00:00Z', array $paths = [ '/old/site' ], ?SnapshotSummary $summary = null ): string {
		$this->store->flush();
		$this->store->write_index();
		return $this->repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( $time, $tree, $paths, 'example.com', tags: self::SITE_TAGS, summary: $summary ) )->to_json() )->hex();
	}

	public function test_the_checks_of_a_request_answer_without_a_repository(): void {
		self::assertSame( SnapshotBrowser::SCOPE_SITE, SnapshotBrowser::scope( 'site' ) );
		self::assertSame( SnapshotBrowser::SCOPE_REPOSITORY, SnapshotBrowser::scope( 'repository' ) );
		self::assertSame( "na\u{FFFD}me", SnapshotBrowser::text( "na\xFFme" ) );
		self::assertSame( 'name', SnapshotBrowser::text( 'name' ) );
		self::assertSame( '"line\nbreak"', SnapshotBrowser::printable( "line\nbreak" ) );
		self::assertSame( 'plain', SnapshotBrowser::printable( 'plain' ) );
		// An offset of 0 given as a number is the start, as is one given as text.
		self::assertSame( [ 0, 10 ], SnapshotBrowser::paging( 0, 10 ) );
		self::assertSame( [ 0, 10 ], SnapshotBrowser::paging( '0', '10' ) );
		// The token of the longest path, 4,096 bytes in 16 names of 255 bytes, is the longest
		// that a request may send.
		$longest = str_repeat( '/' . str_repeat( 'n', 255 ), 16 );
		self::assertSame( 4096, strlen( $longest ) );
		$token = SnapshotBrowser::token( $longest );
		self::assertSame( $longest, SnapshotBrowser::path( $token ) );
		try {
			SnapshotBrowser::path( $token . 'A' );
			self::fail( 'A token longer than that of the longest path was taken.' );
		} catch ( InvalidArgument $refused ) {
			self::assertSame( 'invalid_snapshot_path', $refused->context()['code'] ?? null );
		}
	}

	public function test_a_snapshot_with_two_spool_manifests_is_answered_without_a_manifest(): void {
		$json     = GoJson::encode( [ 'format' => Manifest::FORMAT ] );
		$manifest = $this->tree( [ new Node( 'manifest.json', NodeType::File, size: strlen( $json ), content: [ $this->store->save( BlobType::Data, $json ) ] ) ] );
		$spool    = $this->tree( [ new Node( 'spool', NodeType::Dir, subtree: $manifest ) ] );
		$root     = $this->tree( [ new Node( 'one', NodeType::Dir, subtree: $spool ), new Node( 'two', NodeType::Dir, subtree: $spool ) ] );
		$id       = $this->snapshot( $root );

		$answer = $this->browser()->snapshot( $id );

		self::assertSame( $id, $answer['id'] );
		self::assertNull( $answer['manifest'] );
		self::assertSame( 'unreadable', $answer['manifest_state'] );
	}

	public function test_the_files_of_a_snapshot_are_its_new_changed_and_unmodified_ones(): void {
		$summary = new SnapshotSummary( '2026-01-01T00:00:00Z', '2026-01-01T00:01:00Z', files_new: 1, files_changed: 20, files_unmodified: 300, data_added: 4000, total_bytes_processed: 50000 );
		$id      = $this->snapshot( $this->tree( [] ), summary: $summary );

		$listed = $this->browser()->snapshots();
		self::assertSame( [ $id ], array_column( $listed, 'id' ) );
		self::assertSame( 321, $listed[0]['files'] );
		self::assertSame( 4000, $listed[0]['data_added'] );
		self::assertSame( 50000, $listed[0]['bytes'] );
		self::assertSame( 321, $this->browser()->snapshot( $id )['files'] );
	}

	public function test_a_page_of_a_directory_names_its_snapshot_and_a_limit_of_at_least_one(): void {
		$file    = $this->store->save( BlobType::Data, 'one!' );
		$one     = $this->tree( [ new Node( 'file.txt', NodeType::File, size: 4, content: [ $file ] ) ] );
		$root    = $this->tree( [ new Node( 'empty', NodeType::Dir, subtree: $this->tree( [] ) ), new Node( 'one', NodeType::Dir, subtree: $one ) ] );
		$id      = $this->snapshot( $root );
		$browser = $this->browser();

		// The command line asks for every entry: an empty directory is answered with a limit of 1.
		$empty = $browser->directory( $id, '/empty', 0, null );
		self::assertSame( [ $id, 0, 1, null, [] ], [ $empty['snapshot'], $empty['total'], $empty['limit'], $empty['next'], $empty['entries'] ] );
		$page = $browser->directory( $id, '/one', 0, null );
		self::assertSame( [ $id, 1, 1, null ], [ $page['snapshot'], $page['total'], $page['limit'], $page['next'] ] );
		self::assertSame( [ 'file.txt' ], array_column( $page['entries'], 'name' ) );
		self::assertSame( $id, $browser->directory( $id )['snapshot'] );
	}

	public function test_a_full_id_is_taken_as_it_is_and_a_shortened_one_from_the_repository(): void {
		$id      = $this->snapshot( $this->tree( [] ) );
		$browser = $this->browser();
		// A full ID is not looked up: the repository says when it is asked for that snapshot.
		$absent   = str_repeat( 'e', 64 );
		$requests = $this->backend->requests;
		self::assertSame( $absent, $browser->resolve( $absent ) );
		self::assertSame( $id, $browser->resolve( $id ) );
		self::assertSame( $requests, $this->backend->requests );
		// A shortened ID of 63 digits is one start of exactly one snapshot.
		self::assertSame( $id, $browser->resolve( substr( $id, 0, 63 ) ) );
		self::assertSame( $id, $browser->resolve( substr( $id, 0, 8 ) ) );
	}

	public function test_the_preview_of_the_next_forget_takes_the_site_s_snapshots_whatever_their_paths(): void {
		$tree = $this->tree( [] );
		// The site moved: its older snapshots hold another path than its newer ones.
		$moved  = $this->snapshot( $tree, '2025-12-30T00:00:00Z', [ '/old/site' ] );
		$older  = $this->snapshot( $tree, '2025-12-31T00:00:00Z', [ '/new/site' ] );
		$newest = $this->snapshot( $tree, '2026-01-01T00:00:00Z', [ '/new/site' ] );

		$site = $this->browser( new RetentionPolicy( 1 ) )->snapshots();

		self::assertSame( [ $newest, $older, $moved ], array_column( $site, 'id' ) );
		self::assertSame( [ 'keep', 'remove', 'remove' ], array_column( $site, 'retention' ) );
	}

	public function test_a_browser_without_a_clock_previews_the_next_forget_by_the_system_clock(): void {
		$tree   = $this->tree( [] );
		$older  = $this->snapshot( $tree, '2025-12-31T00:00:00Z' );
		$newest = $this->snapshot( $tree, '2026-01-01T00:00:00Z' );

		$site = ( new SnapshotBrowser( $this->reader(), 'example.com', self::SITE_TAGS, new RetentionPolicy( 1 ) ) )->snapshots();

		self::assertSame( [ $newest, $older ], array_column( $site, 'id' ) );
		self::assertSame( [ 'keep', 'remove' ], array_column( $site, 'retention' ) );
	}
}
