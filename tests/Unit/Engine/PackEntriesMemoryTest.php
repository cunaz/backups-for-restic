<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Doctor\Doctor;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The packs that the plugin writes are read by its own jobs under the lowest memory limit that it
 * supports (Doctor::MIN_MEMORY), beside WordPress, with room to spare. Every job that reads the
 * index decodes the record of each pack in it at once, and a check holds every entry of a pack's
 * header while it reads the pack: what a pack holds of the smallest blobs, not its size, sets the
 * memory that they take (BlobStore::MAX_PACK_ENTRIES).
 *
 * The site has 60,000 different files of 100 bytes in folders of 1,000. Each job runs in a PHP
 * process of its own with PHP's real limit and opcache off (tests/Fixtures/memory/entries.php),
 * once small strings have filled the memory to what WordPress 7.1.5 had reserved once it was
 * loaded (ReadMemoryTest) and 10 MiB more, or to more than the index budget leaves beside the
 * index of the site. Until 2026-12 the writer put the 60,000 files into one pack of 60,000
 * entries: under 96 MiB beside WordPress alone, the index, a check and a prune all ended in PHP's
 * fatal error while they decoded its record (IndexSet::add_pack()), and beside more than the
 * budget leaves as well, where the index is now refused with index_too_large before any record
 * can exhaust PHP.
 */
final class PackEntriesMemoryTest extends TestCase {

	private const int MIB = 1048576;

	/**
	 * What WordPress 7.1.5 had reserved once it was loaded (ReadMemoryTest), 34 MiB, and 10 MiB of
	 * other code beside it: the room to spare. A check of the site fits beside up to 46 MiB.
	 */
	private const float BESIDE = 44.0;

	/** More than WordPress, other code and the site's index may take beside each other under 96 MiB. */
	private const float CROWDED = 56.0;

	/** What a job that reads the site leaves below the limit at least: a sixth of it. */
	private const int ROOM = 16 * self::MIB;

	/** The site's files of 100 bytes. */
	private const int FILES = 60000;

	/** The site's blobs: one for each file, a tree for each folder of 1,000, two root trees. */
	private const int BLOBS = self::FILES + 62;

	private static string $scratch = '';

	/**
	 * The repository of the site, built once by a process of its own.
	 *
	 * @var array{directory: string, key: string, snapshots: array{first: string, second: string}, packs: list<int>, index_files: list<int>}|null
	 */
	private static ?array $made = null;

	public static function setUpBeforeClass(): void {
		self::$scratch = TempDir::create( 'pack-entries' );
	}

	public static function tearDownAfterClass(): void {
		TempDir::remove( self::$scratch );
		self::$made = null;
	}

	public function test_the_writer_puts_the_files_into_packs_of_two_thousand_entries(): void {
		$made = self::made();
		self::assertSame( [ ...array_fill( 0, 30, 2000 ), 62 ], $made['packs'], 'Thirty packs of the files and one of the trees.' );
		self::assertLessThanOrEqual( BlobStore::MAX_PACK_ENTRIES, max( $made['packs'] ) );
		self::assertSame( [ IndexFile::MAX_BLOBS, self::BLOBS - IndexFile::MAX_BLOBS ], $made['index_files'], 'Twenty-five packs in a file, as many as restic\'s 50,000 blobs of an index file take.' );
	}

	/**
	 * @return iterable<string, array{string, float, string}>
	 */
	public static function jobs(): iterable {
		yield 'the index, beside WordPress and other code' => [ 'load', self::BESIDE, 'complete' ];
		yield 'a check of every pack, beside WordPress and other code' => [ 'check', self::BESIDE, 'complete' ];
		yield 'a prune that writes an index file again, beside WordPress and other code' => [ 'prune', self::BESIDE, 'complete' ];
		yield 'the index, beside more than the budget leaves' => [ 'load', self::CROWDED, 'index_too_large' ];
		yield 'a check, beside more than the budget leaves' => [ 'check', self::CROWDED, 'index_too_large' ];
		yield 'a prune, beside more than the budget leaves' => [ 'prune', self::CROWDED, 'index_too_large' ];
	}

	/**
	 * Under 96 MiB beside WordPress and other code each job reads the site and leaves a sixth of
	 * the limit, the least of them prune, which also writes the index file of its first 25 packs
	 * again without the first five; beside more than the index budget leaves, the index is refused
	 * with its code.
	 */
	#[DataProvider( 'jobs' )]
	public function test_every_job_reads_the_packs_of_many_small_files_under_the_lowest_memory_limit_or_refuses_them_with_a_code( string $job, float $before, string $outcome ): void {
		$made   = self::made();
		$copy   = self::$scratch . '/' . $job . '-' . (int) $before;
		$limit  = Doctor::MIN_MEMORY;
		$result = self::run_fixture(
			(string) $limit,
			[
				'mode'      => $job,
				'directory' => self::copy( $made['directory'], $copy ),
				'key'       => $made['key'],
				'snapshots' => $made['snapshots'],
				'work'      => $copy . '-work',
				'before'    => $before,
			]
		);
		self::assertSame( $outcome, $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertGreaterThanOrEqual( (int) ( $before * self::MIB ), $result['reserved'], 'The memory was filled as far as intended.' );
		if ( 'complete' !== $outcome ) {
			return;
		}
		self::assertLessThanOrEqual( $limit - self::ROOM, $result['peak'], sprintf( 'The peak of %.1f MiB leaves a sixth of the limit.', $result['peak'] / self::MIB ) );
		match ( $job ) {
			'load'  => self::assertSame( self::BLOBS, $result['blobs'] ),
			'check' => self::assertSame( [ [], self::BLOBS ], [ $result['findings'], $result['verified'] ], 'No finding, and every blob opened.' ),
			default => self::assertSame( [ 5, 1 ], [ $result['packs_deleted'], $result['index_files_written'] ], 'The first five packs deleted, and their index file written again with the other twenty.' ),
		};
	}

	/**
	 * The site's repository, built once.
	 *
	 * @return array{directory: string, key: string, snapshots: array{first: string, second: string}, packs: list<int>, index_files: list<int>}
	 */
	private static function made(): array {
		if ( null === self::$made ) {
			/** @var array{directory: string, key: string, snapshots: array{first: string, second: string}, packs: list<int>, index_files: list<int>} $made */
			$made       = self::run_fixture(
				'512M',
				[
					'mode'      => 'make',
					'directory' => self::$scratch . '/site',
					'files'     => self::FILES,
					'left_out'  => 10,
				]
			);
			self::$made = $made;
		}
		return self::$made;
	}

	/**
	 * A copy of the repository for one job, as a job changes it (a prune), or leaves its lock in it.
	 *
	 * @param string $from The repository.
	 * @param string $to   Where the copy goes.
	 * @return string The copy.
	 */
	private static function copy( string $from, string $to ): string {
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $from, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		mkdir( $to, 0700 );
		foreach ( $items as $item ) {
			$target = $to . substr( $item->getPathname(), strlen( $from ) );
			if ( $item->isDir() ) {
				mkdir( $target, 0700 );
			} else {
				copy( $item->getPathname(), $target );
			}
		}
		return $to;
	}

	/**
	 * Runs the fixture in a process of its own with a request it reads from a file.
	 *
	 * @param string               $limit   PHP's memory limit of the process.
	 * @param array<string, mixed> $request What the fixture reads.
	 * @return array<string, mixed> What it printed.
	 */
	private static function run_fixture( string $limit, array $request ): array {
		$file = self::$scratch . '/request-' . $request['mode'] . '.json';
		file_put_contents( $file, json_encode( $request + [ 'root' => dirname( __DIR__, 3 ) ], JSON_THROW_ON_ERROR ) );
		$process = proc_open(
			[ PHP_BINARY, '-d', 'memory_limit=' . $limit, '-d', 'opcache.enable_cli=0', '-d', 'display_errors=stderr', dirname( __DIR__, 2 ) . '/Fixtures/memory/entries.php', $file ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		$errors = (string) stream_get_contents( $pipes[2] );
		proc_close( $process );
		$result = json_decode( $output, true );
		self::assertIsArray( $result, $output . $errors );
		return $result;
	}
}
