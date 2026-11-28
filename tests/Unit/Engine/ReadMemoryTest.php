<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Format\Compression;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A restore and a check read stored blobs beside the index, in what PHP's memory limit leaves.
 * Each case runs in a PHP process of its own with memory_limit = 128M and opcache off, as the
 * CI memory runs start a tick, and with every response held three times as WordPress holds it
 * (tests/Fixtures/memory/read.php). The memory is filled first to what WordPress and the index
 * of a repository leave of it, measured with the plugin on 2026-11-26: WordPress 7.1.5 had
 * reserved 34 MiB once it was loaded, and loaded from the cache an index of 500,000 blobs took
 * 30.5 MiB more and one of 1,000,000 blobs 60.5 MiB more. An index of 2,000,000 blobs does
 * not fit under 128 MiB at all and is refused with index_too_large (MemoryBudgetTest).
 *
 * Beside 94 MiB, the restore and check of 198645a ended with PHP's fatal error or refused a
 * group it had already downloaded (decompression_limit). Now a group is as large as the
 * memory left can take, and the peak stays more than 6 MiB below the limit.
 */
final class ReadMemoryTest extends TestCase {

	private const int MIB = 1048576;

	/** PHP's memory limit of the measured processes. */
	private const int LIMIT = 128 * self::MIB;

	/**
	 * How far below the limit a peak must stay at least. The budget keeps nothing free beside a
	 * read (MemoryBudget); beside 94 MiB the peaks of these files stay 8 MiB below the limit.
	 */
	private const int MARGIN = 2 * self::MIB;

	/** What WordPress and an index of 500,000 blobs had reserved. */
	private const float BESIDE_500000 = 64.5;

	/** What WordPress and an index of 1,000,000 blobs had reserved. */
	private const float BESIDE_1000000 = 94.0;

	/**
	 * The repositories, built once: their directories, key files and snapshots by file.
	 *
	 * @var array<string, array{directory: string, key: string, files: array<string, array{snapshot: string, sha256: string, size: int}>}>
	 */
	private static array $repositories = [];

	private static string $scratch = '';

	public static function setUpBeforeClass(): void {
		self::$scratch = TempDir::create( 'read-memory' );
	}

	public static function tearDownAfterClass(): void {
		TempDir::remove( self::$scratch );
		self::$repositories = [];
	}

	/**
	 * A repository of the given format with one file of each kind
	 * (tests/Fixtures/memory/repository.php), built once by a process of its own.
	 *
	 * @return array{directory: string, key: string, files: array<string, array{snapshot: string, sha256: string, size: int}>}
	 */
	private static function repository( int $format ): array {
		if ( ! isset( self::$repositories[ (string) $format ] ) ) {
			$process = proc_open(
				[ PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr', dirname( __DIR__, 2 ) . '/Fixtures/memory/repository.php', dirname( __DIR__, 3 ), self::$scratch . '/format-' . $format, (string) $format ],
				[
					1 => [ 'pipe', 'w' ],
					2 => [ 'pipe', 'w' ],
				],
				$pipes
			);
			self::assertIsResource( $process );
			$output = (string) stream_get_contents( $pipes[1] );
			$errors = (string) stream_get_contents( $pipes[2] );
			self::assertSame( 0, proc_close( $process ), $output . $errors );
			$repository = json_decode( $output, true );
			self::assertIsArray( $repository, $output . $errors );
			self::$repositories[ (string) $format ] = $repository;
		}
		return self::$repositories[ (string) $format ];
	}

	/**
	 * Runs one job in a process of its own.
	 *
	 * @param array<string, mixed> $request What tests/Fixtures/memory/read.php reads.
	 * @return array{outcome: string, reserved: int|null, peak: int|null, loads: int, sha256: string|null, size: int|null, findings?: list<string>}
	 */
	private static function measure( array $request ): array {
		$directory = TempDir::create( 'read-memory-run' );
		try {
			$file = $directory . '/request.json';
			file_put_contents(
				$file,
				json_encode(
					$request + [
						'root'   => dirname( __DIR__, 3 ),
						'target' => $directory . '/target',
						'work'   => $directory . '/work',
						'after'  => 0,
					],
					JSON_THROW_ON_ERROR
				)
			);
			$process = proc_open(
				[ PHP_BINARY, '-d', 'memory_limit=' . self::LIMIT, '-d', 'opcache.enable_cli=0', '-d', 'display_errors=stderr', dirname( __DIR__, 2 ) . '/Fixtures/memory/read.php', $file ],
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
		} finally {
			TempDir::remove( $directory );
		}
	}

	/**
	 * Each file with the number of range requests that reading it took before this change, when
	 * memory was not short: one group per 16 MiB or 128 blobs.
	 *
	 * @return iterable<string, array{int, string, int}>
	 */
	public static function files(): iterable {
		yield 'format 1, full chunks' => [ 1, 'chunks', 2 ];
		yield 'format 1, two chunks of a group' => [ 1, 'pairs', 1 ];
		yield 'format 1, many small blobs' => [ 1, 'small', 2 ];
		yield 'format 2, full chunks that do not compress' => [ 2, 'chunks', 2 ];
		yield 'format 2, full chunks that compress' => [ 2, 'text', 1 ];
		yield 'format 2, many small blobs' => [ 2, 'small', 2 ];
	}

	#[DataProvider( 'files' )]
	public function test_a_restore_beside_wordpress_and_an_index_of_a_million_blobs_reads_what_fits_and_stays_below_128_mib( int $format, string $name, int $groups ): void {
		if ( 2 === $format && ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$repository = self::repository( $format );
		$file       = $repository['files'][ $name ];
		$result     = self::measure(
			[
				'job'        => 'restore',
				'repository' => $repository['directory'],
				'key'        => $repository['key'],
				'snapshot'   => $file['snapshot'],
				'before'     => self::BESIDE_1000000,
			]
		);
		self::assertSame( 'complete', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( $file['sha256'], $result['sha256'], 'Staging holds exactly the file of the snapshot.' );
		self::assertGreaterThanOrEqual( 94 * self::MIB, $result['reserved'], 'The memory was filled as far as intended.' );
		self::assertLessThanOrEqual( self::LIMIT - self::MARGIN, $result['peak'], sprintf( 'The peak of %.2f MiB stays 2 MiB below the limit.', $result['peak'] / self::MIB ) );
		self::assertGreaterThanOrEqual( $groups, $result['loads'] );
	}

	#[DataProvider( 'files' )]
	public function test_a_restore_that_has_memory_enough_sends_the_requests_it_sent_before( int $format, string $name, int $groups ): void {
		if ( 2 === $format && ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$repository = self::repository( $format );
		$file       = $repository['files'][ $name ];
		$result     = self::measure(
			[
				'job'        => 'restore',
				'repository' => $repository['directory'],
				'key'        => $repository['key'],
				'snapshot'   => $file['snapshot'],
				'before'     => self::BESIDE_500000,
			]
		);
		self::assertSame( 'complete', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( $file['sha256'], $result['sha256'] );
		self::assertSame( $groups, $result['loads'], 'Beside WordPress and 500,000 blobs every group is as large as before.' );
		self::assertLessThanOrEqual( self::LIMIT - self::MARGIN, $result['peak'] );
	}

	public function test_a_two_chunk_group_is_read_one_chunk_at_a_time_when_the_pair_does_not_fit(): void {
		$repository = self::repository( 1 );
		$file       = $repository['files']['pairs'];
		$result     = self::measure(
			[
				'job'        => 'restore',
				'repository' => $repository['directory'],
				'key'        => $repository['key'],
				'snapshot'   => $file['snapshot'],
				'before'     => self::BESIDE_1000000,
			]
		);
		// Reading the pair takes three times its 16 MiB while the response arrives.
		self::assertSame( 2, $result['loads'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( $file['sha256'], $result['sha256'] );
	}

	/**
	 * The report of #52: 104.5 MiB reserved before a full chunk is read. One chunk takes three
	 * times its size while it arrives and while it is decrypted, 24.0 MiB as PHP reserves it, and
	 * 23.5 MiB are left.
	 */
	public function test_a_chunk_that_does_not_fit_beside_the_memory_in_use_is_refused_before_it_is_downloaded(): void {
		$repository = self::repository( 1 );
		$file       = $repository['files']['chunks'];
		$result     = self::measure(
			[
				'job'        => 'restore',
				'repository' => $repository['directory'],
				'key'        => $repository['key'],
				'snapshot'   => $file['snapshot'],
				'before'     => self::BESIDE_1000000 - 2,
				'after'      => 104.5,
			]
		);
		self::assertSame( 'restore_blob_memory', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( 0, $result['loads'], 'Nothing was downloaded.' );
		self::assertSame( 0, $result['size'], 'Nothing was written to the file.' );
		self::assertLessThanOrEqual( self::LIMIT - self::MARGIN, $result['peak'] );
	}

	/**
	 * The check reads packs in pieces of 8 MiB that never split a blob. Beside 94 MiB the check
	 * of 198645a ended with PHP's fatal error on a pack of full chunks in format 2: it held the
	 * piece beside the decrypted frame and twice the chunk, and the piece before beside the next
	 * response.
	 */
	public function test_a_check_beside_wordpress_and_an_index_of_a_million_blobs_verifies_full_chunks_below_128_mib(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$repository = self::repository( 2 );
		$result     = self::measure(
			[
				'job'        => 'check',
				'repository' => $repository['directory'],
				'key'        => $repository['key'],
				'before'     => self::BESIDE_1000000,
			]
		);
		self::assertSame( 'complete', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( [], $result['findings'] ?? null, 'Every blob was verified, and none is reported as damaged.' );
		self::assertLessThanOrEqual( self::LIMIT - self::MARGIN, $result['peak'], sprintf( 'The peak of %.2f MiB stays 2 MiB below the limit.', $result['peak'] / self::MIB ) );
	}

	/**
	 * Runs tests/Fixtures/memory/boundary.php in a process of its own.
	 *
	 * @param string       $job       restore or check.
	 * @param list<string> $blobs     The blobs, as kind:bytes.
	 * @param string       $state     The state of PHP's allocator.
	 * @param bool         $wordpress Whether every response is held three times, as WordPress holds it.
	 * @param array<string, int> $more  What else the fixture is told: taken, taken_at, piece.
	 * @return array{outcome: string, findings?: list<string>, verified?: int}
	 */
	private static function boundary( string $job, array $blobs, string $state, bool $wordpress, array $more = [] ): array {
		$directory = TempDir::create( 'read-memory-boundary' );
		try {
			$file = $directory . '/request.json';
			file_put_contents(
				$file,
				json_encode(
					[
						'root'      => dirname( __DIR__, 3 ),
						'job'       => $job,
						'blobs'     => $blobs,
						'state'     => $state,
						'wordpress' => $wordpress,
						'work'      => $directory . '/work',
					] + $more,
					JSON_THROW_ON_ERROR
				)
			);
			$process = proc_open(
				[ PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'opcache.enable_cli=0', '-d', 'display_errors=stderr', dirname( __DIR__, 2 ) . '/Fixtures/memory/boundary.php', $file ],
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
		} finally {
			TempDir::remove( $directory );
		}
	}

	/**
	 * Blobs that the budget lets through with exactly the most it says they take
	 * (tests/Fixtures/memory/boundary.php), as a restore reads them and as a check does, in the
	 * states of PHP's allocator that a request can leave: small strings made and let go while
	 * the blob arrives, whose pages PHP keeps, or blocks of 2 MiB cut up by strings of 1 MiB.
	 * Before the budget counted what PHP reserves, a restore refused such a blob after it was
	 * downloaded (decompression_limit) or ended with PHP's fatal error, and a check reported it
	 * as damaged (blob_corrupt). A group of two chunks that fills MAX_BYTES, from a pack with
	 * bytes after it, is read through three copies of its response as WordPress holds them; so
	 * is a group whose raw copy, with the response's head in front, takes a page more than its
	 * body, which ran into PHP's limit before the budget counted that head
	 * (MemoryBudget::RESPONSE_HEAD). So are groups and pieces in which a blob before the last
	 * takes more beside the range than the blob whose opening by itself takes the most: they ran
	 * into PHP's limit, or were refused after their download, while the budget counted only that
	 * one beside the range (RangePlan), in a heap whose blocks have no free run of the longest
	 * blob's size left as well as in a quiet one.
	 *
	 * @return iterable<string, array{string, list<string>, string, bool}>
	 */
	public static function boundaries(): iterable {
		foreach ( [ 'restore', 'check' ] as $job ) {
			yield $job . ': full chunk in raw blocks' => [ $job, [ 'zraw:8388608' ], 'quiet', false ];
			yield $job . ': full chunk in raw blocks, small strings while it arrives' => [ $job, [ 'zraw:8388608' ], 'churn', false ];
			yield $job . ': full chunk that compresses' => [ $job, [ 'ztext:8388608' ], 'quiet', false ];
			yield $job . ': full chunk that compresses, small strings while it arrives' => [ $job, [ 'ztext:8388608' ], 'churn', false ];
			yield $job . ': chunk of 1.5 MiB that compresses, small strings while it arrives' => [ $job, [ 'ztext:1572864' ], 'churn', false ];
			yield $job . ': chunk of 1.5 MiB that compresses, blocks cut up' => [ $job, [ 'ztext:1572864' ], 'fragmented', false ];
			yield $job . ': uncompressed chunk of 1.1 MiB, blocks cut up' => [ $job, [ 'raw:1153434' ], 'fragmented', false ];
			yield $job . ': blob of 200 bytes without a declared size' => [ $job, [ 'ztiny:200' ], 'quiet', false ];
			foreach ( [ 'quiet', 'full' ] as $state ) {
				yield $job . ': blobs of 50, 500 and 50 KB, the middle one beside the range, ' . $state => [ $job, [ 'raw:51168', 'raw:511968', 'raw:51168' ], $state, true ];
				yield $job . ': a compressed blob of 1.1 MB content, then raw blobs of 1.1 MB and 270 KB, the first raw one beside the range, ' . $state => [ $job, [ 'zmix:1100000:39900', 'raw:1153400', 'raw:274504' ], $state, true ];
			}
			yield $job . ': four compressed blobs, each decoded beside the range' => [ $job, [ 'zmix:635428:476400', 'zmix:681502:347400', 'zmix:542422:292700', 'zmix:668410:554600' ], 'quiet', true ];
		}
		foreach ( [ 'quiet', 'churn', 'fragmented' ] as $state ) {
			yield 'restore: two chunks that fill a group, three copies of the response, ' . $state => [ 'restore', [ 'raw:8388576', 'raw:8388576' ], $state, true ];
			yield 'restore: two chunks whose response head takes a page more, ' . $state => [ 'restore', [ 'raw:8388556', 'raw:8388556' ], $state, true ];
		}
	}

	/**
	 * @param list<string> $blobs The blobs, as kind:bytes.
	 */
	#[DataProvider( 'boundaries' )]
	public function test_what_the_budget_lets_through_is_not_refused_for_memory_once_it_is_downloaded( string $job, array $blobs, string $state, bool $wordpress ): void {
		if ( [] !== array_filter( $blobs, static fn ( string $blob ): bool => ! str_starts_with( $blob, 'raw:' ) ) && ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$result = self::boundary( $job, $blobs, $state, $wordpress );
		self::assertSame( 'read', $result['outcome'], (string) json_encode( $result ) );
		if ( 'check' === $job ) {
			self::assertSame( [], $result['findings'] ?? null, 'Nothing is reported as damaged.' );
			self::assertSame( count( $blobs ) + 1, $result['verified'] ?? null, 'The tree and the blobs were verified.' );
		}
	}

	/**
	 * Groups and pieces of large blobs, the MiB that other code keeps once a range has arrived,
	 * and for a check how many first blobs a piece takes, the offset of the range at which other
	 * code keeps its memory, and how many blobs are not verified.
	 *
	 * @return iterable<string, array{string, list<string>, array<string, int>, int}>
	 */
	public static function taken(): iterable {
		yield 'restore: one full chunk' => [ 'restore', [ 'raw:8388608' ], [], 0 ];
		yield 'restore: two blobs of 3 MiB' => [ 'restore', [ 'raw:3145728', 'raw:3145728' ], [], 0 ];
		yield 'restore: three blobs of 3 MiB' => [ 'restore', [ 'raw:3145728', 'raw:3145728', 'raw:3145728' ], [ 'taken' => 10 ], 0 ];
		yield 'check: one full chunk' => [ 'check', [ 'raw:8388608' ], [], 1 ];
		yield 'check: a piece of two blobs of 3 MiB' => [ 'check', [ 'raw:3145728', 'raw:3145728' ], [ 'piece' => 2 ], 1 ];
		yield 'check: a piece of three blobs of 2.5 MiB' => [
			'check',
			[ 'raw:2621440', 'raw:2621440', 'raw:2621440' ],
			[
				'piece' => 3,
				'taken' => 10,
			],
			2,
		];
		yield 'check: a second piece of a blob of 40 KB and one of 3 MiB' => [
			'check',
			[ 'raw:3145728', 'raw:3145728', 'raw:40000', 'raw:3145728' ],
			[
				'piece'    => 2,
				'taken'    => 10,
				'taken_at' => 2 * 3145760,
			],
			1,
		];
	}

	/**
	 * Memory that other code keeps once a range has arrived, which the budget could not count
	 * before the download: the reader measures again before it opens a blob. A restore refuses
	 * the blob, a check verifies the pack's hash and header and reports the blobs that no longer
	 * fit as not verified, where each ran into PHP's limit before. In a group or piece of more
	 * than one, every blob but the last is opened beside the whole range: counted as the last,
	 * which lets the range go, the first one runs into PHP's limit. A second piece gives back
	 * no more than its own bytes.
	 *
	 * @param list<string>       $blobs The blobs, as kind:bytes.
	 * @param array<string, int> $more  What else the fixture is told.
	 */
	#[DataProvider( 'taken' )]
	public function test_memory_that_other_code_takes_once_a_range_has_arrived_is_refused_and_not_run_into( string $job, array $blobs, array $more, int $unverified ): void {
		$result = self::boundary( $job, $blobs, 'taken', true, $more );
		if ( 'restore' === $job ) {
			self::assertSame( 'restore_blob_memory: The next blob of the restore does not fit beside the memory already in use.', $result['outcome'] );
			return;
		}
		self::assertSame( 'read', $result['outcome'], (string) json_encode( $result ) );
		$expected = 1 === count( $blobs ) ? 'The only blob' : sprintf( '%d of the %d blobs', $unverified, count( $blobs ) );
		self::assertSame( [ 'warning:pack_memory: ' . $expected ], array_map( static fn ( string $finding ): string => (string) preg_replace( '/ of the pack .*/', '', $finding ), $result['findings'] ?? [] ) );
		self::assertSame( 1 + count( $blobs ) - $unverified, $result['verified'] ?? null, 'The tree and the blobs that fitted.' );
	}

	public function test_a_check_with_less_than_a_block_left_says_that_it_could_not_read_the_pack(): void {
		$result = self::boundary( 'check', [ 'raw:1048576' ], 'short', true );
		self::assertSame( 'read', $result['outcome'], (string) json_encode( $result ) );
		self::assertSame( [ 'warning:pack_unread: Beyond its header, the pack could not be read at all in the memory that PHP has left: not even its smallest piece fits. It was not verified; raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.' ], $result['findings'] ?? null );
	}
}
