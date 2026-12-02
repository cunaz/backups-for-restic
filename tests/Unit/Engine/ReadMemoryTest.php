<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A restore and a check read stored blobs beside the index, in what PHP's memory limit leaves.
 * Each case runs in a PHP process of its own with memory_limit = 128M and opcache off, as the
 * CI memory runs start a tick, and with every other response held three times as WordPress holds
 * it (tests/Fixtures/memory/read.php); a range of a pack goes into the run's private file, as
 * WordPress' HTTP API streams an answer into a file. The memory is filled first to what
 * WordPress and the index of a repository leave of it, measured with the plugin on 2026-11-26:
 * WordPress 7.1.5 had reserved 34 MiB once it was loaded, and loaded from the cache an index of
 * 500,000 blobs took 30.5 MiB more and one of 1,000,000 blobs 60.5 MiB more. An index of
 * 2,000,000 blobs does not fit under 128 MiB at all and is refused with index_too_large
 * (MemoryBudgetTest).
 *
 * Beside 94 MiB, the restore and check of 198645a ended with PHP's fatal error or refused a
 * group it had already downloaded (decompression_limit); 7fde8d9 read such a group in more
 * requests, as small as the memory left let a range and its copies be. Now a group is read in the
 * one request that the transfer allows whatever memory is left, and memory decides only whether
 * a blob can be opened (ADR 0036).
 */
final class ReadMemoryTest extends TestCase {

	private const int MIB = 1048576;

	/** PHP's memory limit of the measured processes. */
	private const int LIMIT = 128 * self::MIB;

	/**
	 * How far below the limit a peak must stay at least. The budget keeps a block free beside a
	 * read (MemoryBudget::MARGIN); beside 94 MiB the peaks of these files stay 4 MiB below the
	 * limit.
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

	/**
	 * The repositories of tests/Fixtures/memory/header.php, built once.
	 *
	 * @var array{sound: array{directory: string, key: string, pack: string, claims: int, size: int}, cut: array{directory: string, key: string, pack: string, claims: int, size: int}}|null
	 */
	private static ?array $headers = null;

	private static string $scratch = '';

	public static function setUpBeforeClass(): void {
		self::$scratch = TempDir::create( 'read-memory' );
	}

	public static function tearDownAfterClass(): void {
		TempDir::remove( self::$scratch );
		self::$repositories = [];
		self::$headers      = null;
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
	 * Runs a fixture in a process of its own with a request it reads from a file.
	 *
	 * @param string               $fixture Fixture under tests/Fixtures/memory.
	 * @param string               $limit   PHP's memory limit of the process.
	 * @param array<string, mixed> $request What the fixture reads.
	 * @return array<string, mixed> What it printed.
	 */
	private static function run_fixture( string $fixture, string $limit, array $request ): array {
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
				[ PHP_BINARY, '-d', 'memory_limit=' . $limit, '-d', 'opcache.enable_cli=0', '-d', 'display_errors=stderr', dirname( __DIR__, 2 ) . '/Fixtures/memory/' . $fixture, $file ],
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
	 * Runs one job in a process of its own (tests/Fixtures/memory/read.php).
	 *
	 * @param array<string, mixed> $request What the fixture reads.
	 * @return array{outcome: string, reserved: int|null, peak: int|null, loads: int, sha256: string|null, size: int|null, findings?: list<string>}
	 */
	private static function measure( array $request ): array {
		/** @var array{outcome: string, reserved: int|null, peak: int|null, loads: int, sha256: string|null, size: int|null, findings?: list<string>} */
		return self::run_fixture( 'read.php', (string) self::LIMIT, $request );
	}

	/**
	 * Each file with the number of range requests that reading it takes when memory is not short:
	 * one group per 16 MiB or 128 blobs.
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
		yield 'format 2, 128 blobs of 100 KiB' => [ 2, 'hundreds', 1 ];
	}

	/**
	 * Beside 94 MiB, 7fde8d9 read the group of two chunks in two requests, as the pair and its
	 * copies did not fit; now it is one, as with memory enough.
	 */
	#[DataProvider( 'files' )]
	public function test_a_restore_beside_wordpress_and_an_index_of_a_million_blobs_reads_in_the_requests_of_memory_enough_below_128_mib( int $format, string $name, int $groups ): void {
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
		self::assertGreaterThanOrEqual( 94 * self::MIB, $result['reserved'], 'The memory was filled as far as intended.' );
		self::assertLessThanOrEqual( self::LIMIT - self::MARGIN, $result['peak'], sprintf( 'The peak of %.2f MiB stays 2 MiB below the limit.', $result['peak'] / self::MIB ) );
		if ( 2 === $format && 'chunks' === $name && self::decoder_copies() ) {
			// ext-zstd 0.15 takes three times the content: opening a full chunk in raw blocks
			// counts 36 MiB, more than WordPress and the index leave. It is refused unread.
			self::assertSame( 'restore_blob_memory', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
			self::assertSame( 0, $result['loads'] );
			return;
		}
		self::assertSame( 'complete', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( $file['sha256'], $result['sha256'], 'Staging holds exactly the file of the snapshot.' );
		self::assertSame( $groups, $result['loads'], 'One request for each group, as with memory enough.' );
	}

	/**
	 * The repositories of tests/Fixtures/memory/header.php, built once by a process of its own: a
	 * pack of 50,000 data blobs of 100 bytes, sound and cut short.
	 *
	 * @return array{sound: array{directory: string, key: string, pack: string, claims: int, size: int}, cut: array{directory: string, key: string, pack: string, claims: int, size: int}}
	 */
	private static function header_repositories(): array {
		if ( null === self::$headers ) {
			/** @var array{sound: array{directory: string, key: string, pack: string, claims: int, size: int}, cut: array{directory: string, key: string, pack: string, claims: int, size: int}} $made */
			$made = self::run_fixture(
				'header.php',
				'512M',
				[
					'mode'      => 'make',
					'directory' => self::$scratch . '/header',
					'blobs'     => 50000,
				]
			);
			self::assertSame( 1850032, $made['sound']['claims'], 'The header of 50,000 entries.' );
			self::assertGreaterThanOrEqual( 6 * self::MIB, $made['cut']['claims'], 'The cut pack claims a header of 6 to 10 MiB.' );
			self::$headers = $made;
		}
		return self::$headers;
	}

	/**
	 * A sound pack of 50,000 small blobs, whose header of 1.85 MB is about 17 MB with its entries
	 * while it is read, and that pack cut short so that its last four bytes claim a header of
	 * 6 to 10 MiB: each with memory enough and with memory short, where other code has filled
	 * PHP's memory once the index is loaded.
	 *
	 * @return iterable<string, array{string, string, float, list<string>, bool}>
	 */
	public static function headers(): iterable {
		yield 'a sound pack with memory enough' => [ 'sound', '128M', 34.0, [], true ];
		yield 'a sound pack with memory short' => [ 'sound', '128M', 114.0, [ 'warning:pack_header_memory' ], false ];
		yield 'a cut pack with memory enough' => [ 'cut', '512M', 34.0, [ 'error:pack_size', 'error:pack_hash' ], false ];
		yield 'a cut pack with memory short' => [ 'cut', '128M', 116.0, [ 'error:pack_size', 'error:pack_hash' ], false ];
	}

	/**
	 * In a process of its own with PHP's real limit, a check reads a pack's header only where what
	 * reading it takes fits beside the memory in use, and reads the pack for its hash either way: a
	 * sound pack whose header does not fit is the warning pack_header_memory, a damaged one stays
	 * pack_hash, and none ends in PHP's fatal error. Until 2026-12 the header and its entries were
	 * read outside the budget, and with the memory short of these cases PHP ended the request
	 * (PackReader::read_header() building the entries for the sound pack, Cipher::open() for the
	 * header that the cut pack claims).
	 *
	 * @param list<string> $findings Severity:code of the findings.
	 */
	#[DataProvider( 'headers' )]
	public function test_a_check_reads_a_pack_header_only_where_it_fits_and_never_ends_in_a_fatal_error( string $kind, string $limit, float $before, array $findings, bool $verified ): void {
		$repository = self::header_repositories()[ $kind ];
		$result     = self::run_fixture(
			'header.php',
			$limit,
			[
				'mode'       => 'check',
				'repository' => $repository['directory'],
				'key'        => $repository['key'],
				'before'     => $before,
			]
		);
		self::assertSame( 'complete', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( $findings, $result['findings'] );
		self::assertGreaterThanOrEqual( (int) ( $before * self::MIB ), $result['reserved'], 'The memory was filled as far as intended.' );
		self::assertSame( $verified, $result['verified'] > 50000, 'The blobs of the pack are verified only where its header was read.' );
	}

	/**
	 * Whether the loaded zstd extension copies its output once more, as 0.15 does
	 * (MemoryBudget::decoder_buffers()).
	 */
	private static function decoder_copies(): bool {
		return str_starts_with( (string) phpversion( 'zstd' ), '0.15.' );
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

	/**
	 * The 128 compressed blobs of 100 KiB of a file make one group of 4.4 MB. With 6 MiB left, 7fde8d9
	 * could not hold that range and its copies and read the group in pieces; now it is one request
	 * into the private file, and each blob is opened in the 4 MiB that the budget leaves for it:
	 * its strings in the free pages of PHP's blocks, which the budget asks PHP about, and its
	 * decoding beside them.
	 */
	public function test_a_restore_of_128_compressed_blobs_of_100_kib_with_6_mib_left_reads_them_in_one_request(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$repository = self::repository( 2 );
		$file       = $repository['files']['hundreds'];
		$result     = self::measure(
			[
				'job'        => 'restore',
				'repository' => $repository['directory'],
				'key'        => $repository['key'],
				'snapshot'   => $file['snapshot'],
				'before'     => self::BESIDE_500000,
				'after'      => 122.0,
			]
		);
		self::assertSame( 'complete', $result['outcome'], json_encode( $result, JSON_THROW_ON_ERROR ) );
		self::assertSame( $file['sha256'], $result['sha256'] );
		self::assertGreaterThanOrEqual( 122 * self::MIB, $result['reserved'], 'The limit left 6 MiB at most.' );
		self::assertLessThan( 122 * self::MIB + 65536, $result['reserved'], 'And hardly less.' );
		self::assertSame( 1, $result['loads'], 'The group in one request.' );
	}

	/**
	 * The report of #52: 104.5 MiB reserved before a full chunk is read. Opening the chunk takes its
	 * stored bytes, its ciphertext and its plaintext at once, each with memory of its own, and the
	 * block that Poly1305's pages count in: 26.0 MiB, beside the block the budget keeps free, where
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
	 * The check downloads a pack in pieces of 8 MiB that never split a blob into its private file.
	 * Beside 94 MiB the check of 198645a ended with PHP's fatal error on a pack of full chunks in
	 * format 2: it held the piece beside the decrypted frame and twice the chunk, and the piece
	 * before beside the next response.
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
		// With ext-zstd 0.15, which takes three times the content, the full chunks do not fit and
		// are left unverified; nothing is reported as damaged either way.
		self::assertSame( self::decoder_copies() ? [ 'warning:pack_memory' ] : [], $result['findings'] ?? null, 'Every blob that fits was verified, and none is reported as damaged.' );
		self::assertLessThanOrEqual( self::LIMIT - self::MARGIN, $result['peak'], sprintf( 'The peak of %.2f MiB stays 2 MiB below the limit.', $result['peak'] / self::MIB ) );
	}

	/**
	 * Runs tests/Fixtures/memory/boundary.php in a process of its own.
	 *
	 * @param string             $job   restore or check.
	 * @param list<string>       $blobs The blobs, as kind:bytes.
	 * @param string             $state The state of PHP's allocator.
	 * @param array<string, int> $more  What else the fixture is told: taken, taken_at, piece, freed, extra.
	 * @return array{outcome: string, need?: int, peak?: int, loads?: int, findings?: list<string>, verified?: int, gave?: list<int>}
	 */
	private static function boundary( string $job, array $blobs, string $state, array $more = [] ): array {
		/** @var array{outcome: string, need?: int, peak?: int, loads?: int, findings?: list<string>, verified?: int, gave?: list<int>} */
		return self::run_fixture(
			'boundary.php',
			'512M',
			[
				'job'   => $job,
				'blobs' => $blobs,
				'state' => $state,
			] + $more
		);
	}

	/**
	 * Blobs that the budget lets through by zero bytes at the boundary that a job meets on a host
	 * (tests/Fixtures/memory/boundary.php): after an earlier read of them in the same process, PHP's
	 * limit, which the budget takes as its own, leaves the count of the blob that takes the most
	 * and the block kept free; as a restore reads them and as a check does, in the states of PHP's
	 * allocator that a request can leave. Among them: the six blobs of the third review, whose
	 * second read at its plan and the block kept free ran into PHP's limit on 21f70ed and 7fde8d9
	 * (a block that PHP kept from the first read); a full chunk stored, compressed and not; blobs
	 * at the edges of a page, whose stored bytes, ciphertext or plaintext take a page more than
	 * their length and 25 bytes (the length and 32 bytes, (L + 32) mod 4096 from 1 to 7), and
	 * frames of 4,071 bytes beyond a page, whose plaintext openssl_decrypt() makes one byte longer;
	 * and a compressed blob that fits only because PHP's free pages take its strings, which the
	 * budget asks PHP about; and groups after whose first blob PHP keeps the block that blob
	 * emptied (the state kept), which takes the next blob's strings although PHP counts it as
	 * reserved. With the zstd extension that PHP has loaded, 0.16 to 0.18 or 0.15.
	 *
	 * @return iterable<string, array{string, list<string>, string}>
	 */
	public static function boundaries(): iterable {
		$six = [ 'raw:50096', 'raw:564093', 'raw:3436519', 'raw:517557', 'raw:172409', 'raw:51188' ];
		foreach ( [ 'restore', 'check' ] as $job ) {
			foreach ( [ 'quiet', 'full' ] as $state ) {
				yield $job . ': the six blobs of the third review, ' . $state => [ $job, $six, $state ];
			}
			yield $job . ': full chunk, uncompressed' => [ $job, [ 'raw:8388608' ], 'quiet' ];
			yield $job . ': full chunk in raw blocks' => [ $job, [ 'zraw:8388608' ], 'quiet' ];
			yield $job . ': full chunk in raw blocks, small strings while it arrives' => [ $job, [ 'zraw:8388608' ], 'churn' ];
			yield $job . ': full chunk that compresses' => [ $job, [ 'ztext:8388608' ], 'quiet' ];
			yield $job . ': full chunk that compresses, small strings while it arrives' => [ $job, [ 'ztext:8388608' ], 'churn' ];
			yield $job . ': chunk of 1.5 MiB that compresses, blocks cut up' => [ $job, [ 'ztext:1572864' ], 'fragmented' ];
			yield $job . ': uncompressed chunk of 1.1 MiB, blocks cut up' => [ $job, [ 'raw:1153434' ], 'fragmented' ];
			yield $job . ': blob of 200 bytes without a declared size' => [ $job, [ 'ztiny:200' ], 'quiet' ];
			foreach ( [ 'quiet', 'full' ] as $state ) {
				yield $job . ': stored bytes 1, 4 and 7 bytes beyond a page in a block, ' . $state => [ $job, [ 'raw:409537', 'raw:409540', 'raw:409543' ], $state ];
				yield $job . ': stored bytes 1 and 7 bytes beyond a page, with memory of their own, ' . $state => [ $job, [ 'raw:3276737', 'raw:3276743' ], $state ];
				yield $job . ': frames of 4,071 bytes beyond a page, ' . $state => [ $job, [ 'zraw:85978', 'zraw:1232831', 'zraw:3075989' ], $state ];
			}
			yield $job . ': a compressed blob whose strings take free pages' => [ $job, [ 'zmix:4194304:40000' ], 'probed' ];
			yield $job . ': stored bytes 1, 4 and 7 bytes beyond a page in a block, a block kept' => [ $job, [ 'raw:409537', 'raw:409540', 'raw:409543' ], 'kept' ];
			yield $job . ': eight blobs of 600,000 bytes, a block kept' => [ $job, array_fill( 0, 8, 'raw:600000' ), 'kept' ];
			yield $job . ': frames of 4,071 bytes beyond a page, a block kept' => [ $job, [ 'zraw:85978', 'zraw:1232831', 'zraw:3075989' ], 'kept' ];
		}
	}

	/**
	 * @param list<string> $blobs The blobs, as kind:bytes.
	 */
	#[DataProvider( 'boundaries' )]
	public function test_what_the_budget_lets_through_is_opened_within_its_count_and_the_block_kept_free( string $job, array $blobs, string $state ): void {
		if ( [] !== array_filter( $blobs, static fn ( string $blob ): bool => ! str_starts_with( $blob, 'raw:' ) ) && ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$result = self::boundary( $job, $blobs, $state );
		$said   = (string) json_encode( $result );
		self::assertLessThanOrEqual( ( $result['need'] ?? 0 ) + MemoryBudget::MARGIN, $result['peak'] ?? PHP_INT_MAX, $said );
		// At the boundary, the history of PHP's heap decides between two answers that are both
		// right: every blob read, or, where the memory that the read met at its first blob is
		// less than the count, none: a restore refuses before the download, a check opens none
		// of the pack's blobs. Never some of them, refused once others were read.
		if ( 'check' === $job ) {
			$findings = $result['findings'] ?? null;
			$all      = [] === $findings && count( $blobs ) + 1 === ( $result['verified'] ?? null );
			$unread   = 'warning:pack_memory: ' . ( 1 === count( $blobs ) ? 'The only blob' : count( $blobs ) . ' of the ' . count( $blobs ) . ' blobs' );
			$none     = 1 === ( $result['verified'] ?? null ) && is_array( $findings ) && 1 === count( $findings ) && str_starts_with( $findings[0], $unread );
			self::assertSame( 'read', $result['outcome'], $said );
			self::assertTrue( $all || $none, 'The tree and every blob were verified, or none of the blobs was opened: ' . $said );
		} else {
			$read    = 'read' === $result['outcome'] && 1 === ( $result['loads'] ?? null );
			$refused = str_starts_with( $result['outcome'], 'restore_blob_memory:' ) && 0 === ( $result['loads'] ?? null );
			self::assertTrue( $read || $refused, 'Read in one request, or refused before the download: ' . $said );
		}
	}

	/**
	 * Controls of the boundary with one answer each, for an uncompressed blob and a compressed
	 * one: the limit leaves a block more than the count and the block kept free (the state
	 * quiet), or a block less than the least that opening the blob takes, its strings in PHP's
	 * free pages, at least a block (the state probed).
	 *
	 * @return iterable<string, array{string, string, string, int}>
	 */
	public static function controls(): iterable {
		foreach ( [ 'restore', 'check' ] as $job ) {
			foreach ( [
				'raw:600000' => 'an uncompressed blob',
				'ztext:2000' => 'a compressed blob',
			] as $blob => $kind ) {
				yield $job . ': ' . $kind . ', a block more than its count' => [ $job, $blob, 'quiet', MemoryBudget::BLOCK ];
				yield $job . ': ' . $kind . ', a block less than it takes at least' => [ $job, $blob, 'probed', -MemoryBudget::BLOCK ];
			}
		}
	}

	/**
	 * Beside the boundary, where the history of PHP's heap decides between two right answers, one
	 * answer each: with a block more than the count and the block kept free, a restore reads the
	 * blob in one request and a check verifies it; with a block less than the blob takes at least,
	 * the restore refuses it before the download and the check opens none. A budget that refused
	 * every blob at the boundary, or opened every one, would pass the matrix above, not these. A
	 * block less leaves less than a block, in which a check since 2026-12 does not read the pack's
	 * header either: it is counted before it is read, as a blob is (CheckRun::header_fits()), and
	 * the pack is the warning pack_header_memory, where it was pack_memory for the blob.
	 */
	#[DataProvider( 'controls' )]
	public function test_a_block_more_than_the_count_is_read_and_a_block_less_refused_before_the_download( string $job, string $blob, string $state, int $extra ): void {
		if ( ! str_starts_with( $blob, 'raw:' ) && ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$result = self::boundary( $job, [ $blob ], $state, [ 'extra' => $extra ] );
		$said   = (string) json_encode( $result );
		if ( 'check' === $job ) {
			self::assertSame( 'read', $result['outcome'], $said );
			if ( $extra > 0 ) {
				self::assertSame( [ [], 2 ], [ $result['findings'] ?? null, $result['verified'] ?? null ], 'The tree and the blob were verified: ' . $said );
				return;
			}
			self::assertSame( 1, $result['verified'] ?? null, 'The tree; the blob was not opened: ' . $said );
			self::assertStringStartsWith( 'warning:pack_header_memory: The header of the pack does not fit', ( $result['findings'] ?? [ '' ] )[0] ?? '', $said );
			return;
		}
		if ( $extra > 0 ) {
			self::assertSame( [ 'read', 1 ], [ $result['outcome'], $result['loads'] ?? null ], 'Read in one request: ' . $said );
			return;
		}
		self::assertStringStartsWith( 'restore_blob_memory:', $result['outcome'], $said );
		self::assertSame( 0, $result['loads'] ?? null, 'Refused before the download: ' . $said );
	}

	/**
	 * Groups whose plan, or a check at the pack's first blob, fits only once PHP gave back the
	 * pages that other code's strings left (the request key freed of
	 * tests/Fixtures/memory/boundary.php), so that the read's mark lies above what PHP reserves
	 * afterwards: groups of blobs that each take a block of their own, in the states full and kept,
	 * after whose fourth PHP keeps in its cache the block that the next one empties; a group of
	 * small and large blobs; and blobs that count two blocks each.
	 *
	 * @return iterable<string, array{string, list<string>, string}>
	 */
	public static function given_back(): iterable {
		foreach ( [ 'restore', 'check' ] as $job ) {
			foreach ( [ 'full', 'kept' ] as $state ) {
				yield $job . ': eight blobs of 600,000 bytes, ' . $state => [ $job, array_fill( 0, 8, 'raw:600000' ), $state ];
				yield $job . ': ten blobs of 100,000 bytes, ' . $state => [ $job, array_fill( 0, 10, 'raw:100000' ), $state ];
			}
			yield $job . ': sixteen blobs of 300,000 bytes, full' => [ $job, array_fill( 0, 16, 'raw:300000' ), 'full' ];
			yield $job . ': forty blobs of 30,000 bytes, full' => [ $job, array_fill( 0, 40, 'raw:30000' ), 'full' ];
			yield $job . ': blobs of 100,000 and 1,500,000 bytes, full' => [ $job, [ 'raw:100000', 'raw:1500000', 'raw:100000', 'raw:1500000' ], 'full' ];
			yield $job . ': four blobs of 1,000,000 bytes, full' => [ $job, array_fill( 0, 4, 'raw:1000000' ), 'full' ];
		}
	}

	/**
	 * Where the plan fits only once PHP gave back, the read's mark (MemoryBudget::mark()) is
	 * lowered to what PHP reserves afterwards (MemoryBudget::lowered()): a block that one of the
	 * group's blobs empties and PHP keeps raises the reserved memory above it again and is seen as
	 * kept (MemoryBudget::kept()), so the next blob's strings are asked about and go into it. On
	 * c69012c, whose mark stayed above, such a block was not seen: the blob after it was refused
	 * once the group had arrived (restore_blob_memory), or a check left the pack's later blobs
	 * unverified (pack_memory), in 12 of these 16 cases on PHP 8.3, 8.4 and 8.6. Now a restore
	 * reads the group in one request or refuses it before the download, and a check verifies every
	 * blob or opens none. That PHP was asked to give back is asserted in each case: for a restore
	 * at the plan, before its download; for a check at all, so a check whose giving back does not
	 * reach below the read's mark passes by opening none and does not try the kept block.
	 *
	 * @param list<string> $blobs The blobs, as kind:bytes.
	 */
	#[DataProvider( 'given_back' )]
	public function test_a_read_that_fits_only_once_php_gave_back_is_read_whole_or_refused_before_the_download( string $job, array $blobs, string $state ): void {
		$result = self::boundary( $job, $blobs, $state, [ 'freed' => 1 ] );
		$said   = (string) json_encode( $result );
		$gave   = $result['gave'] ?? [];
		self::assertNotSame( [], $gave, 'PHP was asked to give back: ' . $said );
		self::assertLessThanOrEqual( ( $result['need'] ?? 0 ) + MemoryBudget::MARGIN, $result['peak'] ?? PHP_INT_MAX, $said );
		if ( 'check' === $job ) {
			$findings = $result['findings'] ?? null;
			$all      = [] === $findings && count( $blobs ) + 1 === ( $result['verified'] ?? null );
			$none     = 1 === ( $result['verified'] ?? null ) && is_array( $findings ) && 1 === count( $findings ) && str_starts_with( $findings[0], 'warning:pack_memory: ' . count( $blobs ) . ' of the ' . count( $blobs ) . ' blobs' );
			self::assertSame( 'read', $result['outcome'], $said );
			self::assertTrue( $all || $none, 'The tree and every blob were verified, or none of the blobs was opened: ' . $said );
			return;
		}
		self::assertSame( 0, $gave[0], 'The plan gave back before the download: ' . $said );
		$read    = 'read' === $result['outcome'] && 1 === ( $result['loads'] ?? null );
		$refused = str_starts_with( $result['outcome'], 'restore_blob_memory:' ) && 0 === ( $result['loads'] ?? null );
		self::assertTrue( $read || $refused, 'Read in one request, or refused before the download: ' . $said );
	}

	/**
	 * Groups and pieces of large blobs, the MiB that other code keeps once a range has been
	 * downloaded, and for a check the piece size, the offset of the range after which other code
	 * keeps its memory, and how many blobs are not verified.
	 *
	 * @return iterable<string, array{string, list<string>, array<string, int>, int}>
	 */
	public static function taken(): iterable {
		yield 'restore: one full chunk' => [ 'restore', [ 'raw:8388608' ], [], 0 ];
		yield 'restore: three blobs of 3 MiB' => [ 'restore', [ 'raw:3145728', 'raw:3145728', 'raw:3145728' ], [], 0 ];
		yield 'check: one full chunk' => [ 'check', [ 'raw:8388608' ], [], 1 ];
		yield 'check: a piece of three blobs of 2.5 MiB' => [ 'check', [ 'raw:2621440', 'raw:2621440', 'raw:2621440' ], [], 3 ];
		yield 'check: the second piece of two of 3 MiB' => [
			'check',
			[ 'raw:3145728', 'raw:3145728', 'raw:3145728', 'raw:3145728' ],
			[
				'piece'    => 2 * 3145760,
				'taken_at' => 2 * 3145760,
			],
			2,
		];
	}

	/**
	 * Memory that other code keeps once a range has been downloaded, which the budget could not
	 * count before the download: the reader measures again before it opens each blob. A restore
	 * refuses the blob, a check verifies the pack's hash and header and reports the blobs that no
	 * longer fit as not verified; the blobs of an earlier piece were verified.
	 *
	 * @param list<string>       $blobs The blobs, as kind:bytes.
	 * @param array<string, int> $more  What else the fixture is told.
	 */
	#[DataProvider( 'taken' )]
	public function test_memory_that_other_code_takes_once_a_range_has_arrived_is_refused_and_not_run_into( string $job, array $blobs, array $more, int $unverified ): void {
		$result = self::boundary( $job, $blobs, 'taken', $more );
		if ( 'restore' === $job ) {
			self::assertSame( 'restore_blob_memory: The next blob of the restore does not fit beside the memory already in use.', $result['outcome'], (string) json_encode( $result ) );
			return;
		}
		self::assertSame( 'read', $result['outcome'], (string) json_encode( $result ) );
		$expected = 1 === count( $blobs ) ? 'The only blob' : sprintf( '%d of the %d blobs', $unverified, count( $blobs ) );
		self::assertSame( [ 'warning:pack_memory: ' . $expected ], array_map( static fn ( string $finding ): string => (string) preg_replace( '/ of the pack .*| could not .*/', '', $finding ), $result['findings'] ?? [] ) );
		self::assertSame( 1 + count( $blobs ) - $unverified, $result['verified'] ?? null, 'The tree and the blobs that fitted.' );
	}

	/**
	 * With less than a block left, 7fde8d9 could not read the pack at all and said so (the finding
	 * pack_unread). The pack now goes into the private file whatever memory is left, and its hash
	 * is verified. Its header is counted before it is read since 2026-12, as a blob is, and with
	 * less than a block left it is not read either: the pack is the warning pack_header_memory,
	 * which says that its blobs were not verified. Until then the header was read outside the
	 * budget, and the warning was pack_memory for the blob.
	 */
	public function test_a_check_with_less_than_a_block_left_verifies_the_pack_and_reports_its_blob_as_not_verified(): void {
		$result = self::boundary( 'check', [ 'raw:1048576' ], 'short' );
		self::assertSame( 'read', $result['outcome'], (string) json_encode( $result ) );
		self::assertSame( [ 'warning:pack_header_memory: The header of the pack does not fit into the memory that PHP has left and was not read, so the blobs of the pack were not verified; the pack matches its name. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.' ], $result['findings'] ?? null );
		self::assertSame( 1, $result['verified'] ?? null, 'The tree.' );
	}
}
