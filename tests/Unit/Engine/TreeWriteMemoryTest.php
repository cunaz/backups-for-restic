<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Backup\BackupRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * What a backup's writing the listing of a folder takes stays within what MemoryBudget::tree_write()
 * counts. The listing is written under a memory limit of what PHP has reserved, what the count
 * says, the block that the budget keeps free (MemoryBudget::MARGIN) and one block for what the
 * step does besides; PHP ends the process with a fatal error if the count is short. The limit
 * counts the moments in which PHP copies a growing string to a larger place, which the peak of its
 * allocator does not show. Each listing in a process of its own, so that what PHP keeps of earlier
 * tests does not count.
 */
final class TreeWriteMemoryTest extends TestCase {

	/** Entries of the folder beside its two files: a listing of about 6 MiB, more than the two blocks of slack. */
	private const int ENTRIES = 20000;

	/**
	 * Pack sizes: one that holds the listing beside others, and one that the listing fills by itself,
	 * so that it is uploaded at once.
	 *
	 * @return iterable<string, array{int}>
	 */
	public static function packs(): iterable {
		yield 'a listing that joins a pack' => [ 16777216 ];
		yield 'a listing that fills a pack by itself' => [ 4194304 ];
	}

	/**
	 * Reads the run's checkpoint.
	 *
	 * @param string $work The run's directory.
	 * @return array<mixed> The checkpoint.
	 */
	private static function state( string $work ): array {
		$state = json_decode( (string) file_get_contents( $work . '/state.json' ), true );
		self::assertIsArray( $state );
		return $state;
	}

	#[RunInSeparateProcess]
	#[DataProvider( 'packs' )]
	public function test_writing_a_folder_listing_takes_no_more_than_counted( int $pack_size ): void {
		$directory = TempDir::create( 'tree-write' );
		try {
			$site = $directory . '/site';
			mkdir( $site . '/wide', 0700, true );
			file_put_contents( $site . '/wide/a.txt', 'first' );
			file_put_contents( $site . '/wide/z.txt', 'last' );
			$work       = $directory . '/run';
			$identity   = new Identity( 'example.com', 'www-data' );
			$clock      = new FrozenClock();
			$plan       = new BackupPlan( [ $site ] );
			$repository = Repository::initialize( new InMemoryBackend(), 'tree write password', $identity, new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
			$run        = BackupRun::start( $repository, $plan, $work, $identity, $clock, null, $pack_size );

			// Until the folder's first file is saved, and its last is next.
			for ( $tick = 0; $tick < 500; $tick++ ) {
				$stack = self::state( $work )['stack'];
				self::assertIsArray( $stack );
				$frame = end( $stack );
				if ( is_array( $frame ) && $site . '/wide' === $frame['path'] && 1 === $frame['next'] ) {
					break;
				}
				self::assertFalse( $run->advance( 0 ) );
			}
			self::assertIsArray( $frame );
			self::assertSame( 1, $frame['next'] );

			// Entries as the backup writes them, named between the two files.
			$file = $work . '/nodes-' . $frame['sequence'] . '.jsonl';
			$line = (string) file_get_contents( $file );
			self::assertStringContainsString( '"name":"a.txt"', $line );
			$more = '';
			for ( $number = 0; $number < self::ENTRIES; $number++ ) {
				$more .= str_replace( '"name":"a.txt"', sprintf( '"name":"m%05d"', $number ), $line );
			}
			file_put_contents( $file, $more, FILE_APPEND );
			$state = self::state( $work );
			$stack = $state['stack'];
			self::assertIsArray( $stack );
			$stack[ array_key_last( $stack ) ]['nodes_bytes'] = (int) $frame['nodes_bytes'] + strlen( $more );
			$state['stack']                                   = $stack;
			file_put_contents( $work . '/state.json', (string) json_encode( $state, JSON_UNESCAPED_SLASHES ) );
			unset( $more, $line, $state, $stack );

			// The last file is saved, with the store made under no budget.
			$run = BackupRun::resume( $repository, $plan, $work, $identity, $clock, $pack_size );
			for ( $tick = 0; $tick < 10 && 2 !== $frame['next']; $tick++ ) {
				self::assertFalse( $run->advance( 0 ) );
				$stack = self::state( $work )['stack'];
				self::assertIsArray( $stack );
				$frame = end( $stack );
				self::assertIsArray( $frame );
			}
			self::assertSame( 2, $frame['next'] );
			$length = (int) $frame['nodes_bytes'] + 12;
			self::assertGreaterThan( 6000000, $length );
			unset( $stack, $frame );

			gc_collect_cycles();
			gc_mem_caches();
			$need  = MemoryBudget::tree_write( $length );
			$limit = memory_get_usage( true ) + $need + MemoryBudget::MARGIN + MemoryBudget::BLOCK;
			$was   = (string) ini_get( 'memory_limit' );
			$repository->limit_memory( new MemoryBudget( $limit ) );
			try {
				// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The test measures against PHP's own limit, as a host sets it.
				self::assertNotFalse( ini_set( 'memory_limit', (string) $limit ) );
				self::assertFalse( $run->advance( 0 ), 'The listing is written.' );
			} finally {
				// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores the limit of the test run.
				ini_set( 'memory_limit', $was );
			}
			$stack = self::state( $work )['stack'];
			self::assertIsArray( $stack );
			self::assertSame( $site, end( $stack )['path'] ?? null, 'The folder is written and its frame gone.' );
		} finally {
			TempDir::remove( $directory );
		}
	}
}
