<?php
/**
 * Repository check.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine\Check;

use BackupsForRestic\Backend\ListingFile;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\RandomSource;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\Locking;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Restore\BlobBatch;
use BackupsForRestic\Engine\Prune\PackTable;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Exception\RepositoryChanged;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Chunker\RabinChunker;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Support\Clock;
use BackupsForRestic\Support\Decoded;
use BackupsForRestic\Support\Throttle;
use BackupsForRestic\Support\WorkFile;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a repository the way `restic check --read-data-subset` does, in resumable ticks
 * (ADR 0022):
 *
 * 1. index: every index file decrypts and parses; each pack gets its expected size.
 * 2. packs, parse_packs, compare_packs, unindexed_packs: the listing streams to disk;
 *    bounded batches compare every indexed pack's presence and size and find unindexed ones.
 * 3. trees: every snapshot decrypts, and every tree and data blob its trees reference is
 *    indexed; every tree decrypts and parses.
 * 4. read: a random sample of packs is downloaded and verified completely: the file name is
 *    the hash of the content, the header and the index's entries for the pack are the same set,
 *    compared from both sides (digest()), and every blob decrypts to the
 *    content its ID names. A pack is downloaded in pieces of READ_PIECE bytes (a blob is never
 *    split) into a private file, and its hash and its blobs are read from there, so memory
 *    stays bounded by the largest blob, not by the piece or the pack. Memory that is short keeps
 *    the header from being read and a blob from being opened, never the pack from being read: its
 *    hash is always checked, and its header against the index where it is read (verify_pack()).
 *    What memory kept from being verified is counted apart from the other warnings (result()):
 *    the packs of the warnings pack_memory and pack_header_memory, and the blobs not opened.
 *
 * Damage becomes a finding and the check goes on; nothing is ever repaired. Errors are what
 * restic check reports as errors; warnings are its hints, such as packs that no index lists.
 * Transport errors end the tick, and the job retries. The check holds a shared lock, so
 * backups may run meanwhile, as with restic.
 *
 * A check that was paused for longer than its lock lasts takes the lock again and looks
 * whether the index files and snapshots it listed are all still there. If one is gone,
 * another client pruned or forgot in the meantime, and what the check had found may describe
 * a repository that no longer exists: it starts over, at most MAX_RESTARTS times (ADR 0030).
 * It looks once more before it ends, so that a lock lost in the last call is noticed too.
 * As in a backup, the lock comes before the index in every call, and start() only writes the
 * checkpoint with the run's number.
 */
final class CheckRun {

	public const int STATE_VERSION = 3;

	/** How often the check starts over because the repository changed while its lock did not hold. */
	public const int MAX_RESTARTS = 3;

	/** How often a run downloads the pack listing again because the stored answer was invalid. */
	public const int MAX_LISTING_RETRIES = 3;

	/** The phases in their order. */
	private const array PHASES = [ 'index', 'packs', 'parse_packs', 'compare_packs', 'unindexed_packs', 'list_snapshots', 'snapshots', 'trees', 'read', 'done' ];

	/** At most this many findings are kept with details, errors rather than warnings; all are counted. */
	public const int MAX_FINDINGS = 50;

	/** Bytes of a pack header entry without and with an uncompressed length. */
	private const int ENTRY_SIZE            = 37;
	private const int COMPRESSED_ENTRY_SIZE = 41;

	/**
	 * Bytes downloaded from a pack in one request by default; a piece holds whole blobs, so one
	 * large blob may exceed it.
	 */
	public const int READ_PIECE = 8388608;

	/**
	 * The private file in the working directory into which a piece of a pack is downloaded
	 * (Engine\RangeFile); it holds sealed bytes only and is removed when the pack is read.
	 */
	public const string RANGE_FILE = 'pack-range';

	/**
	 * Requests that may end while reading the same pack before the check reports the pack as
	 * unverified and goes on. A request that hits the host's time limit cannot record anything,
	 * so only a marker written before the read tells the next request what happened.
	 */
	public const int READ_ATTEMPTS = 3;

	/**
	 * What the finding pack_memory says of one blob not verified, with the blobs in the header,
	 * of several, and of the only blob of a pack.
	 */
	private const array PACK_MEMORY = [
		'one'  => '1 of the %2$d blobs of the pack could not be opened in the memory that PHP has left and was not verified; the pack matches its name, and its header matches the index. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.',
		'more' => '%1$d of the %2$d blobs of the pack could not be opened in the memory that PHP has left and were not verified; the pack matches its name, and its header matches the index. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify them.',
		'only' => 'The only blob of the pack could not be opened in the memory that PHP has left and was not verified; the pack matches its name, and its header matches the index. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.',
	];

	/**
	 * The statistic of the blobs of sampled packs that memory kept from being opened: those that
	 * pack_memory names, and for pack_header_memory those that the index lists for the pack.
	 */
	private const string BLOBS_UNVERIFIED = 'blobs_unverified_memory';

	/**
	 * The statistic of the packs whose blobs BLOBS_UNVERIFIED counts. A check begun by a version
	 * that did not count them has fewer of these than memory warnings, and its blobs are not known.
	 */
	private const string BLOBS_COUNTED = 'packs_blobs_counted_memory';

	/**
	 * What the finding pack_header_memory says: the pack matches its name, its header was not read.
	 */
	private const string HEADER_MEMORY = 'The header of the pack does not fit into the memory that PHP has left and was not read, so the blobs of the pack were not verified; the pack matches its name. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.';

	/**
	 * What the check holds for each entry of a pack's header while it reads the pack, at most: the
	 * entry in the header's list, its status, and its place among the blobs not opened and among
	 * those that failed. Measured on PHP 8.3.37, 8.4.28, 8.5.13 and 8.6.0 with headers of 100,000
	 * and 400,000 entries: 332 bytes in use, and at most as many reserved, for the entry, its status
	 * and its place among the blobs not opened, the same on each version; a place among the failed
	 * blobs takes 16 bytes more, the message being a string the code holds anyway.
	 */
	private const int ENTRY_MEMORY = 352;

	/** The digests of a pack's entries are sums modulo 2^56 (digest()). */
	private const int DIGEST_MASK = 0xFFFFFFFFFFFFFF;

	/** Within a call, the checkpoint is written again once it is this many seconds old. */
	private const int CHECKPOINT_SECONDS = 5;

	/**
	 * Unix time of the last checkpoint written by this object.
	 *
	 * @var int
	 */
	private int $persisted_at;

	/**
	 * Lock handling.
	 *
	 * @var Locking
	 */
	private Locking $locking;

	/**
	 * The index, loaded when a phase first needs it and never before the lock holds.
	 *
	 * @var IndexSet|null
	 */
	private ?IndexSet $index = null;

	/**
	 * Pauses for the gentle CPU mode during the current call, if any.
	 *
	 * @var Throttle|null
	 */
	private ?Throttle $throttle = null;

	/**
	 * Checkpoint fields; see persist() for the shape.
	 *
	 * @var array{pid: int, lock: string, locked_at: int, begun: bool, restarts: int, listing_retries: int, phase: string, position: int, percent: int, piece: int, seed: string, index_files: list<string>, packs: array<string, array{int, int, int}>, missing: array<string, true>, snapshot_names: list<string>, roots: array<string, true>, frontier: list<string>, seen: array<string, true>, sample: list<string>, findings: list<array{severity: string, code: string, object: string, message: string}>, counts: array<string, int>, stats: array<string, int>}
	 */
	private array $state;

	/**
	 * Creates the run from a state.
	 *
	 * @param Repository           $repository Repository.
	 * @param IndexCache|null      $cache      Local index cache; the index files are read from the server without one.
	 * @param string               $work_dir   Directory for the checkpoint.
	 * @param Identity             $identity   Written into lock files.
	 * @param Clock                $clock      Time source.
	 * @param array<string, mixed> $fields     Decoded checkpoint.
	 */
	private function __construct(
		private readonly Repository $repository,
		private readonly ?IndexCache $cache,
		private readonly string $work_dir,
		Identity $identity,
		private readonly Clock $clock,
		array $fields
	) {
		$packs = [];
		foreach ( is_array( $fields['packs'] ?? null ) ? $fields['packs'] : [] as $pack => $values ) {
			$values = is_array( $values ) ? array_values( $values ) : [];
			// A checkpoint of a check begun before the digests (2026-12) has none: -1, unknown.
			$packs[ (string) $pack ] = [ Decoded::int( $values[0] ?? null ), Decoded::count( $values[1] ?? null ), Decoded::int( $values[2] ?? null, -1 ) ];
		}
		$findings = [];
		foreach ( Decoded::arrays( $fields['findings'] ?? [] ) as $finding ) {
			$findings[] = [
				'severity' => Decoded::string( $finding['severity'] ?? null ),
				'code'     => Decoded::string( $finding['code'] ?? null ),
				'object'   => Decoded::string( $finding['object'] ?? null ),
				'message'  => Decoded::string( $finding['message'] ?? null ),
			];
		}
		$this->state = [
			'pid'             => Decoded::int( $fields['pid'] ?? null, random_int( 100000, 2147483647 ) ),
			'lock'            => Decoded::string( $fields['lock'] ?? null ),
			'locked_at'       => Decoded::int( $fields['locked_at'] ?? null ),
			'begun'           => true === ( $fields['begun'] ?? null ),
			'restarts'        => Decoded::count( $fields['restarts'] ?? null ),
			'listing_retries' => Decoded::count( $fields['listing_retries'] ?? null ),
			'phase'           => Decoded::string( $fields['phase'] ?? null, 'index' ),
			'position'        => Decoded::count( $fields['position'] ?? null ),
			'percent'         => Decoded::count( $fields['percent'] ?? null ),
			'piece'           => max( 1, Decoded::int( $fields['piece'] ?? null, self::READ_PIECE ) ),
			'seed'            => Decoded::string( $fields['seed'] ?? null ),
			'index_files'     => Decoded::strings( $fields['index_files'] ?? [] ),
			'packs'           => $packs,
			'missing'         => array_fill_keys( Decoded::strings( $fields['missing'] ?? [] ), true ),
			'snapshot_names'  => Decoded::strings( $fields['snapshot_names'] ?? [] ),
			'roots'           => array_fill_keys( Decoded::strings( $fields['roots'] ?? [] ), true ),
			'frontier'        => Decoded::strings( $fields['frontier'] ?? [] ),
			'seen'            => array_fill_keys( Decoded::strings( $fields['seen'] ?? [] ), true ),
			'sample'          => Decoded::strings( $fields['sample'] ?? [] ),
			'findings'        => $findings,
			'counts'          => self::int_map( $fields['counts'] ?? [] ),
			'stats'           => self::int_map( $fields['stats'] ?? [] ),
		];
		if ( ! in_array( $this->state['phase'], self::PHASES, true ) ) {
			FormatException::raise( 'The check checkpoint names an unknown phase.', [ 'phase' => $this->state['phase'] ] );
		}
		$this->locking      = new Locking( $repository, $identity, $clock, $this->state['pid'] );
		$this->persisted_at = $clock->now()[0];
	}

	/**
	 * Starts a check: writes the checkpoint with the run's number. Nothing is sent to the
	 * server yet; the first advance() takes the shared lock and lists the index files.
	 *
	 * @param Repository      $repository              Repository.
	 * @param string          $work_dir                Empty directory for the checkpoint.
	 * @param Identity        $identity                Written into lock files.
	 * @param Clock           $clock                   Time source.
	 * @param RandomSource    $random                  Chooses the packs to read.
	 * @param int             $read_data_subset_percent Share of packs to download and verify, 0 to 100.
	 * @param IndexCache|null $cache                   Local index cache; the index files are read from the server without one.
	 * @param int             $read_piece              Bytes to read from a pack at once (blobs are never split).
	 * @return self Run.
	 * @throws InvalidArgument If the directory already holds a check, the share is out of range or the piece is empty.
	 */
	public static function start( Repository $repository, string $work_dir, Identity $identity, Clock $clock, RandomSource $random, int $read_data_subset_percent, ?IndexCache $cache = null, int $read_piece = self::READ_PIECE ): self {
		if ( $read_data_subset_percent < 0 || $read_data_subset_percent > 100 ) {
			InvalidArgument::raise( 'The share of packs to read must be between 0 and 100.' );
		}
		if ( $read_piece < 1 ) {
			InvalidArgument::raise( 'The pieces to read must hold at least one byte.' );
		}
		if ( ! is_dir( $work_dir ) && ! mkdir( $work_dir, 0700, true ) && ! is_dir( $work_dir ) ) {
			InvalidArgument::raise( 'The working directory cannot be created.' );
		}
		if ( is_file( $work_dir . '/state.json' ) ) {
			InvalidArgument::raise( 'The working directory already holds a check.' );
		}
		$run = new self(
			$repository,
			$cache,
			$work_dir,
			$identity,
			$clock,
			[
				'percent' => $read_data_subset_percent,
				'seed'    => bin2hex( $random->bytes( 16 ) ),
				'piece'   => $read_piece,
			]
		);
		$run->persist();
		return $run;
	}

	/**
	 * Continues a check from its checkpoint. Nothing is sent to the server here either.
	 *
	 * @param Repository      $repository Repository.
	 * @param string          $work_dir   Directory with the checkpoint.
	 * @param Identity        $identity   Written into lock files.
	 * @param Clock           $clock      Time source.
	 * @param IndexCache|null $cache      Local index cache; the index files are read from the server without one.
	 * @return self Run.
	 * @throws FormatException If the checkpoint is unusable.
	 */
	public static function resume( Repository $repository, string $work_dir, Identity $identity, Clock $clock, ?IndexCache $cache = null ): self {
		$json  = is_file( $work_dir . '/state.json' ) ? file_get_contents( $work_dir . '/state.json' ) : false;
		$state = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $state ) || self::STATE_VERSION !== ( $state['version'] ?? null ) ) {
			FormatException::raise( 'The check checkpoint is missing or from another version.' );
		}
		$fields = [];
		foreach ( $state as $key => $value ) {
			$fields[ (string) $key ] = $value;
		}
		return new self( $repository, $cache, $work_dir, $identity, $clock, $fields );
	}

	/**
	 * Works until the check is finished or the deadline has passed. Each call does at least one
	 * unit of work, so a slow host still makes progress.
	 *
	 * @param float         $deadline Unix time (microtime(true)) at which to stop.
	 * @param Throttle|null $throttle Pauses for the gentle CPU mode, if any.
	 * @return bool True when finished and the lock is released.
	 * @throws RepositoryChanged If the repository changed during pauses more often than
	 *                           MAX_RESTARTS allows; nothing the check found so far is reported.
	 */
	public function advance( float $deadline, ?Throttle $throttle = null ): bool {
		if ( 'done' === $this->state['phase'] ) {
			return true;
		}
		$this->throttle = $throttle;
		$this->keep_lock();
		if ( ! $this->state['begun'] ) {
			$this->begin();
		}
		do {
			$phase = $this->state['phase'];
			$this->step();
			if ( 'done' !== $this->state['phase'] && ( $phase !== $this->state['phase'] || $this->clock->now()[0] - $this->persisted_at >= self::CHECKPOINT_SECONDS ) ) {
				// A call that fails or is killed later keeps what it has checked up to here.
				// Only finished units are recorded: a unit that fails ends the call before this.
				$this->persist();
			}
			$throttle?->pause();
			// A long call, such as one without a deadline, must not outlive its lock.
			if ( 'done' !== $this->state['phase'] && $this->locking->due( $this->state['locked_at'] ) ) {
				$this->keep_lock();
			}
		} while ( 'done' !== $this->state['phase'] && microtime( true ) < $deadline );
		$this->persist();
		return 'done' === $this->state['phase'];
	}

	/**
	 * Releases the lock and deletes the checkpoint of an abandoned check.
	 */
	public function abort(): void {
		if ( 'done' !== $this->state['phase'] ) {
			// Also without a recorded lock: a request that ended between writing a lock and
			// recording it left one that only the run's number identifies.
			$this->locking->release( '' === $this->state['lock'] ? null : Id::from_hex( $this->state['lock'] ) );
			$this->state['lock'] = '';
		}
		Files::remove_tree( $this->work_dir );
	}

	/**
	 * Progress for the dashboard.
	 *
	 * @return array{phase: string, index_files: int, packs: int, trees: int, pending_trees: int, packs_to_read: int, packs_read: int, errors: int, warnings: int} Progress.
	 */
	public function progress(): array {
		return [
			'phase'         => $this->state['phase'],
			'index_files'   => count( $this->state['index_files'] ),
			'packs'         => count( $this->state['packs'] ),
			'trees'         => count( $this->state['seen'] ),
			'pending_trees' => count( $this->state['frontier'] ),
			'packs_to_read' => count( $this->state['sample'] ),
			'packs_read'    => $this->state['stats']['packs_read'] ?? 0,
			'errors'        => $this->total( 'error' ),
			'warnings'      => $this->total( 'warning' ),
		];
	}

	/**
	 * Outcome once finished. Its statistics always hold what memory kept from being verified,
	 * apart from the other warnings (ADR 0022): packs_unverified_memory, the sampled packs of the
	 * warnings pack_memory and pack_header_memory, counted from those findings, which a checkpoint
	 * of an older version holds too; and blobs_unverified_memory, the blobs of those packs that
	 * were not opened, where they are known: not for a check that an older version began and that
	 * met such a pack before it was resumed.
	 *
	 * @return array{errors: int, warnings: int, counts: array<string, int>, findings: list<array{severity: string, code: string, object: string, message: string}>, stats: array<string, int>, restarts: int} Result.
	 */
	public function result(): array {
		$counts = $this->state['counts'];
		$stats  = $this->state['stats'];
		$packs  = ( $counts['warning:pack_memory'] ?? 0 ) + ( $counts['warning:pack_header_memory'] ?? 0 );
		$blobs  = ( $stats[ self::BLOBS_COUNTED ] ?? 0 ) === $packs ? [ self::BLOBS_UNVERIFIED => $stats[ self::BLOBS_UNVERIFIED ] ?? 0 ] : [];
		unset( $stats[ self::BLOBS_UNVERIFIED ], $stats[ self::BLOBS_COUNTED ] );
		return [
			'errors'   => $this->total( 'error' ),
			'warnings' => $this->total( 'warning' ),
			'counts'   => $counts,
			'findings' => $this->state['findings'],
			'stats'    => [ 'packs_unverified_memory' => $packs ] + $blobs + $stats,
			'restarts' => $this->state['restarts'],
		];
	}

	/**
	 * Takes the shared lock, or refreshes it when due. A lock that is gone, or older than
	 * other clients are sure to honour, is taken again; if an index file or a snapshot the
	 * check listed is gone by then, the check starts over.
	 *
	 * @throws RepositoryChanged If the check already started over MAX_RESTARTS times.
	 */
	private function keep_lock(): void {
		$lock = $this->state['lock'];
		if ( '' !== $lock && ! $this->locking->lapsed( $this->state['locked_at'] ) && null !== $this->repository->backend()->size( ObjectType::Locks, $lock ) ) {
			if ( $this->locking->due( $this->state['locked_at'] ) ) {
				$this->state['lock']      = $this->locking->refresh( Id::from_hex( $lock ), false )->hex();
				$this->state['locked_at'] = $this->clock->now()[0];
			}
			return;
		}
		if ( ! $this->state['begun'] ) {
			$this->locking->remove_own_stale();
		}
		$fresh = $this->locking->acquire( false )->hex();
		$taken = $this->clock->now()[0];
		if ( $this->state['begun'] && ( [] !== $this->repository->missing( ObjectType::Index, $this->state['index_files'] ) || [] !== $this->repository->missing( ObjectType::Snapshots, $this->state['snapshot_names'] ) ) ) {
			if ( $this->state['restarts'] >= self::MAX_RESTARTS ) {
				RepositoryChanged::raise( 'Other clients changed the repository again and again while the check ran; the check gave up.', [ 'restarts' => $this->state['restarts'] ] );
			}
			++$this->state['restarts'];
			$this->begin();
		}
		// Recorded only now. A checkpoint that names a lock says that the check looked at what
		// it had listed when that lock was taken. A request that ends before this point leaves
		// the old lock in the checkpoint: the next request takes the lock again and looks
		// again, and the lock written here is a leftover of the run, which taking the lock
		// removes.
		$this->state['lock']      = $fresh;
		$this->state['locked_at'] = $taken;
		$this->persist();
	}

	/**
	 * Lists the index files and puts the check at its beginning; whatever an earlier attempt
	 * found is dropped.
	 */
	private function begin(): void {
		$this->index                   = null;
		$this->state['index_files']    = $this->repository->names( ObjectType::Index );
		$this->state['phase']          = 'index';
		$this->state['position']       = 0;
		$this->state['packs']          = [];
		$this->state['missing']        = [];
		$this->state['snapshot_names'] = [];
		$this->state['roots']          = [];
		$this->state['frontier']       = [];
		$this->state['seen']           = [];
		$this->state['sample']         = [];
		$this->state['findings']       = [];
		$this->state['counts']         = [];
		$this->state['stats']          = [];
		$this->state['begun']          = true;
		$marker                        = $this->work_dir . '/reading.json';
		if ( is_file( $marker ) ) {
			unlink( $marker );
		}
	}

	/**
	 * Does one unit of work of the current phase.
	 */
	private function step(): void {
		match ( $this->state['phase'] ) {
			'index'     => $this->check_index_file(),
			'packs'     => $this->check_packs(),
			'parse_packs' => $this->parse_packs(),
			'compare_packs' => $this->compare_packs(),
			'unindexed_packs' => $this->unindexed_packs(),
			'list_snapshots' => $this->list_snapshots(),
			'snapshots' => $this->check_snapshot(),
			'trees'     => $this->check_tree(),
			'read'      => $this->read_pack(),
			default     => $this->finish(),
		};
	}

	/**
	 * Reads one index file and records the expected size and blob count of its packs.
	 *
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If the file cannot be decoded in the memory left, which is no damage.
	 */
	private function check_index_file(): void {
		$name = $this->state['index_files'][ $this->state['position'] ] ?? null;
		if ( null === $name ) {
			$this->state['phase']    = 'packs';
			$this->state['position'] = 0;
			return;
		}
		try {
			$packs = $this->pack_sizes( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ) );
		} catch ( NotFound ) {
			$this->find( 'error', 'index_unreadable', $name, 'The index file disappeared from the server.' );
			$packs = [];
		} catch ( BackendException | UnsupportedRepository | IndexTooLarge | InsufficientDecodingMemory $exception ) {
			throw $exception;
		} catch ( PluginException $exception ) {
			$this->find( 'error', 'index_unreadable', $name, $exception->getMessage() );
			$packs = [];
		}
		foreach ( $packs as $pack => $size ) {
			if ( isset( $this->state['packs'][ $pack ] ) ) {
				$this->find( 'warning', 'pack_in_several_indexes', $pack, 'The pack is listed in more than one index file.' );
				continue;
			}
			$this->state['packs'][ $pack ] = $size;
		}
		++$this->state['position'];
		$this->count( 'index_files' );
	}

	/**
	 * Collects only pack sizes, counts and digests of their entries (digest()), not decoded blobs. A
	 * pack listed twice in one file has the combined entries of both occurrences. An invalid later
	 * entry discards the entire file, including its otherwise readable packs.
	 *
	 * @param string $json Index JSON.
	 * @return array<string, array{int, int, int}> Expected size, blob count and digest of the entries by pack ID.
	 */
	private function pack_sizes( string $json ): array {
		$packs = [];
		foreach ( IndexFile::packs( $json ) as $pack => $entries ) {
			$packs[ $pack ] ??= [ 4 + Cipher::OVERHEAD, 0, 0 ];
			foreach ( $entries as $entry ) {
				$packs[ $pack ][0] += $entry->length + ( $entry->uncompressed_length > 0 ? self::COMPRESSED_ENTRY_SIZE : self::ENTRY_SIZE );
				$packs[ $pack ][2]  = self::digest( $packs[ $pack ][2], $entry );
			}
			$packs[ $pack ][1] += count( $entries );
		}
		return $packs;
	}

	/**
	 * Adds an entry to a digest of a pack's entries: the sum modulo 2^56 of the first seven bytes of
	 * the SHA-256 of each entry's type, ID, offset, stored and content length, read as a
	 * little-endian number. The sum does not
	 * depend on the order of the entries, and counts an entry as often as it is listed, so that a
	 * pack's header and the index's entries for the pack are the same set where their digests are
	 * equal; the index is walked once, and the check keeps a number for each pack.
	 *
	 * @param int       $digest The digest so far.
	 * @param PackEntry $entry  An entry of the index or of the pack's header.
	 * @return int The digest with the entry.
	 */
	private static function digest( int $digest, PackEntry $entry ): int {
		$hash = hash( 'sha256', ( BlobType::Tree === $entry->type ? "\x01" : "\x00" ) . $entry->id->bytes() . pack( 'VVV', $entry->offset, $entry->length, $entry->uncompressed_length ), true );
		return ( $digest + Bytes::read_uint32_le( $hash ) + ( ( Bytes::read_uint32_le( $hash, 4 ) & 0xFFFFFF ) << 32 ) ) & self::DIGEST_MASK;
	}

	/**
	 * Downloads the pack listing and prepares its disk table. This phase is checkpointed
	 * before either working file changes, so a killed download restarts with fresh cursors.
	 *
	 * @throws BackendException If the server cannot be reached.
	 */
	private function check_packs(): void {
		$this->repository->backend()->list_to_file( ObjectType::Data, $this->work_dir . '/packs.json' );
		$file  = new WorkFile( $this->work_dir . '/packs.json' );
		$bytes = $file->size();
		$file->close();
		PackTable::create( $this->work_dir . '/packs.table', $bytes );
		$this->state['position'] = 0;
		$this->state['phase']    = 'parse_packs';
	}

	/**
	 * Validates bounded batches, preserving the last occurrence of duplicate pack IDs. A stored
	 * answer that is not a listing fails at the same offset in every later call, so the
	 * checkpoint goes back to the download before the error ends this one.
	 *
	 * The caller counts only failures that follow each other, and a download that ends its
	 * call normally lies between two of these. The run therefore counts the listings it
	 * discarded itself. After MAX_LISTING_RETRIES the checkpoint stays at the failing batch:
	 * every later call fails there at once, and the caller gives up.
	 *
	 * @throws BackendException If the stored listing is invalid; the next call downloads it
	 *                          again, unless the server already answered so too often.
	 */
	private function parse_packs(): void {
		try {
			$batch = ListingFile::batch( $this->work_dir . '/packs.json', $this->state['position'] );
		} catch ( BackendException $exception ) {
			if ( $this->state['listing_retries'] < self::MAX_LISTING_RETRIES ) {
				++$this->state['listing_retries'];
				$this->state['phase']    = 'packs';
				$this->state['position'] = 0;
			}
			$this->persist();
			throw $exception;
		}
		$table = new PackTable( $this->work_dir . '/packs.table' );
		try {
			foreach ( $batch['entries'] as [ $name, $size ] ) {
				$table->put( $name, $size );
			}
		} finally {
			$table->close();
		}
		$this->state['position'] = $batch['done'] ? 0 : $batch['offset'];
		if ( $batch['done'] ) {
			$this->state['phase']           = 'compare_packs';
			$this->state['listing_retries'] = 0;
		}
	}

	/** Compares a bounded number of indexed packs with the fully validated table. */
	private function compare_packs(): void {
		$packs  = array_slice( $this->state['packs'], $this->state['position'], 256, true );
		$table  = new PackTable( $this->work_dir . '/packs.table' );
		$listed = [];
		try {
			foreach ( $packs as $pack => $values ) {
				$listed[ $pack ] = $table->size( $pack );
			}
		} finally {
			$table->close();
		}
		foreach ( $packs as $pack => [ $size ] ) {
			if ( null === $listed[ $pack ] ) {
				$this->state['missing'][ $pack ] = true;
				$this->find( 'error', 'pack_missing', $pack, 'An indexed pack is missing on the server.' );
			} elseif ( -1 !== $listed[ $pack ] && $listed[ $pack ] !== $size ) {
				$this->find( 'error', 'pack_size', $pack, sprintf( 'The pack has %d bytes; the index describes %d.', $listed[ $pack ], $size ) );
			}
		}
		$this->state['position'] += count( $packs );
		if ( $this->state['position'] >= count( $this->state['packs'] ) ) {
			$this->state['phase']    = 'unindexed_packs';
			$this->state['position'] = 0;
		}
	}

	/** Finds unindexed packs once per unique server entry, without retaining their IDs. */
	private function unindexed_packs(): void {
		$table = new PackTable( $this->work_dir . '/packs.table' );
		try {
			$batch = $table->batch( $this->state['position'] );
		} finally {
			$table->close();
		}
		foreach ( $batch['entries'] as $entry ) {
			$pack = $entry['name'];
			if ( ! isset( $this->state['packs'][ $pack ] ) ) {
				$this->find( 'warning', 'pack_unindexed', $pack, 'No index file lists the pack; restic prune removes it.' );
			}
		}
		$this->state['position'] = $batch['position'];
		if ( $batch['done'] ) {
			$this->state['phase']    = 'list_snapshots';
			$this->state['position'] = 0;
			$this->stat( 'packs', count( $this->state['packs'] ) );
		}
	}

	/** Lists the snapshots separately so a transport retry cannot count pack findings twice. */
	private function list_snapshots(): void {
		$names = array_map( 'strval', array_keys( $this->repository->backend()->list( ObjectType::Snapshots ) ) );
		sort( $names );
		$this->state['snapshot_names'] = $names;
		$this->state['roots']          = [];
		$this->state['position']       = 0;
		$this->state['phase']          = 'snapshots';
	}

	/**
	 * Reads one snapshot and queues its tree; one snapshot per unit of work, so that a site with
	 * hundreds of snapshots still advances in short ticks.
	 *
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If the snapshot cannot be decoded in the memory left, which is no damage.
	 */
	private function check_snapshot(): void {
		$name = $this->state['snapshot_names'][ $this->state['position'] ] ?? null;
		if ( null === $name ) {
			$this->state['frontier'] = array_map( 'strval', array_keys( $this->state['roots'] ) );
			$this->state['position'] = 0;
			$this->state['phase']    = 'trees';
			return;
		}
		++$this->state['position'];
		$this->count( 'snapshots' );
		try {
			$this->state['roots'][ Snapshot::from_json( $this->repository->load_unpacked( ObjectType::Snapshots, Id::from_hex( $name ) ) )->tree->hex() ] = true;
		} catch ( NotFound ) {
			$this->find( 'error', 'snapshot_unreadable', $name, 'The snapshot disappeared from the server.' );
		} catch ( BackendException | UnsupportedRepository | InsufficientDecodingMemory $exception ) {
			throw $exception;
		} catch ( PluginException $exception ) {
			$this->find( 'error', 'snapshot_unreadable', $name, $exception->getMessage() );
		}
	}

	/**
	 * Walks one tree.
	 *
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If the tree cannot be decoded in the memory left, which is no damage.
	 */
	private function check_tree(): void {
		$hex = array_pop( $this->state['frontier'] );
		if ( null === $hex ) {
			$this->choose_sample();
			return;
		}
		if ( isset( $this->state['seen'][ $hex ] ) ) {
			return;
		}
		$this->state['seen'][ $hex ] = true;
		$this->count( 'trees' );

		$index = $this->index();
		$tree  = Id::from_hex( $hex );
		if ( ! $index->has( $tree, BlobType::Tree ) ) {
			$this->find( 'error', 'blob_missing', $hex, 'A tree is missing from the index.' );
			return;
		}
		try {
			$nodes = $this->repository->load_tree( $index, $tree );
		} catch ( NotFound ) {
			// Damage, not a transport error: the pack that holds the tree is gone.
			$this->find( 'error', 'tree_unreadable', $hex, 'The pack that holds the tree is missing on the server.' );
			return;
		} catch ( BackendException | UnsupportedRepository | InsufficientDecodingMemory $exception ) {
			// Too little memory to decode the tree is no damage, and the walk cannot go on without it.
			throw $exception;
		} catch ( PluginException $exception ) {
			$this->find( 'error', 'tree_unreadable', $hex, $exception->getMessage() );
			return;
		}
		foreach ( $nodes as $node ) {
			if ( null !== $node->subtree && ! isset( $this->state['seen'][ $node->subtree->hex() ] ) ) {
				$this->state['frontier'][] = $node->subtree->hex();
			}
			foreach ( $node->content ?? [] as $blob ) {
				if ( ! $index->has( $blob, BlobType::Data ) ) {
					$this->find( 'error', 'blob_missing', $blob->hex(), 'A data blob is missing from the index.' );
				}
			}
		}
	}

	/**
	 * Chooses the packs to read: a share of the indexed packs that exist, ordered by a keyed
	 * hash, so the choice is random but stable across ticks.
	 */
	private function choose_sample(): void {
		$missing    = $this->state['missing'];
		$candidates = array_values( array_filter( array_map( 'strval', array_keys( $this->state['packs'] ) ), static fn ( string $pack ): bool => ! isset( $missing[ $pack ] ) ) );
		$wanted     = (int) ceil( count( $candidates ) * $this->state['percent'] / 100 );
		$seed       = $this->state['seed'];
		usort( $candidates, static fn ( string $a, string $b ): int => hash( 'sha256', $seed . $a ) <=> hash( 'sha256', $seed . $b ) );
		$this->state['sample']   = array_slice( $candidates, 0, $wanted );
		$this->state['position'] = 0;
		$this->state['phase']    = 'read';
	}

	/**
	 * Downloads one pack of the sample and verifies it completely. A marker written before the
	 * read counts the requests that ended during it; after READ_ATTEMPTS the pack becomes a
	 * warning instead of stopping the check for good. The checkpoint is written before the
	 * marker, so that the request after a killed one starts with the pack the marker names.
	 *
	 * @throws \Throwable Whatever reading the pack throws; the next request tries it again.
	 */
	private function read_pack(): void {
		$pack = $this->state['sample'][ $this->state['position'] ] ?? null;
		if ( null === $pack ) {
			$this->finish();
			return;
		}
		$marker   = $this->work_dir . '/reading.json';
		$previous = is_file( $marker ) ? json_decode( (string) file_get_contents( $marker ), true ) : null;
		$attempts = 1 + ( is_array( $previous ) && $pack === ( $previous['pack'] ?? null ) ? Decoded::count( $previous['attempts'] ?? null ) : 0 );
		if ( $attempts > self::READ_ATTEMPTS ) {
			$this->find( 'warning', 'pack_unverified', $pack, 'Reading the pack did not finish within a request; run restic check --read-data from another computer to verify it.' );
		} else {
			// The checkpoint names this pack before the marker does. Otherwise a request that
			// ends here is followed by one that starts at an earlier pack, replaces the marker,
			// and the attempts for this pack are never counted.
			$this->persist();
			Files::write_atomic(
				$marker,
				json_encode(
					[
						'pack'     => $pack,
						'attempts' => $attempts,
					],
					JSON_THROW_ON_ERROR
				)
			);
			try {
				$this->verify_pack( $pack );
			} catch ( \Throwable $failure ) {
				// An error, unlike a request that was killed, does not count as an attempt.
				Files::remove_tree( $marker );
				throw $failure;
			}
		}
		Files::remove_tree( $marker );
		++$this->state['position'];
	}

	/**
	 * Downloads a pack and verifies it: the hash of all its bytes, its header against the index,
	 * and every blob. Findings follow restic: a pack whose content does not match its name is
	 * reported as that alone, then a header that cannot be read, then a header that was not read
	 * for the memory left (pack_header_memory), then what the header and the blobs show.
	 *
	 * The pack is downloaded into the run's private file (RangeFile), its header first, then its
	 * data in pieces of the check's piece size, each a request of its own that holds whole blobs
	 * (a blob larger than a piece is a piece of its own): a long request is what a host and the
	 * HTTP layer's time limit cut, and a slow connection takes a pack of 16 MiB in pieces where it
	 * could not in one request. Each piece is added to the pack's hash from the file and its blobs
	 * are opened from the file one at a time, so a pack is never held in memory and is read in the
	 * same requests whatever memory is left. Memory decides only whether a blob is opened: one whose
	 * opening does not fit beside the memory in use (MemoryBudget::blob()), measured right before,
	 * or whose decoding the decoder finds too large for the memory left, is hashed with its piece
	 * but not opened. Only a pack whose hash and header are right reports such blobs, as the warning
	 * pack_memory. PHP gives back what it keeps for reuse only when a blob would not fit otherwise,
	 * once for each piece. The private file is removed once the pack is read, and when its reading
	 * fails; that failure is the one raised where the file cannot be removed either, and the next
	 * request removes what is left before it downloads.
	 *
	 * @param string $pack Pack ID (hex).
	 * @throws BackendException If the server cannot be reached.
	 * @throws UnsupportedRepository If a blob is compressed and PHP lacks the zstd extension.
	 * @throws StorageFailed With the code RangeFile::WRITE_FAILED if a piece cannot be written to the private file, or the file cannot be removed once the pack is read.
	 */
	private function verify_pack( string $pack ): void {
		$backend = $this->repository->backend();
		$size    = $backend->size( ObjectType::Data, $pack );
		if ( null === $size ) {
			$this->pack_missing( $pack );
			return;
		}
		$memory  = $this->repository->memory();
		$file    = new RangeFile( $this->work_dir . '/' . self::RANGE_FILE );
		$failure = null;
		try {
			[ $entries, $header_error, $header_memory ] = $this->pack_header( $pack, $size, $file );
			$index                                      = $this->index();
			$statuses                                   = [];
			foreach ( $entries as $position => $entry ) {
				$statuses[ $position ] = $this->entry_status( $index, $pack, $entry );
			}
			$context  = hash_init( 'sha256' );
			$failed   = [];
			$skipped  = [];
			$verified = 0;
			$offset   = 0;
			$next     = 0;
			$since    = MemoryBudget::mark();
			while ( $offset < $size ) {
				[ $end, $last ] = self::piece( $entries, $next, $offset, $size, $this->state['piece'] );
				$file->load( $backend, $pack, $offset, $end - $offset );
				$file->hash( $context );
				$given = false;
				for ( $position = $next; $position < $last; $position++ ) {
					if ( 'verify' !== $statuses[ $position ] ) {
						continue;
					}
					$entry = $entries[ $position ];
					if ( null !== $memory && ! self::fits( $memory, $entry, $given, $since ) ) {
						$skipped[ $position ] = true;
						continue;
					}
					try {
						// The stored bytes are a temporary value: open_blob() lets them go before it decodes.
						PackReader::open_blob( $this->repository->cipher(), $entry, $file->read( $entry->offset - $offset, $entry->length ) );
						++$verified;
					} catch ( UnsupportedRepository | StorageFailed $exception ) {
						// A file that cannot be read back is the site's disk, not damage of the blob.
						throw $exception;
					} catch ( InsufficientDecodingMemory ) {
						// Not damage: decoding the blob takes more than the memory left, as for a
						// frame without a declared size and with a large window.
						$skipped[ $position ] = true;
					} catch ( PluginException $exception ) {
						$failed[ $position ] = $exception->getMessage();
					}
				}
				$offset = $end;
				$next   = $last;
				$this->throttle?->pause(); // A large pack is a long unit of work.
			}
		} catch ( NotFound ) {
			$this->pack_missing( $pack );
			$file->remove();
			return;
		} catch ( \Throwable $error ) {
			$failure = $error;
		}
		try {
			$file->remove();
		} catch ( \Throwable $error ) {
			// A removal that fails after the pack's reading failed does not replace that failure;
			// the next request removes the file before it downloads.
			throw $failure ?? $error;
		}
		if ( null !== $failure ) {
			throw $failure;
		}
		$this->count( 'packs_read' );
		$this->count( 'bytes_read', $size );
		if ( hash_final( $context ) !== $pack ) {
			$this->find( 'error', 'pack_hash', $pack, 'The pack content does not match its name.' );
			return;
		}
		if ( '' !== $header_error ) {
			$this->find( 'error', 'pack_header', $pack, $header_error );
			return;
		}
		if ( $header_memory ) {
			$this->find( 'warning', 'pack_header_memory', $pack, self::HEADER_MEMORY );
			// None of its blobs was opened: those that the index lists for it.
			$this->count( self::BLOBS_UNVERIFIED, $this->state['packs'][ $pack ][1] ?? 0 );
			$this->count( self::BLOBS_COUNTED );
			return;
		}
		// The header and the index's entries for the pack must be the same set, compared from both
		// sides as restic compares them: the same number, and the same digest of the entries. A
		// checkpoint of a check begun before the digests knows none (-1) and compares the number.
		[ , $indexed, $known ] = $this->state['packs'][ $pack ] ?? [ 0, -1, -1 ];
		$digest                = 0;
		foreach ( $entries as $entry ) {
			$digest = self::digest( $digest, $entry );
		}
		// An entry that the index does not lead to as the header lists it is a finding of its own; the
		// sets differ then, and their difference is told by those findings.
		$misplaced    = in_array( 'misplaced', $statuses, true );
		$header_right = count( $entries ) === $indexed && ( -1 === $known || $digest === $known ) && ! $misplaced;
		if ( count( $entries ) !== $indexed || ( ! $header_right && ! $misplaced ) ) {
			$this->find( 'error', 'pack_header', $pack, 'The pack header and the index list different blobs.' );
		}
		foreach ( $entries as $position => $entry ) {
			if ( 'misplaced' === $statuses[ $position ] ) {
				$this->find( 'error', 'pack_header', $pack, 'A blob in the pack header is not indexed as the header lists it: ' . $entry->id->hex() );
			} elseif ( 'oversized' === $statuses[ $position ] ) {
				$this->find( 'error', 'blob_corrupt', $entry->id->hex(), 'The pack header gives the data blob a length that restic never writes.' );
			} elseif ( 'compressed' === $statuses[ $position ] ) {
				$this->find( 'warning', 'compressed_unverified', $pack, 'Compressed blobs cannot be verified without the zstd extension.' );
			} elseif ( isset( $failed[ $position ] ) ) {
				$this->find( 'error', 'blob_corrupt', $entry->id->hex(), $failed[ $position ] );
			}
		}
		$this->count( 'blobs_verified', $verified );
		if ( $header_right && [] !== $skipped ) {
			$text = match ( true ) {
				1 === count( $entries ) => self::PACK_MEMORY['only'],
				1 === count( $skipped ) => self::PACK_MEMORY['one'],
				default                 => self::PACK_MEMORY['more'],
			};
			$this->find( 'warning', 'pack_memory', $pack, sprintf( $text, count( $skipped ), count( $entries ) ) );
			$this->count( self::BLOBS_UNVERIFIED, count( $skipped ) );
			$this->count( self::BLOBS_COUNTED );
		}
	}

	/**
	 * The next piece to download: whole blobs from the next entry on, together at most $limit
	 * bytes unless a single blob is larger; where no blob starts, up to $limit bytes and not into
	 * the next blob. The header lists its blobs back to back from offset 0, so the pieces cover the
	 * pack exactly once, and none splits a blob.
	 *
	 * @param list<PackEntry> $entries Header entries in pack order.
	 * @param int             $next    First entry not read yet.
	 * @param int             $offset  First byte not read yet.
	 * @param int             $size    Size of the pack.
	 * @param int             $limit   Bytes to read at once.
	 * @return array{int, int} End of the piece (exclusive) and the first entry after it.
	 */
	private static function piece( array $entries, int $next, int $offset, int $size, int $limit ): array {
		$end  = $offset;
		$last = $next;
		while ( isset( $entries[ $last ] ) && $entries[ $last ]->offset === $end && ( $end === $offset || $entries[ $last ]->offset + $entries[ $last ]->length - $offset <= $limit ) ) {
			$end = $entries[ $last ]->offset + $entries[ $last ]->length;
			++$last;
		}
		if ( $end === $offset ) {
			$end = min( $size, $offset + $limit, $entries[ $last ]->offset ?? $size );
		}
		return [ $end, $last ];
	}

	/**
	 * Whether opening a blob fits into the memory left, measured now (MemoryBudget::blob()). When
	 * it would not, PHP first gives back what it keeps for reuse, once for each piece: that walks
	 * every free slot of the heap, and a piece of thousands of blobs that do not fit would ask for
	 * it thousands of times. A block that the pack's blobs before it emptied and that PHP keeps in
	 * its cache takes this blob's strings that go into blocks: PHP is asked about its free pages
	 * where it holds such blocks (MemoryBudget::kept()). With less than a block of room, PHP gives
	 * back before it is asked, where it has not for this piece: asking then has nothing but the
	 * block kept free beside it, and pages that other code's small strings left would be taken for
	 * such a block (MemoryBudget::MARGIN).
	 *
	 * @param MemoryBudget                    $memory The job's budget.
	 * @param PackEntry                       $entry  The blob.
	 * @param bool                            $given  Whether PHP gave back for this piece already; set when it does.
	 * @param array{reserved: int, used: int} $since  The memory before the pack's first piece, lowered where PHP gave memory back since.
	 * @return bool Whether it fits.
	 */
	private static function fits( MemoryBudget $memory, PackEntry $entry, bool &$given, array &$since ): bool {
		$room = $memory->measure();
		if ( MemoryBudget::plainly_fits( $entry, $room ) ) {
			return true;
		}
		if ( ! $given && $room < MemoryBudget::BLOCK ) {
			// With less than a block of room, asking PHP could take the block kept free (MemoryBudget::MARGIN):
			// PHP gives back first, which lets go of the pages that kept() would take for a block.
			$given = true;
			$room  = $memory->measure( true );
			$since = MemoryBudget::lowered( $since );
		}
		if ( MemoryBudget::blob( $entry, $room, $memory->kept( $since ) ) <= $room ) {
			return true;
		}
		if ( $given ) {
			return false;
		}
		$given = true;
		$room  = $memory->measure( true );
		$since = MemoryBudget::lowered( $since );
		return MemoryBudget::blob( $entry, $room, $memory->kept( $since ) ) <= $room;
	}

	/**
	 * Records a sampled pack that is gone from the server.
	 *
	 * @param string $pack Pack ID (hex).
	 */
	private function pack_missing( string $pack ): void {
		$this->state['missing'][ $pack ] = true;
		$this->find( 'error', 'pack_missing', $pack, 'An indexed pack is missing on the server.' );
	}

	/**
	 * Reads and decodes the header of a pack with two ranged requests into the run's private file,
	 * so that the header, too, is one string in memory. Before the header is read, what reading it
	 * takes is counted (header_fits()): where it does not fit into the memory left, the header is
	 * neither downloaded nor read, and the pack is read for its hash alone, as for a header that
	 * cannot be read.
	 *
	 * @param string    $pack Pack ID (hex).
	 * @param int       $size Size of the pack on the server.
	 * @param RangeFile $file The run's private file.
	 * @return array{list<PackEntry>, string, bool} Entries, why the header is unusable (empty if it is fine), and whether it was left unread for the memory left.
	 * @throws BackendException If the server cannot be reached or the pack is gone.
	 * @throws StorageFailed With the code RangeFile::WRITE_FAILED if it cannot be written to the private file.
	 */
	private function pack_header( string $pack, int $size, RangeFile $file ): array {
		if ( $size < 4 ) {
			return [ [], 'The pack is too small for a header.', false ];
		}
		$backend = $this->repository->backend();
		$memory  = $this->repository->memory();
		try {
			$file->load( $backend, $pack, $size - 4, 4 );
			$length = PackReader::header_length( $file->read( 0, 4 ), $size );
			if ( null !== $memory && ! self::header_fits( $memory, $pack, $length ) ) {
				return [ [], '', true ];
			}
			$file->load( $backend, $pack, $size - 4 - $length, $length );
			$entries = PackReader::read_header( $this->repository->cipher(), $file->read( 0, $length ), $size );
		} catch ( BackendException | StorageFailed | UnsupportedRepository $exception ) {
			throw $exception;
		} catch ( PluginException $exception ) {
			return [ [], $exception->getMessage(), false ];
		}
		return [ $entries, '', false ];
	}

	/**
	 * Whether reading a pack's header of the given length fits into the memory left, measured now:
	 * opening it, as the budget counts opening stored bytes of that length (MemoryBudget::blob():
	 * the sealed header read from the file, its ciphertext, Poly1305's pages and its plaintext), and
	 * beside it ENTRY_MEMORY for each entry that so many bytes can hold, the least that an entry
	 * takes being ENTRY_SIZE, in small allocations: in the pages that the opening's strings leave in
	 * their new blocks, and in new blocks beyond them. The length comes from the last four bytes of
	 * the pack, before anything is authenticated: a damaged pack can claim up to
	 * PackWriter::MAX_HEADER_SIZE. When it would not fit, PHP first gives back what it keeps for
	 * reuse, as for a piece's blobs (fits()).
	 *
	 * @param MemoryBudget $memory The job's budget.
	 * @param string       $pack   Pack ID (hex).
	 * @param int          $length Length of the sealed header.
	 * @return bool Whether it fits.
	 */
	private static function header_fits( MemoryBudget $memory, string $pack, int $length ): bool {
		$sealed  = new PackEntry( BlobType::Tree, Id::from_hex( $pack ), 0, $length, 0 );
		$entries = intdiv( $length - Cipher::OVERHEAD, self::ENTRY_SIZE ) * self::ENTRY_MEMORY;
		$room    = $memory->measure();
		if ( MemoryBudget::blob( $sealed, $room, 0, $entries ) <= $room ) {
			return true;
		}
		$room = $memory->measure( true );
		return MemoryBudget::blob( $sealed, $room, 0, $entries ) <= $room;
	}

	/**
	 * Decides what reading a header entry can tell: misplaced (the index does not lead to it, or
	 * lists it in this pack at another place or with another stored or content length, as restic
	 * compares the whole entry), oversized (a data blob whose stored or content length restic
	 * never writes: damage, not a blob too large for the memory left), compressed (zstd is
	 * missing), or verify.
	 *
	 * @param IndexSet  $index Index.
	 * @param string    $pack  Pack ID (hex).
	 * @param PackEntry $entry Header entry.
	 * @return string misplaced, oversized, compressed or verify.
	 */
	private function entry_status( IndexSet $index, string $pack, PackEntry $entry ): string {
		$location = $index->find( $entry->id, $entry->type );
		if ( null === $location || ( $location->pack->hex() === $pack && ( $location->entry->offset !== $entry->offset || $location->entry->length !== $entry->length || $location->entry->uncompressed_length !== $entry->uncompressed_length ) ) ) {
			return 'misplaced';
		}
		if ( BlobType::Data === $entry->type && ( $entry->uncompressed_length > RabinChunker::MAX_SIZE || $entry->length > BlobBatch::max_length( $entry ) ) ) {
			return 'oversized';
		}
		if ( $entry->uncompressed_length > 0 && ! Compression::available() ) {
			return 'compressed';
		}
		return 'verify';
	}

	/**
	 * Makes sure that the lock held to the end, then releases it. What was found while another
	 * client could remove data may describe damage that is none: if the lock was lost in this
	 * very call and something the check listed is gone, the check starts over instead of ending.
	 *
	 * @throws RepositoryChanged If the check already started over MAX_RESTARTS times.
	 */
	private function finish(): void {
		$restarts = $this->state['restarts'];
		$this->keep_lock();
		if ( $restarts !== $this->state['restarts'] ) {
			return;
		}
		if ( '' !== $this->state['lock'] ) {
			$this->locking->release( Id::from_hex( $this->state['lock'] ) );
			$this->state['lock'] = '';
		}
		$this->state['phase'] = 'done';
	}

	/**
	 * Records a finding; details only for the first MAX_FINDINGS, counts for all. When the list
	 * is full, an error takes the place of the newest warning: warnings of an early phase, such
	 * as many packs that no index lists, must not hide the damage a later phase finds.
	 *
	 * @param string $severity error or warning.
	 * @param string $code     Machine-readable kind.
	 * @param string $subject  Hex ID of the object concerned.
	 * @param string $message  Explanation.
	 */
	private function find( string $severity, string $code, string $subject, string $message ): void {
		$key                           = $severity . ':' . $code;
		$this->state['counts'][ $key ] = ( $this->state['counts'][ $key ] ?? 0 ) + 1;
		$findings                      = $this->state['findings'];
		if ( count( $findings ) >= self::MAX_FINDINGS ) {
			$newest_warning = null;
			foreach ( $findings as $position => $finding ) {
				if ( 'error' !== $finding['severity'] ) {
					$newest_warning = $position;
				}
			}
			if ( 'error' !== $severity || null === $newest_warning ) {
				return;
			}
			unset( $findings[ $newest_warning ] );
		}
		$findings[]              = [
			'severity' => $severity,
			'code'     => $code,
			'object'   => $subject,
			'message'  => $message,
		];
		$this->state['findings'] = array_values( $findings );
	}

	/**
	 * Sums the findings of one severity.
	 *
	 * @param string $severity error or warning.
	 * @return int Number of findings.
	 */
	private function total( string $severity ): int {
		$total = 0;
		foreach ( $this->state['counts'] as $key => $count ) {
			if ( str_starts_with( $key, $severity . ':' ) ) {
				$total += $count;
			}
		}
		return $total;
	}

	/**
	 * Adds to a statistic.
	 *
	 * @param string $name   Statistic.
	 * @param int    $amount Amount.
	 */
	private function count( string $name, int $amount = 1 ): void {
		$this->state['stats'][ $name ] = ( $this->state['stats'][ $name ] ?? 0 ) + $amount;
	}

	/**
	 * Sets a statistic.
	 *
	 * @param string $name  Statistic.
	 * @param int    $value Value.
	 */
	private function stat( string $name, int $value ): void {
		$this->state['stats'][ $name ] = $value;
	}

	/**
	 * Returns the index, loading it on first use: through the cache if there is one, and from
	 * the index files that can be read if the cache meets a damaged one. A damaged index file
	 * is a finding of the index phase; it must not stop the check that is to find it. A file
	 * that cannot be decoded in the memory left is no damage and stops the check.
	 *
	 * @return IndexSet Index.
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If an index file cannot be decoded in the memory left.
	 */
	private function index(): IndexSet {
		if ( null === $this->index ) {
			try {
				$this->index = null === $this->cache ? $this->readable_index() : $this->cache->load( $this->repository );
			} catch ( BackendException | UnsupportedRepository | IndexTooLarge | InsufficientDecodingMemory $exception ) {
				throw $exception;
			} catch ( PluginException ) {
				$this->index = $this->readable_index();
			}
		}
		return $this->index;
	}

	/**
	 * The index from every index file that can be read. A damaged index file is a finding of
	 * the index phase; it must not stop the rest of the check. One that cannot be decoded in the
	 * memory left is not left out, which would report its blobs as missing: it stops the check.
	 *
	 * @return IndexSet Index.
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If an index file cannot be decoded in the memory left.
	 */
	private function readable_index(): IndexSet {
		$index = new IndexSet();
		foreach ( array_keys( $this->repository->backend()->list( ObjectType::Index ) ) as $name ) {
			try {
				$json = $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) );
				// Validate before adding anything: a late parse error must discard the whole
				// file, not leave its earlier blobs available to the tree walk.
				foreach ( IndexFile::packs( $json ) as $entries ) {
					unset( $entries );
				}
			} catch ( NotFound ) {
				continue;
			} catch ( BackendException | UnsupportedRepository | IndexTooLarge | InsufficientDecodingMemory $exception ) {
				throw $exception;
			} catch ( PluginException ) {
				continue;
			}
			foreach ( IndexFile::packs( $json ) as $pack => $entries ) {
				$index->add_pack( Id::from_hex( $pack ), $entries );
				$this->repository->memory()?->check_index();
			}
		}
		$this->repository->memory()?->check_loaded_index();
		return $index;
	}

	/**
	 * Reads a map of integers from decoded JSON.
	 *
	 * @param mixed $value Decoded value.
	 * @return array<string, int> Map.
	 */
	private static function int_map( mixed $value ): array {
		$map = [];
		foreach ( is_array( $value ) ? $value : [] as $key => $number ) {
			$map[ (string) $key ] = Decoded::int( $number );
		}
		return $map;
	}

	/**
	 * Writes the checkpoint atomically.
	 */
	private function persist(): void {
		$this->persisted_at = $this->clock->now()[0];
		$state              = $this->state;
		$state['seen']      = array_keys( $state['seen'] );
		$state['roots']     = array_keys( $state['roots'] );
		$state['missing']   = array_keys( $state['missing'] );
		Files::write_atomic( $this->work_dir . '/state.json', json_encode( [ 'version' => self::STATE_VERSION ] + $state, JSON_THROW_ON_ERROR ) );
	}
}
