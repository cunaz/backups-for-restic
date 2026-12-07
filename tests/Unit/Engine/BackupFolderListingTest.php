<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Backup\BackupRun;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Support\Decoded;
use BackupsForRestic\Support\GoQuote;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\GiveBacks;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A backup writes the listing of each folder, its tree, from the entries it saved for the folder,
 * a line each, once the folder's files are saved. A folder whose listing is longer than the plugin
 * reads, or whose writing does not fit into the memory left, is refused with its path before the
 * entries are read, so that a folder too wide for the host never ends in PHP's fatal error. The
 * folder's entries in the parent snapshot are found by name in the parent's listing of the
 * folder, which the backup reads only where the packs of the folder's files still fit beside it.
 */
final class BackupFolderListingTest extends TestCase {

	private string $directory;
	private string $site;
	private string $work;
	private Repository $repository;
	private Identity $identity;
	private FrozenClock $clock;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'folder-listing' );
		$this->site      = $this->directory . '/site';
		mkdir( $this->site . '/wide', 0700, true );
		mkdir( $this->site . '/empty', 0700 );
		foreach ( [ 'c', 'a', 'b' ] as $name ) {
			file_put_contents( $this->site . '/wide/' . $name . '.txt', 'file ' . $name );
		}
		$this->work       = $this->directory . '/run';
		$this->identity   = new Identity( 'example.com', 'www-data' );
		$this->clock      = new FrozenClock();
		$this->repository = Repository::initialize( new InMemoryBackend(), 'listing password', $this->identity, new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
	}

	protected function tearDown(): void {
		$this->repository->limit_memory( null );
		TempDir::remove( $this->directory );
	}

	private function start( ?Id $parent_id = null, string $work = '' ): BackupRun {
		return BackupRun::start( $this->repository, new BackupPlan( [ $this->site ] ), '' === $work ? $this->work : $work, $this->identity, $this->clock, $parent_id );
	}

	private function resume(): BackupRun {
		return BackupRun::resume( $this->repository, new BackupPlan( [ $this->site ] ), $this->work, $this->identity, $this->clock );
	}

	private static function finish( BackupRun $run ): Id {
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		$id = $run->snapshot_id();
		self::assertNotNull( $id );
		return $id;
	}

	/** @return array<mixed> */
	private function state(): array {
		$state = json_decode( (string) file_get_contents( $this->work . '/state.json' ), true );
		self::assertIsArray( $state );
		return $state;
	}

	/**
	 * Steps a run until the frame of a folder holds all its entries, so that its next step writes
	 * the folder's listing.
	 *
	 * @param BackupRun $run    The run.
	 * @param string    $folder Path of the folder, empty for the root.
	 * @return array<mixed> The folder's frame.
	 */
	private function before_listing( BackupRun $run, string $folder ): array {
		return $this->before_entry( $run, $folder, null );
	}

	/**
	 * Steps a run until the frame of a folder is at the given entry, its next step.
	 *
	 * @param BackupRun $run    The run.
	 * @param string    $folder Path of the folder, empty for the root.
	 * @param int|null  $next   Position of the entry; null for the folder's listing, after its entries.
	 * @return array<mixed> The folder's frame.
	 */
	private function before_entry( BackupRun $run, string $folder, ?int $next ): array {
		for ( $tick = 0; $tick < 500; $tick++ ) {
			$stack = $this->state()['stack'];
			self::assertIsArray( $stack );
			$frame = end( $stack );
			if ( is_array( $frame ) && $folder === $frame['path'] && ( $next ?? count( $frame['entries'] ) ) === $frame['next'] ) {
				return $frame;
			}
			self::assertFalse( $run->advance( 0 ) );
		}
		self::fail( 'The backup never came to entry ' . ( $next ?? 'listing' ) . ' of ' . $folder );
	}

	/**
	 * Makes the checkpoint say that the folder's frame saved the given bytes of entries; its file of
	 * entries is cut or extended to them without writing (sparse), as resume() then finds it.
	 *
	 * @param array<mixed> $frame The folder's frame (before_listing()).
	 * @param int          $bytes Bytes of entries.
	 */
	private function claim_entries( array $frame, int $bytes ): void {
		$state = $this->state();
		$stack = $state['stack'];
		self::assertIsArray( $stack );
		$stack[ array_key_last( $stack ) ]['nodes_bytes'] = $bytes;
		$state['stack']                                   = $stack;
		file_put_contents( $this->work . '/state.json', (string) json_encode( $state, JSON_UNESCAPED_SLASHES ) );
		$handle = fopen( $this->work . '/nodes-' . $frame['sequence'] . '.jsonl', 'r+' );
		self::assertNotFalse( $handle );
		self::assertTrue( ftruncate( $handle, max( $bytes, (int) filesize( $this->work . '/nodes-' . $frame['sequence'] . '.jsonl' ) ) ) );
		fclose( $handle );
	}

	/**
	 * A folder's listing is its entries as saved, joined by commas, in the form that restic and the
	 * tree encoder write; an empty folder's has no entries.
	 */
	public function test_a_folder_listing_is_its_entries_joined_as_the_tree_encoder_writes_them(): void {
		$run   = $this->start();
		$frame = $this->before_listing( $run, $this->site . '/wide' );
		$lines = (string) file_get_contents( $this->work . '/nodes-' . $frame['sequence'] . '.jsonl' );
		self::assertSame( 3, substr_count( $lines, "\n" ) );
		self::finish( $run );

		$index = $this->repository->load_index();
		$wide  = '{"nodes":[' . implode( ',', explode( "\n", rtrim( $lines, "\n" ) ) ) . "]}\n";
		foreach ( [ $wide, "{\"nodes\":[]}\n" ] as $listing ) {
			self::assertSame( $listing, $this->repository->load_blob( $index, BlobType::Tree, Id::of( $listing ) ) );
		}
		self::assertSame( [ 'a.txt', 'b.txt', 'c.txt' ], array_map( static fn ( $node ): string => $node->name, $this->repository->load_tree( $index, Id::of( $wide ) ) ) );
	}

	/**
	 * A listing longer than the plugin reads back (PackReader::MAX_TREE_LENGTH, sealed) is refused
	 * with the folder's path before its entries are read: here they are not even on the disk.
	 */
	public function test_a_listing_longer_than_the_plugin_reads_is_refused_with_its_folder_before_it_is_read(): void {
		$frame = $this->before_listing( $this->start(), $this->site . '/wide' );
		$most  = PackReader::MAX_TREE_LENGTH - Cipher::OVERHEAD;
		$this->claim_entries( $frame, $most - 12 + 1 );
		try {
			$this->resume()->advance( 0 );
			self::fail( 'The listing is longer than the plugin reads.' );
		} catch ( FormatException $refused ) {
			self::assertSame( 'The listing of a folder is longer than the plugin reads.', $refused->getMessage() );
			self::assertSame(
				[
					'folder'     => $this->site . '/wide',
					'tree_bytes' => $most + 1,
					'limit'      => $most,
					'code'       => 'backup_folder_too_large',
				],
				$refused->context()
			);
			self::assertSame( 'backup_folder_too_large', JobError::from_throwable( $refused )->code );
		}
	}

	/**
	 * A listing as long as the plugin reads is not refused for its length: here it is refused for
	 * the memory that writing it takes, before its entries are read.
	 */
	public function test_a_listing_as_long_as_the_plugin_reads_is_written_where_memory_allows(): void {
		$frame = $this->before_listing( $this->start(), $this->site . '/wide' );
		$most  = PackReader::MAX_TREE_LENGTH - Cipher::OVERHEAD;
		$this->claim_entries( $frame, $most - 12 );
		$this->repository->limit_memory( ( new GiveBacks() )->budget( memory_get_usage( true ) + 64 * 1048576 ) );
		try {
			$this->resume()->advance( 0 );
			self::fail( 'Writing the listing does not fit.' );
		} catch ( IndexTooLarge $refused ) {
			self::assertSame( 'backup_folder_memory', $refused->context()['code'] ?? null );
			self::assertSame( MemoryBudget::tree_write( $most ), $refused->context()['tree_bytes'] ?? null );
		}
	}

	/**
	 * The folders whose listing does not fit: a folder of the site, and the root, which holds the
	 * leading folders of the site's path.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function folders(): iterable {
		yield 'a folder of the site' => [ '/site/wide', '/site/wide' ];
		yield 'the root' => [ '', '/' ];
	}

	/**
	 * A listing whose writing does not fit into the memory left is refused with the folder's path,
	 * what was measured and the moment, once PHP gave back what it keeps, before its entries are
	 * read; the job ends with a code of its own. The folder claims 16 MiB of entries, so that
	 * writing its listing needs far more than the room, by more than PHP can give back of what the
	 * run frees before it measures; and the limit is taken once PHP gave back the blocks that were
	 * freed before (GiveBacks::reserved()), which is why the strings made and let go here change
	 * nothing.
	 */
	#[DataProvider( 'folders' )]
	public function test_a_listing_that_does_not_fit_into_the_memory_left_is_refused_with_its_folder( string $folder, string $named ): void {
		$path  = '' === $folder ? '' : $this->directory . $folder;
		$frame = $this->before_listing( $this->start(), $path );
		$bytes = 16 * 1048576;
		$this->claim_entries( $frame, $bytes );
		// Blocks that earlier tests of a run freed: PHP keeps them until it is asked to give back.
		$freed = [];
		for ( $string = 0; $string < 3000; $string++ ) {
			$freed[] = str_repeat( 'f', 3000 );
		}
		unset( $freed );
		$gives = new GiveBacks();
		// Room for the index beside a backup with the smallest packs, not for writing the listing.
		$this->repository->limit_memory( $gives->budget( GiveBacks::reserved() + MemoryBudget::MARGIN + 36 * 1048576 ) );
		try {
			$this->resume()->advance( 0 );
			self::fail( 'Writing the listing does not fit.' );
		} catch ( IndexTooLarge $refused ) {
			$context = $refused->context();
			self::assertSame( 'The listing of a folder does not fit beside the memory already in use.', $refused->getMessage() );
			self::assertSame( [ 'folder', 'memory_limit', 'available', 'tree_bytes', 'moment', 'code' ], array_keys( $context ) );
			self::assertSame( '/' === $named ? '/' : $this->directory . $named, $context['folder'] );
			self::assertSame( MemoryBudget::tree_write( $bytes + 12 ), $context['tree_bytes'] );
			self::assertLessThan( $context['tree_bytes'], $context['available'] );
			self::assertSame( 'writing', $context['moment'] );
			self::assertSame( 'backup_folder_memory', JobError::from_throwable( $refused )->code );
			self::assertSame( 1, $gives->asked, 'PHP gave back what it keeps before the refusal.' );
		}
	}

	/**
	 * An open pack of listings that a folder's listing would not join is uploaded before writing the
	 * listing is measured, so that the pack's upload and the listing do not take memory at once:
	 * here the listing of wide does not fit then, and the pack that holds the listing of the folder
	 * below it was uploaded before the refusal. Each slice uploads its packs at its end, so the
	 * folder below and wide are written in one slice.
	 */
	public function test_an_open_pack_of_listings_is_uploaded_before_a_listing_that_it_would_not_hold_is_measured(): void {
		mkdir( $this->site . '/wide/sub' );
		// The content of a.txt, whose data is stored already: no pack of data opens in the slice.
		file_put_contents( $this->site . '/wide/sub/d.txt', 'file a' );
		$plan  = new BackupPlan( [ $this->site ] );
		$run   = BackupRun::start( $this->repository, $plan, $this->work, $this->identity, $this->clock, null, MemoryBudget::SMALLEST_PACK );
		$frame = $this->before_entry( $run, $this->site . '/wide', 3 );
		self::assertSame( 'sub', GoQuote::unquote( Decoded::string( $frame['entries'][3] ?? null ) ) );
		$this->claim_entries( $frame, 12 * 1048576 );
		$before = $this->repository->backend()->list( ObjectType::Data );
		// Room for the index, the packs and the listing of sub, not for writing one of 12 MiB.
		$this->repository->limit_memory( ( new GiveBacks() )->budget( GiveBacks::reserved() + 40 * 1048576 ) );
		try {
			BackupRun::resume( $this->repository, $plan, $this->work, $this->identity, $this->clock, MemoryBudget::SMALLEST_PACK )->advance( INF );
			self::fail( 'Writing the listing of wide does not fit.' );
		} catch ( IndexTooLarge $refused ) {
			self::assertSame( 'backup_folder_memory', $refused->context()['code'] ?? null );
			self::assertSame( $this->site . '/wide', $refused->context()['folder'] ?? null );
		}
		$uploaded = array_diff_key( $this->repository->backend()->list( ObjectType::Data ), $before );
		self::assertCount( 1, $uploaded, 'The pack of the listing of sub, uploaded before wide was measured.' );
		self::assertLessThan( 4096, (int) reset( $uploaded ) );
	}

	/**
	 * Entries whose last line was cut are no listing: the run stops, and the last entry is not
	 * written with a bracket for its last byte.
	 */
	public function test_entries_cut_within_their_last_line_are_not_written_as_a_listing(): void {
		$frame = $this->before_listing( $this->start(), $this->site . '/wide' );
		$this->claim_entries( $frame, (int) $frame['nodes_bytes'] - 1 );
		try {
			$this->resume()->advance( 0 );
			self::fail( 'The entries were cut.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The saved backup entries could not be read completely.', $refused->getMessage() );
			self::assertSame( [ 'file' => 'nodes-' . $frame['sequence'] . '.jsonl' ], $refused->context() );
		}
	}

	/**
	 * A backup finds the entries of its parent snapshot by name in the parent's listing: those
	 * before, between and after the parent's names are new, changed ones are read again, and the
	 * others are taken as they were.
	 */
	public function test_entries_are_found_by_name_in_the_parent_listing(): void {
		$many = $this->site . '/many';
		mkdir( $many );
		for ( $number = 1; $number <= 20; $number++ ) {
			file_put_contents( sprintf( '%s/f%02d', $many, $number ), 'content ' . $number );
		}
		$first = self::finish( $this->start() );
		file_put_contents( $many . '/f07', 'changed content' );
		file_put_contents( $many . '/f20', 'changed content' );
		foreach ( [ 'a00', 'f10b', 'z99' ] as $name ) {
			file_put_contents( $many . '/' . $name, 'new' );
		}
		$second  = self::finish( $this->start( $first, $this->directory . '/second' ) );
		$summary = Snapshot::from_json( $this->repository->load_unpacked( ObjectType::Snapshots, $second ) )->summary;
		self::assertNotNull( $summary );
		self::assertSame( 3, $summary->files_new );
		self::assertSame( 2, $summary->files_changed );
		self::assertSame( 18 + 3, $summary->files_unmodified, 'The other files of many, and those of wide.' );
	}

	/**
	 * A backup holds a folder's listing of the parent snapshot while it reads the folder's files and
	 * uploads their packs, so the listing is read only where it leaves room for that beside it
	 * (three packs); otherwise the run reads the files of the folder and of those below it again,
	 * and says so. Once the folder is written, its listing of the parent is let go.
	 */
	public function test_a_parent_listing_leaves_room_for_the_packs_and_is_let_go_with_its_folder(): void {
		$first = self::finish( $this->start() );
		$run   = $this->start( $first, $this->directory . '/second' );
		self::assertFalse( $run->advance( 0 ) );
		// Room for the listings, but not for three packs of 16 MiB beside them.
		$this->repository->limit_memory( ( new GiveBacks() )->budget( GiveBacks::reserved() + MemoryBudget::MARGIN + 32 * 1048576 ) );
		self::finish( $run );
		// The first folder below the root: the folders below it have no listing of the parent then.
		$top = '/' . strstr( ltrim( $this->site, '/' ), '/', true );
		self::assertSame( [ 'The listing of a folder in the parent snapshot does not fit into the memory that PHP has left; its files are read again: ' . $top ], $run->warnings() );

		$this->repository->limit_memory( null );
		$third = $this->start( $first, $this->directory . '/third' );
		self::finish( $third );
		self::assertSame( [], $third->warnings() );
		self::assertSame( [], ( new \ReflectionProperty( BackupRun::class, 'parent_trees' ) )->getValue( $third ), 'Each folder let its parent listing go.' );
	}

	/**
	 * A copy of a snapshot in which the site's folder has the given listing: the listings from the
	 * root down to the folder that holds the site are written again, each with the new listing of
	 * the folder below it.
	 *
	 * @param Id     $snapshot The snapshot.
	 * @param string $listing  Text of the site's listing.
	 * @return Id The copy.
	 */
	private function with_listing_of_the_site( Id $snapshot, string $listing ): Id {
		$index = $this->repository->load_index();
		$tree  = Snapshot::from_json( $this->repository->load_unpacked( ObjectType::Snapshots, $snapshot ) )->tree;
		$above = [];
		foreach ( explode( '/', ltrim( $this->site, '/' ) ) as $name ) {
			$above[] = $tree;
			$nodes   = array_values( array_filter( $this->repository->load_tree( $index, $tree ), static fn ( Node $node ): bool => $name === $node->name ) );
			self::assertCount( 1, $nodes );
			self::assertNotNull( $nodes[0]->subtree );
			$tree = $nodes[0]->subtree;
		}
		$store = new BlobStore( $this->repository, $index );
		$new   = $store->save( BlobType::Tree, $listing );
		foreach ( array_reverse( $above ) as $parent ) {
			$text = str_replace( '"' . $tree->hex() . '"', '"' . $new->hex() . '"', $this->repository->load_blob( $index, BlobType::Tree, $parent ) );
			$tree = $parent;
			$new  = $store->save( BlobType::Tree, $text );
		}
		$store->flush();
		$store->write_index();
		return $this->repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-01-02T00:00:00Z', $new, [ $this->site ] ) )->to_json() );
	}

	/**
	 * Listings of the parent that a backup cannot use: one whose node would take about 90 MB once
	 * decoded, more than a slice has beside the packs, and one that is damaged.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function unusable_listings(): iterable {
		yield 'a listing that does not fit into the memory left' => [ 'memory' ];
		yield 'a damaged listing' => [ 'damage' ];
	}

	/**
	 * A listing of the parent that cannot be used is read once for its folder, with one warning:
	 * the folder's frame has none from then on, in the checkpoint as well, so that the next slice,
	 * which a site runs in a request of its own, neither downloads it nor warns again. The site's
	 * folder holds empty and wide; the listing is read for empty, its first entry, and the next
	 * slice begins between the two.
	 */
	#[DataProvider( 'unusable_listings' )]
	public function test_a_parent_listing_that_cannot_be_used_is_not_read_again_in_the_next_slices( string $kind ): void {
		$first  = self::finish( $this->start( null, $this->directory . '/first' ) );
		$wide   = '{"nodes":[{"name":"empty","type":"dir","x":[' . str_repeat( '0,', 999999 ) . '0]}]}';
		$parent = $this->with_listing_of_the_site( $first, 'memory' === $kind ? $wide : '{"nodes":{"a":1}}' );
		if ( 'memory' === $kind ) {
			// Room for the index and the packs in each slice, not for the node of about 90 MB.
			$this->repository->limit_memory( ( new GiveBacks() )->budget( GiveBacks::reserved() + MemoryBudget::MARGIN + 40 * 1048576 ) );
		}
		$warning = 'memory' === $kind
			? 'The listing of a folder in the parent snapshot does not fit into the memory that PHP has left; its files are read again: ' . $this->site
			: 'The parent snapshot is incomplete; files are read again.';

		$run = $this->start( $parent );
		$this->before_entry( $run, $this->site, 0 );
		self::assertFalse( $run->advance( 0 ) );
		self::assertSame( [ $warning ], $run->warnings() );
		$stack = $this->state()['stack'];
		self::assertIsArray( $stack );
		$site = array_values( array_filter( $stack, fn ( mixed $frame ): bool => is_array( $frame ) && $this->site === ( $frame['path'] ?? null ) ) );
		self::assertCount( 1, $site );
		self::assertIsArray( $site[0] );
		self::assertArrayHasKey( 'parent_tree', $site[0] );
		self::assertNull( $site[0]['parent_tree'], 'The checkpoint keeps no listing of the parent for the folder.' );

		$next = $this->resume();
		$id   = self::finish( $next );
		self::assertSame( [ $warning ], $next->warnings(), 'One warning for the folder, not one in each slice.' );
		$summary = Snapshot::from_json( $this->repository->load_unpacked( ObjectType::Snapshots, $id ) )->summary;
		self::assertNotNull( $summary );
		self::assertSame( [ 3, 0 ], [ $summary->files_new, $summary->files_unmodified ], 'The files of wide are read again.' );
	}
}
