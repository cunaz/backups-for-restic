<?php
/**
 * Reads blobs at the boundary of the job's memory budget, for ReadMemoryTest, as a job meets it
 * on a host: after an earlier read of the same blobs in this process with room for everything,
 * PHP's memory limit, which the job's budget takes as its own (MemoryBudget::from_ini()), leaves
 * beside the memory reserved before the read exactly what the budget counts for opening the
 * blob that takes the most (MemoryBudget::blob()) and the block that it keeps free
 * (MemoryBudget::MARGIN). The budget lets that blob through by zero bytes. What happens then is
 * printed, with the most that PHP reserved beside the memory reserved before the read.
 *
 * The request names the job (a restore through BlobBatch, or a check that verifies the blobs'
 * pack), the blobs, and a state of PHP's allocator, produced before or during the read:
 *
 * - quiet: nothing more;
 * - churn: while a range is downloaded, small strings are made and let go again, as a request may
 *   do with its headers and hooks; PHP keeps their pages until it gives them back;
 * - fragmented: before the read, strings of 1 MiB fill PHP's blocks of 2 MiB so that none has
 *   room left for a string of more than 1 MiB, and each such string needs a block of its own;
 * - full: right before the read, strings of as many pages as the ciphertext of the longest blob
 *   takes fill PHP's blocks, so that none has a free run of that many pages left and every copy
 *   of a blob that size needs room in a new block;
 * - kept: right before the read, strings of 16 pages fill every run of free pages, and a block is
 *   emptied five times at the same count of blocks, after which PHP keeps the next block that is
 *   emptied in its cache, counted in its reserved memory: the block of the group's first blob,
 *   whose strings then take a new block;
 * - probed: the limit leaves only what the blob takes when PHP's free pages take its strings, at
 *   least a block, so that the budget asks PHP whether they do (MemoryBudget::blob());
 * - taken: once a range has been downloaded, other code keeps 4 MiB, or the MiB that the request
 *   names (taken), which the budget could not count before the download (the reader measures
 *   again before it opens a blob); with taken_at, the range that starts at that offset;
 * - short (a check only): when the pack is read, the limit leaves less than a block beside the
 *   block kept free.
 *
 * With freed, other code makes strings and lets them go right before the read, after the state
 * is made: as many as take the blocks of the count, whose pages PHP keeps for reuse, counted in
 * its reserved memory, until it is asked to give them back. The limit leaves the count and the
 * block kept free beside what PHP reserves once it gave them back, so that a restore's plan, or a
 * check at the pack's first blob, finds no room until PHP gave back (MemoryBudget::measure()
 * with $give_back), and the read's mark (MemoryBudget::mark()) lies above what PHP reserves
 * afterwards. The strings are of 3,000 bytes, a size that the job's own data between the limit
 * and the read do not take, so that PHP can give back every page of them: where the job's data
 * take some of their slots, PHP keeps that block, and the room after giving back is a block less.
 * The read's budget then notes, for each time PHP is asked to give back, how many data downloads
 * of the read came before (gave).
 *
 * With extra, the limit leaves that many bytes more, or fewer where it is negative: controls
 * with one answer, the blob read or refused before the download.
 *
 * Blobs are given as kind:bytes: raw (stored uncompressed, random), zraw (random in raw zstd
 * blocks, as restic stores a chunk that does not compress), ztext (text that compresses
 * about three times, zstd level 3), ztiny (no declared size and a window of 1 KiB, as restic
 * 0.20.0 writes a blob below 256 bytes), and zmix:bytes:random (that many random bytes, then
 * the letter a, zstd level 3: a frame of about the random bytes). With piece, the check
 * downloads its pack in pieces of that many bytes.
 *
 * Usage: php boundary.php <request.json>. Prints JSON: what ended the read ("read" when every
 * blob was read and matched), what the budget counted for the blob that takes the most (need),
 * the most that PHP reserved beside the memory reserved before the read (peak), the downloads of
 * data while it read (loads), with freed when PHP was asked to give back (gave), and for a check
 * the findings and the blobs verified.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

$request = json_decode( (string) file_get_contents( $argv[1] ), true, 32, JSON_THROW_ON_ERROR );
define( 'ABSPATH', $request['root'] . '/' );
require $request['root'] . '/vendor/autoload.php';

use BackupsForRestic\Backend\Backend;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Check\CheckRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\Restore\BlobBatch;
use BackupsForRestic\Engine\Restore\RestoreRun;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Tests\Support\CountingBackend;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\HookedBackend;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use BackupsForRestic\Tests\Support\ResticFrame;
use BackupsForRestic\Tests\Support\WordPressResponses;

/**
 * Passes every request on; once armed, after the range of the given pack that starts at the
 * given offset has been downloaded, other code keeps memory of the given size, as a plugin that
 * keeps the HTTP API's answers would.
 */
final class Taking implements Backend {

	/** @var list<string> */
	public static array $kept = [];

	public static bool $armed = false;

	public function __construct( private readonly Backend $inner, private readonly string $pack, private readonly int $bytes, private readonly int $at ) {
	}

	public function create(): void {
		$this->inner->create();
	}

	public function size( ObjectType $type, string $name ): ?int {
		return $this->inner->size( $type, $name );
	}

	public function load( ObjectType $type, string $name, int $offset = 0, ?int $length = null ): string {
		return $this->inner->load( $type, $name, $offset, $length );
	}

	public function load_to_file( ObjectType $type, string $name, int $offset, int $length, string $file ): void {
		$this->inner->load_to_file( $type, $name, $offset, $length, $file );
		if ( self::$armed && [] === self::$kept && ObjectType::Data === $type && $this->pack === $name && $this->at === $offset ) {
			self::$kept[] = str_repeat( 'k', $this->bytes );
		}
	}

	public function save( ObjectType $type, string $name, string $body ): void {
		$this->inner->save( $type, $name, $body );
	}

	public function delete( ObjectType $type, string $name ): void {
		$this->inner->delete( $type, $name );
	}

	public function list( ObjectType $type ): array {
		return $this->inner->list( $type );
	}

	public function list_to_file( ObjectType $type, string $file ): void {
		$this->inner->list_to_file( $type, $file );
	}
}

$result = [ 'outcome' => 'read' ];
// A fatal error ends the process with the status 255 and this line, which names where it
// happened: in the engine, or in this fixture's stand-in for other code.
register_shutdown_function(
	static function () use ( &$result ): void {
		$error = error_get_last();
		if ( null !== $error && E_ERROR === $error['type'] ) {
			$result['outcome'] = 'fatal: ' . $error['message'];
			$result['where']   = basename( $error['file'] ) . ':' . $error['line'];
			echo json_encode( $result ), "\n";
		}
	}
);

/**
 * Words of a small vocabulary, which zstd compresses about three times.
 */
function text( int $size, int $seed ): string {
	mt_srand( $seed );
	$words = [];
	for ( $i = 0; $i < 4096; ++$i ) {
		$words[] = bin2hex( random_bytes( 1 + $i % 6 ) );
	}
	$text = '';
	while ( strlen( $text ) < $size ) {
		$text .= $words[ mt_rand( 0, 4095 ) ] . ' ';
	}
	return substr( $text, 0, $size );
}

$backend    = new InMemoryBackend();
$repository = Repository::initialize( $backend, 'boundary password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
$cipher     = $repository->cipher();
$body       = '';
$header     = '';
$entries    = [];
$digests    = [];
foreach ( $request['blobs'] as $number => $blob ) {
	$parts   = explode( ':', $blob );
	$kind    = $parts[0];
	$size    = (int) $parts[1];
	$content = match ( $kind ) {
		'ztext' => text( $size, $number ),
		'zmix'  => random_bytes( (int) $parts[2] ) . str_repeat( 'a', $size - (int) $parts[2] ),
		default => random_bytes( $size ),
	};
	$frame   = match ( $kind ) {
		'raw'   => null,
		'zraw'  => ResticFrame::raw( $content ),
		'ztext', 'zmix' => (string) zstd_compress( $content, 3 ),
		'ztiny' => "\x28\xb5\x2f\xfd\x00\x00" . substr( pack( 'V', $size << 3 | 1 ), 0, 3 ) . $content,
	};
	$sealed    = $cipher->seal( $frame ?? $content );
	$id        = Id::of( $content );
	$entries[] = new PackEntry( BlobType::Data, $id, strlen( $body ), strlen( $sealed ), null === $frame ? 0 : $size );
	$header   .= ( null === $frame ? chr( 0 ) . pack( 'V', strlen( $sealed ) ) : chr( 2 ) . pack( 'VV', strlen( $sealed ), $size ) ) . $id->bytes();
	$digests[] = hash( 'sha256', $content );
	$body     .= $sealed;
	unset( $content, $frame, $sealed );
}
$header = $cipher->seal( $header );
$body  .= $header . pack( 'V', strlen( $header ) );
$pack   = Id::of( $body );
$backend->save( ObjectType::Data, $pack->hex(), $body );
$repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $pack->hex() => $entries ] ) );
// A snapshot of the blobs as a file: a check walks its tree and so loads its index before it
// reads any pack, as it does in a job.
$trees = new BlobStore( $repository, new IndexSet() );
$tree  = $trees->save( BlobType::Tree, TreeCodec::encode( [ new Node( 'file.bin', NodeType::File, 0644, '2026-01-01T00:00:00Z', size: 0, content: array_map( static fn ( PackEntry $entry ): Id => $entry->id, $entries ) ) ] ) );
$trees->flush();
$trees->write_index();
$repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-01-01T00:00:00Z', $tree, [ '/' ] ) )->to_json() );
unset( $body, $header, $trees );

$churn   = 'churn' === $request['state'];
$counted = new CountingBackend( new Taking( new WordPressResponses( $backend ), 'taken' === $request['state'] ? $pack->hex() : '', (int) ( $request['taken'] ?? 4 ) * 1048576, (int) ( $request['taken_at'] ?? 0 ) ) );
$read    = new HookedBackend(
	$counted,
	static function ( string $method, ?ObjectType $type, string $name = '' ) use ( $churn, $pack ): void {
		// After the hook the backend answers; the small strings go before it does, as a
		// request's own do before its answer is handed on.
		if ( $churn && 'load' === $method && ObjectType::Data === $type && $pack->hex() === $name ) {
			$small = [];
			for ( $i = 0; $i < 60000; ++$i ) {
				$small[] = str_repeat( 's', 60 ) . $i;
			}
		}
	}
);
$reader = Repository::open( $read, $repository->master_key(), new SystemRandom() );
unset( $repository );
mkdir( $request['work'], 0700, true );

/**
 * What opening a blob takes with its strings in new blocks, and when PHP's free pages take all of
 * them (MemoryBudget::blob() once it asked PHP).
 */
$count = static fn ( PackEntry $entry, bool $blocks ): int => ( new ReflectionMethod( MemoryBudget::class, 'blob_with' ) )->invoke( null, $entry, $blocks ? 0 : PHP_INT_MAX );

/**
 * The most that the budget lets through: what opening the blob that takes the most takes, or in
 * the state probed what it takes when PHP's free pages take its strings.
 */
$need = 'probed' === $request['state']
	? max( MemoryBudget::BLOCK, max( array_map( static fn ( PackEntry $entry ): int => $count( $entry, false ), $entries ) ) )
	: max( array_map( static fn ( PackEntry $entry ): int => $count( $entry, true ), $entries ) );

/**
 * Shapes PHP's allocator right before the read: in the state fragmented, blocks cut up by strings
 * of 1 MiB; in the state full, strings of as many pages as the ciphertext of the longest blob
 * takes, made until PHP takes a new block for one, and then as many more as that block holds.
 */
$held  = [];
$shape = static function () use ( $request, $entries, &$held ): void {
	if ( 'fragmented' === $request['state'] ) {
		for ( $grown = 0; $grown < 2; ) {
			$before = memory_get_usage( true );
			$held[] = str_repeat( 'f', 1048576 );
			$grown += memory_get_usage( true ) - $before >= 2097152 ? 1 : 0;
		}
	} elseif ( 'full' === $request['state'] ) {
		$pages  = intdiv( MemoryBudget::string_size( max( array_map( static fn ( PackEntry $entry ): int => $entry->length, $entries ) ) - Cipher::OVERHEAD ) + 4095, 4096 );
		$pages  = min( 511, $pages );
		$before = memory_get_usage( true );
		while ( memory_get_usage( true ) === $before ) {
			$held[] = str_repeat( 'f', $pages * 4096 - 32 );
		}
		for ( $i = 1; $i < intdiv( 511, $pages ); ++$i ) {
			$held[] = str_repeat( 'f', $pages * 4096 - 32 );
		}
	} elseif ( 'kept' === $request['state'] ) {
		$before = memory_get_usage( true );
		while ( memory_get_usage( true ) === $before ) {
			$held[] = str_repeat( 'f', 16 * 4096 - 32 );
		}
		// The rest of the block that the last string took.
		$held[] = str_repeat( 'f', 495 * 4096 - 32 );
		for ( $i = 0; $i < 5; ++$i ) {
			$block = str_repeat( 'k', 500 * 4096 - 32 );
			unset( $block );
		}
	}
};

/**
 * With freed, the slots of other code's strings, made before the state is, so that their own
 * memory does not change among the strings.
 *
 * @var list<string> $slots
 */
$slots = empty( $request['freed'] ) ? [] : array_fill( 0, 8192, '' );

/**
 * With freed, other code's strings of 3,000 bytes: made until PHP has reserved a block more than
 * the count; the last one let go and that block given back, so that the count's blocks are full
 * of these strings and the job's own data find no free pages in them; then the others let go.
 */
$freed = static function () use ( $need, &$slots ): void {
	$before = memory_get_usage( true );
	for ( $slot = 0; memory_get_usage( true ) - $before <= $need; ++$slot ) {
		$slots[ $slot ] = str_repeat( 'g', 3000 );
	}
	$slots[ $slot - 1 ] = '';
	gc_mem_caches();
	for ( $slot = 0; $slot < count( $slots ); ++$slot ) {
		$slots[ $slot ] = '';
	}
};

/**
 * For each time the read's budget asks PHP to give back, the data downloads of the read before.
 *
 * @var list<int> $gave
 */
$gave = [];

/**
 * Sets PHP's limit, and the job's budget from it, to leave exactly what the budget lets through
 * and the block it keeps free beside the memory reserved now; with freed, beside the memory that
 * PHP reserves once it gave back what other code's strings left.
 *
 * @return int The memory reserved before the read.
 */
$tighten = static function ( Repository $repository ) use ( $need, $request, $shape, $freed, $counted, &$gave ): int {
	gc_mem_caches();
	$shape();
	if ( ! empty( $request['freed'] ) ) {
		$freed();
		gc_mem_caches();
	}
	$reserved = memory_get_usage( true );
	$limit    = $reserved + ( 'short' === $request['state'] ? MemoryBudget::BLOCK - 1 : $need ) + MemoryBudget::MARGIN + (int) ( $request['extra'] ?? 0 );
	$budget   = MemoryBudget::from_ini( (string) $limit );
	if ( ! empty( $request['freed'] ) ) {
		// Made again after PHP gave back: PHP keeps their pages until the read asks it to give back.
		$freed();
		$loads  = $counted->loads['data'] ?? 0;
		$budget = new MemoryBudget(
			$limit,
			static function () use ( $counted, $loads, &$gave ): void {
				$gave[] = ( $counted->loads['data'] ?? 0 ) - $loads;
				gc_mem_caches();
			}
		);
	}
	// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The budget reads PHP's own limit; this process sets it as a host would.
	ini_set( 'memory_limit', (string) $limit );
	$repository->limit_memory( $budget );
	memory_reset_peak_usage();
	return $reserved;
};

$result['need'] = $need;
try {
	if ( 'restore' === $request['job'] ) {
		$index = new IndexSet();
		$index->add_pack( $pack, $entries );
		$content = array_map( static fn ( PackEntry $entry ): Id => $entry->id, $entries );
		$file    = new RangeFile( $request['work'] . '/' . RestoreRun::RANGE_FILE );
		$written = [];
		$next    = 0;
		$writer  = static function ( int $number, string $plain ) use ( &$written, &$next, $digests ): void {
			$written[ $number ] = hash( 'sha256', $plain ) === $digests[ $number ];
			$next               = $number + 1;
		};
		// Reads the file's blobs group by group, as RestoreRun does from the next blob not written.
		$restore = static function () use ( $reader, $index, $content, $writer, $file, &$next ): void {
			for ( $next = 0; $next < count( $content ); ) {
				BlobBatch::read( $reader, $index, $content, $next, $writer, $file );
			}
		};
		// The earlier read, with room for everything, as a job that reached this point has read.
		$reader->limit_memory( new MemoryBudget( 1 << 30 ) );
		$restore();
		$written       = [];
		$loads         = $counted->loads['data'] ?? 0;
		Taking::$armed = true;
		$reserved      = $tighten( $reader );
		try {
			$restore();
		} finally {
			$result['peak']  = memory_get_peak_usage( true ) - $reserved;
			$result['loads'] = ( $counted->loads['data'] ?? 0 ) - $loads;
			$file->remove();
		}
		if ( count( $written ) !== count( $entries ) ) {
			$result['outcome'] = 'read ' . count( $written ) . ' blobs';
		} elseif ( in_array( false, $written, true ) ) {
			$result['outcome'] = 'different bytes';
		}
	} else {
		$checker  = null;
		$reserved = 0;
		$loads    = 0;
		$within   = false;
		// Ends the measure of the pack once the check has read it: the other packs, which it reads
		// in an order of its own, are read with the limit of before.
		$measured = static function () use ( &$checker, &$within, &$reserved, &$loads, &$result, $counted ): void {
			$result['peak']  = memory_get_peak_usage( true ) - $reserved;
			$result['loads'] = ( $counted->loads['data'] ?? 0 ) - $loads;
			$within          = false;
			// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The other packs are read with the limit of before.
			ini_set( 'memory_limit', '512M' );
			$checker?->limit_memory( new MemoryBudget( 1 << 30 ) );
		};
		$sized = new HookedBackend(
			$read,
			static function ( string $method, ?ObjectType $type, string $name = '' ) use ( $pack, $tighten, $measured, &$checker, &$reserved, &$loads, &$within, $counted ): void {
				if ( 'size' !== $method || ObjectType::Data !== $type || null === $checker || ! Taking::$armed ) {
					return;
				}
				if ( $within ) {
					$measured();
				}
				if ( $pack->hex() === $name ) {
					// Right before the check reads the pack, as a job that reached it would be.
					$loads    = $counted->loads['data'] ?? 0;
					$reserved = $tighten( $checker );
					$within   = true;
				}
			}
		);
		$checker = Repository::open( $sized, $reader->master_key(), new SystemRandom() );
		foreach ( [ 'earlier', 'boundary' ] as $round ) {
			// The earlier check has room for everything, as a job that reached this point has read.
			Taking::$armed = 'boundary' === $round;
			$checker->limit_memory( new MemoryBudget( 1 << 30 ) );
			$run = CheckRun::start( $checker, $request['work'] . '/' . $round, new Identity( 'example.com' ), new FrozenClock(), new SystemRandom(), 100, null, (int) ( $request['piece'] ?? CheckRun::READ_PIECE ) );
			while ( ! $run->advance( INF ) ) {
				if ( $within && 'read' !== $run->progress()['phase'] ) {
					$measured();
				}
			}
			if ( $within ) {
				$measured();
			}
		}
		$result['findings'] = array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'] . ': ' . $finding['message'], $run->result()['findings'] );
		$result['verified'] = $run->result()['stats']['blobs_verified'] ?? 0;
	}
} catch ( PluginException $error ) {
	$result['outcome'] = JobError::from_throwable( $error )->code . ': ' . $error->getMessage();
}
if ( ! empty( $request['freed'] ) ) {
	$result['gave'] = $gave;
}
echo json_encode( $result ), "\n";
